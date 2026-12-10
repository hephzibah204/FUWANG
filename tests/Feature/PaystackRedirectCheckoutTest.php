<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\PaymentIntent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Choosing OPay inside the Paystack inline iframe left a blank page:
 * redirect/deep-link wallet channels cannot complete in the iframe.
 * Paystack checkout is now a server-initialized full-page redirect,
 * returning to /payment/paystack/return for verification.
 */
class PaystackRedirectCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.secret' => 'sk_test_redirect']);
        config(['services.paystack.public' => 'pk_test_redirect']);
        $this->user = User::factory()->create(['kyc_tier' => 2]);
        AccountBalance::create([
            'user_id' => $this->user->id,
            'email' => $this->user->email,
            'user_balance' => 0,
        ]);
    }

    #[Test]
    public function initialize_creates_intent_and_returns_authorization_url(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test123',
                    'access_code' => 'test123',
                    'reference' => 'ignored-by-us',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/payment/paystack/initialize', ['amount' => 3000, 'service' => 'Wallet Funding'])
            ->assertOk()
            ->assertJson(['status' => true, 'authorization_url' => 'https://checkout.paystack.com/test123']);

        $reference = $response->json('reference');
        $this->assertDatabaseHas('payment_intents', [
            'reference' => $reference,
            'user_id' => $this->user->id,
            'gateway' => 'paystack',
            'status' => 'pending',
        ]);

        Http::assertSent(function ($request) use ($reference) {
            return $request->url() === 'https://api.paystack.co/transaction/initialize'
                && $request['amount'] === 300000
                && $request['currency'] === 'NGN'
                && $request['reference'] === $reference
                && $request['email'] === $this->user->email
                && str_ends_with($request['callback_url'], '/payment/paystack/return')
                && ($request['metadata']['payment_type'] ?? null) === 'wallet_funding';
        });
    }

    #[Test]
    public function initialize_failure_marks_intent_failed_and_errors(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response(['status' => false], 400),
        ]);

        $this->actingAs($this->user)
            ->postJson('/payment/paystack/initialize', ['amount' => 1000, 'service' => 'Wallet Funding'])
            ->assertStatus(502)
            ->assertJson(['status' => false]);

        $this->assertSame('failed', PaymentIntent::latest('id')->value('status'));
    }

    #[Test]
    public function return_verifies_credits_net_once_and_redirects_to_fund_page(): void
    {
        $reference = 'NXS-RETURNTEST';
        PaymentIntent::create([
            'user_id' => $this->user->id,
            'reference' => $reference,
            'gateway' => 'paystack',
            'amount_expected' => 3147.21,
            'currency' => 'NGN',
            'status' => 'pending',
            'metadata' => ['service' => 'Wallet Funding'],
            'expires_at' => now()->addMinutes(30),
        ]);

        Http::fake([
            'https://api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'reference' => $reference,
                    'amount' => 314721,
                    'fees' => 14721,
                    'currency' => 'NGN',
                    'channel' => 'opay',
                    'customer' => ['email' => $this->user->email],
                    'metadata' => ['payment_type' => 'wallet_funding'],
                ],
            ], 200),
        ]);

        $this->actingAs($this->user)
            ->get('/payment/paystack/return?reference=' . $reference)
            ->assertRedirect(route('wallet.fund'))
            ->assertSessionHas('success');

        // Net after the gateway charge, exactly once even on replay.
        $this->assertEquals(3000.00, (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance'));

        $this->actingAs($this->user)
            ->get('/payment/paystack/return?trxref=' . $reference)
            ->assertRedirect(route('wallet.fund'));

        $this->assertEquals(3000.00, (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance'));
    }

    #[Test]
    public function modal_redirects_to_paystack_instead_of_inline_iframe(): void
    {
        $js = file_get_contents(public_path('assets/nexus/js/payment-modal.js'));
        $this->assertStringContainsString('/payment/paystack/initialize', $js);
        $this->assertStringContainsString('window.location.href = initRes.authorization_url', $js);
        $this->assertStringNotContainsString('openIframe', $js);
    }
}

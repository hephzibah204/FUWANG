<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentVerificationController;
use App\Jobs\ProcessPaymentWebhookEvent;
use App\Models\AccountBalance;
use App\Models\AgentLicenseTransaction;
use App\Models\ApiCenter;
use App\Models\EnrollmentAgent;
use App\Models\LicenseDiscountCode;
use App\Models\LicenseDiscountRedemption;
use App\Models\PaymentWebhookEvent;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VirtualCard;
use App\Services\Payment\PaymentPointService;
use App\Services\Payment\PayVesselService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Batch 2 (P0-07 to P0-12): a payment proves only what it was for;
 * signatures fail closed.
 */
class PaymentClaimingSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private User $other;
    private EnrollmentAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.paystack.secret' => 'sk_test_batch2']);
        config(['services.paystack.public' => 'pk_test_batch2']);
        config(['services.flutterwave.secret' => 'flw_test_batch2']);
        SystemSetting::set('agent_license_promo_price', 100000);
        SystemSetting::set('agent_license_regular_price', 250000);
        SystemSetting::set('agent_license_promo_ends_at', '2027-10-10 23:59:59');

        $this->user = User::factory()->create(['kyc_tier' => 2]);
        $this->other = User::factory()->create(['kyc_tier' => 2]);
        foreach ([$this->user, $this->other] as $u) {
            AccountBalance::create([
                'user_id' => $u->id,
                'email' => $u->email,
                'user_balance' => 0,
            ]);
        }

        ApiCenter::create([
            'payvessel_api_key' => 'pv_api_key',
            'payvessel_secret_key' => 'pv_secret_batch2',
            'paypoint_api_key' => 'pp_api_key',
            'paypoint_secret_key' => 'pp_secret_batch2',
        ]);

        $this->agent = EnrollmentAgent::create([
            'user_id' => $this->user->id,
            'full_name' => 'Batch Two Agent',
            'utility_bill_path' => 'agent_kyc/utility.pdf',
            'picture_path' => 'agent_kyc/passport.jpg',
            'shop_picture_paths' => ['agent_kyc/shop.jpg'],
            'bank_name' => 'GTBank',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Batch Two Agent',
            'phone_number' => '08099887766',
            'residential_address' => 'Sample Residential 1',
            'office_address' => 'Sample Office 1',
            'bvn' => '12345678901',
            'nin' => '12345678901',
            'state' => 'Lagos',
            'status' => 'pending',
            'license_status' => 'unpaid',
            'license_fee_paid' => 0,
        ]);
    }

    private function balance(User $u): float
    {
        return (float) AccountBalance::where('user_id', $u->id)->value('user_balance');
    }

    private function fakePaystackVerify(array $data): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => $data,
            ], 200),
        ]);
    }

    private function pendingLicenceTxn(string $reference, float $amount = 100000): AgentLicenseTransaction
    {
        return AgentLicenseTransaction::create([
            'agent_id' => $this->agent->id,
            'user_id' => $this->user->id,
            'amount' => $amount,
            'payment_method' => 'paystack',
            'reference' => $reference,
            'status' => 'pending',
        ]);
    }

    // ---- P0-08: licence payment cannot be re-claimed as wallet funding ----

    #[Test]
    public function wallet_verify_refuses_licence_payment(): void
    {
        $ref = 'LIC-20261210-' . $this->agent->id . '-ABC123';
        $this->pendingLicenceTxn($ref);
        $this->fakePaystackVerify([
            'status' => 'success',
            'reference' => $ref,
            'amount' => 10000000,
            'fees' => 200000,
            'currency' => 'NGN',
            'customer' => ['email' => $this->user->email],
            'metadata' => ['payment_type' => 'agent_license', 'agent_id' => $this->agent->id],
        ]);

        $this->actingAs($this->user)
            ->postJson('/payment/verify/paystack', ['reference' => $ref])
            ->assertStatus(422)
            ->assertJson(['status' => false]);

        $this->assertEquals(0, $this->balance($this->user));
    }

    #[Test]
    public function wallet_verify_still_credits_genuine_funding_net_of_charge(): void
    {
        $this->fakePaystackVerify([
            'status' => 'success',
            'reference' => 'NXS-GENUINE1',
            'amount' => 314721,
            'fees' => 14721,
            'currency' => 'NGN',
            'customer' => ['email' => $this->user->email],
            'metadata' => [],
        ]);

        $this->actingAs($this->user)
            ->postJson('/payment/verify/paystack', ['reference' => 'NXS-GENUINE1'])
            ->assertOk()
            ->assertJson(['status' => true]);

        // Fund 3,000, charge 147.21, wallet gets 3,000.
        $this->assertEquals(3000, $this->balance($this->user));
    }

    #[Test]
    public function flutterwave_wallet_verify_refuses_licence_payment_and_credits_genuine(): void
    {
        Http::fake([
            'https://api.flutterwave.com/v3/transactions/verify_by_reference*' => Http::sequence()
                ->push(['status' => 'success', 'data' => [
                    'status' => 'successful',
                    'currency' => 'NGN',
                    'amount' => 100000,
                    'tx_ref' => 'LIC-FLW-1',
                    'customer' => ['email' => $this->user->email],
                    'meta' => ['payment_type' => 'agent_license'],
                ]], 200)
                ->push(['status' => 'success', 'data' => [
                    'status' => 'successful',
                    'currency' => 'NGN',
                    'amount' => 5000,
                    'tx_ref' => 'NXS-FLW-GENUINE',
                    'customer' => ['email' => $this->user->email],
                    'meta' => [],
                ]], 200),
        ]);

        $this->actingAs($this->user)
            ->postJson('/payment/verify/flutterwave', ['tx_ref' => 'LIC-FLW-1'])
            ->assertStatus(422);
        $this->assertEquals(0, $this->balance($this->user));

        $this->actingAs($this->user)
            ->postJson('/payment/verify/flutterwave', ['tx_ref' => 'NXS-FLW-GENUINE'])
            ->assertOk();
        // Net of the gateway charge (D8): 5000 less 1.4% = 4930.
        $this->assertEquals(4930, $this->balance($this->user));
    }

    // ---- P0-07: Payvessel verify ownership ----

    private function callVerifyPayvessel(User $as, string $reference)
    {
        Auth::login($as);
        $request = Request::create('/payment/verify/payvessel', 'POST', ['reference' => $reference]);
        $request->setUserResolver(fn () => $as);

        return (new PaymentVerificationController())->verifyPayvessel($request);
    }

    #[Test]
    public function payvessel_verify_rejects_another_customers_reference(): void
    {
        Http::fake([
            'https://api.payvessel.com/api/v1/transaction/status/*' => Http::response([
                'status' => true,
                'transaction' => [
                    'status' => 'SUCCESSFUL',
                    'amount' => 7000,
                    'currency' => 'NGN',
                    'customer' => ['email' => $this->other->email],
                ],
            ], 200),
        ]);

        $response = $this->callVerifyPayvessel($this->user, 'PV-OTHER-REF');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertEquals(0, $this->balance($this->user));
    }

    #[Test]
    public function payvessel_verify_credits_the_payer(): void
    {
        Http::fake([
            'https://api.payvessel.com/api/v1/transaction/status/*' => Http::response([
                'status' => true,
                'transaction' => [
                    'status' => 'SUCCESSFUL',
                    'amount' => 7000,
                    'currency' => 'NGN',
                    'customer' => ['email' => $this->user->email],
                ],
            ], 200),
        ]);

        $response = $this->callVerifyPayvessel($this->user, 'PV-OWN-REF');

        $this->assertSame(200, $response->getStatusCode());
        // Same net as the webhook path: 7000 less the configured
        // 50 deduction = 6950 (Batch 11, P2-09 parity).
        $this->assertEquals(6950, $this->balance($this->user));
    }

    // ---- P0-09: licence verify mirror ----

    #[Test]
    public function licence_verify_refuses_wallet_funding_reference(): void
    {
        // No pending licence checkout exists for this reference.
        $this->fakePaystackVerify([
            'status' => 'success',
            'reference' => 'NXS-FUNDINGREF',
            'amount' => 10000000,
            'currency' => 'NGN',
            'customer' => ['email' => $this->user->email],
            'metadata' => [],
        ]);

        $this->actingAs($this->user)
            ->postJson(route('agent.license.paystack_verify'), ['reference' => 'NXS-FUNDINGREF'])
            ->assertStatus(422);

        $this->assertSame('unpaid', $this->agent->refresh()->license_status);
    }

    #[Test]
    public function licence_verify_requires_documents_metadata_and_currency(): void
    {
        $ref = 'LIC-GATE-1';
        $this->pendingLicenceTxn($ref);

        // Metadata naming another agent.
        $this->fakePaystackVerify([
            'status' => 'success',
            'reference' => $ref,
            'amount' => 10000000,
            'currency' => 'NGN',
            'customer' => ['email' => $this->user->email],
            'metadata' => ['payment_type' => 'agent_license', 'agent_id' => $this->agent->id + 99],
        ]);
        $this->actingAs($this->user)
            ->postJson(route('agent.license.paystack_verify'), ['reference' => $ref])
            ->assertStatus(422);

        // Non-NGN.
        $this->fakePaystackVerify([
            'status' => 'success',
            'reference' => $ref,
            'amount' => 10000000,
            'currency' => 'USD',
            'customer' => ['email' => $this->user->email],
            'metadata' => ['payment_type' => 'agent_license', 'agent_id' => $this->agent->id],
        ]);
        $this->actingAs($this->user)
            ->postJson(route('agent.license.paystack_verify'), ['reference' => $ref])
            ->assertStatus(422);

        // Documents missing.
        $this->agent->update(['utility_bill_path' => null]);
        $this->fakePaystackVerify([
            'status' => 'success',
            'reference' => $ref,
            'amount' => 10000000,
            'currency' => 'NGN',
            'customer' => ['email' => $this->user->email],
            'metadata' => ['payment_type' => 'agent_license', 'agent_id' => $this->agent->id],
        ]);
        $this->actingAs($this->user)
            ->postJson(route('agent.license.paystack_verify'), ['reference' => $ref])
            ->assertStatus(422);

        $this->assertSame('unpaid', $this->agent->refresh()->license_status);
    }

    // ---- P0-10: licence webhook ----

    private function licenceWebhookEvent(string $ref, int $amountKobo, array $metadata, ?string $email = null): PaymentWebhookEvent
    {
        return PaymentWebhookEvent::create([
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'reference' => $ref,
            'amount' => $amountKobo / 100,
            'email' => $email ?? $this->user->email,
            'payload' => [
                'event' => 'charge.success',
                'data' => [
                    'id' => random_int(1000, 999999),
                    'reference' => $ref,
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => $amountKobo,
                    'customer' => ['email' => $email ?? $this->user->email],
                    'metadata' => $metadata,
                ],
            ],
            'signature_valid' => true,
            'processing_status' => 'pending',
        ]);
    }

    #[Test]
    public function licence_webhook_rejects_spoof_and_underpayment(): void
    {
        // Crafted metadata, no checkout record: the 100 naira attack.
        $spoof = $this->licenceWebhookEvent('LIC-SPOOF-1', 10000, [
            'payment_type' => 'agent_license',
            'agent_id' => $this->agent->id,
        ], $this->other->email);
        (new ProcessPaymentWebhookEvent($spoof->id))->handle();
        $this->assertSame('unpaid', $this->agent->refresh()->license_status);
        $this->assertSame('ignored', $spoof->refresh()->processing_status);

        // Genuine checkout, paid far below the locked-in fee.
        $this->pendingLicenceTxn('LIC-UNDER-1');
        $under = $this->licenceWebhookEvent('LIC-UNDER-1', 10000, [
            'payment_type' => 'agent_license',
            'agent_id' => $this->agent->id,
            'user_id' => $this->user->id,
        ]);
        (new ProcessPaymentWebhookEvent($under->id))->handle();
        $this->assertSame('unpaid', $this->agent->refresh()->license_status);
        $this->assertSame('ignored', $under->refresh()->processing_status);
        $this->assertSame('pending', AgentLicenseTransaction::where('reference', 'LIC-UNDER-1')->value('status'));
    }

    #[Test]
    public function licence_webhook_accumulates_completes_discount_and_replay_is_noop(): void
    {
        $this->agent->update(['license_fee_paid' => 5000]);
        $this->pendingLicenceTxn('LIC-GENUINE-WH');

        $discount = LicenseDiscountCode::create([
            'code' => 'BATCH2', 'percent' => 10, 'max_uses' => 5, 'is_active' => true,
        ]);
        $redemption = LicenseDiscountRedemption::create([
            'license_discount_code_id' => $discount->id,
            'user_id' => $this->user->id,
            'agent_id' => $this->agent->id,
            'reference' => 'LIC-GENUINE-WH',
            'amount_saved' => 10000,
            'status' => 'pending',
        ]);

        $event = $this->licenceWebhookEvent('LIC-GENUINE-WH', 10000000, [
            'payment_type' => 'agent_license',
            'agent_id' => $this->agent->id,
            'user_id' => $this->user->id,
        ]);
        (new ProcessPaymentWebhookEvent($event->id))->handle();

        $this->agent->refresh();
        $this->assertSame('paid', $this->agent->license_status);
        $this->assertEquals(105000, (float) $this->agent->license_fee_paid);
        $this->assertSame('completed', $redemption->refresh()->status);
        $this->assertEquals(0, $this->balance($this->user));

        // Admin revokes; a replayed webhook must not re-mark paid
        // or accumulate a second time.
        $this->agent->update(['license_status' => 'unpaid']);
        $replay = $this->licenceWebhookEvent('LIC-GENUINE-WH', 10000000, [
            'payment_type' => 'agent_license',
            'agent_id' => $this->agent->id,
            'user_id' => $this->user->id,
        ]);
        (new ProcessPaymentWebhookEvent($replay->id))->handle();

        $this->agent->refresh();
        $this->assertSame('unpaid', $this->agent->license_status);
        $this->assertEquals(105000, (float) $this->agent->license_fee_paid);
    }

    // ---- P0-11: Flutterwave card webhook fails closed ----

    #[Test]
    public function flutterwave_card_webhook_rejects_unsigned_with_or_without_hash(): void
    {
        $card = VirtualCard::create([
            'user_id' => $this->user->id,
            'card_name' => 'Test Card',
            'currency' => 'NGN',
            'balance' => 100,
            'status' => 'inactive',
            'provider_card_id' => 'card_batch2_1',
        ]);
        $payload = [
            'event' => 'card.updated',
            'data' => ['id' => 'card_batch2_1', 'amount' => 999999, 'is_active' => true],
        ];

        // Hash unconfigured: unsigned POST must not touch the card.
        config(['services.flutterwave.webhook_hash' => null]);
        $this->postJson('/webhooks/flutterwave/card', $payload)->assertStatus(403);
        $this->assertEquals(100, (float) $card->refresh()->balance);
        $this->assertSame('inactive', $card->status);

        // Hash configured, wrong hash: rejected.
        config(['services.flutterwave.webhook_hash' => 'correct-hash']);
        $this->postJson('/webhooks/flutterwave/card', $payload, ['verif-hash' => 'wrong-hash'])
            ->assertStatus(403);
        $this->assertEquals(100, (float) $card->refresh()->balance);

        // Correct hash: accepted.
        $this->postJson('/webhooks/flutterwave/card', $payload, ['verif-hash' => 'correct-hash'])
            ->assertOk();
        $this->assertEquals(999999, (float) $card->refresh()->balance);
    }

    // ---- P0-12: Payvessel / Paymentpoint explicit success + NGN ----

    #[Test]
    public function payvessel_webhook_pending_or_non_ngn_never_credits(): void
    {
        $base = [
            'transaction' => ['id' => 'PV_B2_1', 'reference' => 'PV_B2_REF1', 'amount' => 5000],
            'order' => ['settlement_amount' => 5000, 'currency' => 'NGN'],
            'customer' => ['email' => $this->user->email],
        ];

        $pending = array_merge($base, ['event' => 'transfer.pending']);
        $pending['transaction']['status'] = 'pending';
        $sig = hash_hmac('sha512', json_encode($pending), 'pv_secret_batch2');
        $this->postJson('/webhooks/payvessel', $pending, ['payvessel-http-signature' => $sig])
            ->assertOk();
        $this->assertEquals(0, $this->balance($this->user));

        $usd = $base;
        $usd['event'] = 'transfer.success';
        $usd['transaction']['id'] = 'PV_B2_2';
        $usd['transaction']['reference'] = 'PV_B2_REF2';
        $usd['order']['currency'] = 'USD';
        $sig = hash_hmac('sha512', json_encode($usd), 'pv_secret_batch2');
        $this->postJson('/webhooks/payvessel', $usd, ['payvessel-http-signature' => $sig])
            ->assertOk();
        $this->assertEquals(0, $this->balance($this->user));

        // Forged signature refused at the door.
        $genuine = $base;
        $genuine['event'] = 'transfer.success';
        $genuine['transaction']['id'] = 'PV_B2_3';
        $genuine['transaction']['reference'] = 'PV_B2_REF3';
        $this->postJson('/webhooks/payvessel', $genuine, ['payvessel-http-signature' => 'forged'])
            ->assertStatus(403);
        $this->assertEquals(0, $this->balance($this->user));
    }

    #[Test]
    public function paymentpoint_webhook_empty_or_failed_status_never_credits(): void
    {
        $noStatus = [
            'transaction_id' => 'PP_B2_1',
            'settlement_amount' => 2000,
            'currency' => 'NGN',
            'customer' => ['email' => $this->user->email],
        ];
        $sig = hash_hmac('sha256', json_encode($noStatus), 'pp_secret_batch2');
        $this->postJson('/webhooks/paymentpoint', $noStatus, ['paymentpoint-signature' => $sig])
            ->assertOk();
        $this->assertEquals(0, $this->balance($this->user));

        $failed = array_merge($noStatus, [
            'transaction_id' => 'PP_B2_2',
            'transaction_status' => 'failed',
        ]);
        $sig = hash_hmac('sha256', json_encode($failed), 'pp_secret_batch2');
        $this->postJson('/webhooks/paymentpoint', $failed, ['paymentpoint-signature' => $sig])
            ->assertOk();
        $this->assertEquals(0, $this->balance($this->user));

        $usd = array_merge($noStatus, [
            'transaction_id' => 'PP_B2_3',
            'transaction_status' => 'success',
            'currency' => 'USD',
        ]);
        $sig = hash_hmac('sha256', json_encode($usd), 'pp_secret_batch2');
        $this->postJson('/webhooks/paymentpoint', $usd, ['paymentpoint-signature' => $sig])
            ->assertOk();
        $this->assertEquals(0, $this->balance($this->user));
    }

    #[Test]
    public function provider_service_webhooks_reject_unsigned_and_non_ngn(): void
    {
        $payload = [
            'event' => 'payment.successful',
            'data' => ['reference' => 'SVC-1', 'amount' => 5000, 'currency' => 'NGN', 'status' => 'success'],
        ];

        foreach ([
            [new PayVesselService(['api_key' => 'k', 'secret_key' => 'svc-secret']), 'X-PayVessel-Signature'],
            [new PaymentPointService(['api_key' => 'k', 'secret_key' => 'svc-secret']), 'X-PaymentPoint-Signature'],
        ] as [$service, $header]) {
            // Unsigned: refused.
            request()->headers->remove($header);
            $this->assertFalse($service->handleWebhook($payload)['ok']);

            // Signed genuine success: accepted.
            $sig = hash_hmac('sha256', json_encode($payload), 'svc-secret');
            request()->headers->set($header, $sig);
            $this->assertTrue($service->handleWebhook($payload)['ok']);

            // Signed but non-NGN: refused.
            $usd = $payload;
            $usd['data']['currency'] = 'USD';
            $sig = hash_hmac('sha256', json_encode($usd), 'svc-secret');
            request()->headers->set($header, $sig);
            $this->assertFalse($service->handleWebhook($usd)['ok']);
            request()->headers->remove($header);
        }
    }
}

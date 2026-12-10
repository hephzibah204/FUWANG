<?php

namespace Tests\Feature;

use App\Jobs\ProcessPaymentWebhookEvent;
use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\Payments\FundingNetAmountResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch11FundingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.secret' => 'test-paystack-secret']);
        $this->user = User::create([
            'fullname' => 'Adebayo Test',
            'username' => 'adebayotest',
            'email' => 'adebayo@fuwa.ng',
            'password' => Hash::make('Secret123!'),
            'number' => '08031234567',
            'email_verified_at' => now(),
        ]);
        AccountBalance::create([
            'user_id' => $this->user->id,
            'email' => $this->user->email,
            'user_balance' => 0.00,
            'api_key' => 'user',
        ]);
        ApiCenter::create([
            'payvessel_api_key' => 'pv_api_key',
            'payvessel_secret_key' => 'pv_secret_test',
            'monnify_api_key' => 'mf_api_key',
            'monnify_secret_key' => 'mf_secret_test',
        ]);
    }

    private function balance(): float
    {
        return (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance');
    }

    #[Test]
    public function net_resolver_credits_net_for_every_gateway_shape(): void
    {
        $r = app(FundingNetAmountResolver::class);

        // Paystack: payload fee authoritative, formula fallback.
        $this->assertSame(3000.00, $r->paystack(['amount' => 314721, 'fees' => 14721])['net']);
        $this->assertSame(492.50, $r->paystack(['amount' => 50000])['net']);

        // Flutterwave: settlement, then app_fee, then formula.
        $this->assertSame(986.00, $r->flutterwave(['amount' => 1000, 'app_fee' => 14, 'amount_settled' => 986])['net']);
        $this->assertSame(986.00, $r->flutterwave(['amount' => 1000, 'app_fee' => 14])['net']);
        $this->assertSame(986.00, $r->flutterwave(['amount' => 1000])['net']);

        // Monnify: settlementAmount is net; amountPaid alone is gross.
        $this->assertSame(2985.00, $r->monnify(['amountPaid' => 3000, 'settlementAmount' => 2985])['net']);

        // PayVessel: settlement less configured deduction.
        $this->assertSame(4950.00, $r->payvessel(['order' => ['settlement_amount' => 5000]], $this->user)['net']);

        // PaymentPoint: settlement less 1%.
        $this->assertSame(1980.00, $r->paymentpoint(['settlement_amount' => 2000])['net']);
    }

    #[Test]
    public function webhook_verify_and_reprocess_credit_the_same_reference_once(): void
    {
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 777,
                'reference' => 'NXS-ONCE',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 100000,
                'fees' => 1500,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $payload, ['x-paystack-signature' => $signature])->assertOk();
        $this->assertSame(985.00, $this->balance());

        // Manual verify of the same reference: already processed.
        Http::fake([
            'api.paystack.co/*' => Http::response([
                'status' => true,
                'data' => $payload['data'] + ['metadata' => ['payment_type' => 'wallet_funding']],
            ], 200),
        ]);
        $this->actingAs($this->user)
            ->postJson('/payment/verify/paystack', ['reference' => 'NXS-ONCE'])
            ->assertOk();
        $this->assertSame(985.00, $this->balance());

        // Scheduler reprocess: nothing left to credit twice.
        Artisan::call('payments:reprocess-webhooks');
        $this->assertSame(985.00, $this->balance());
        $this->assertSame(1, DB::table('fundings')->where('reference', 'NXS-ONCE')->count());
        $this->assertSame(1, DB::table('transactions')->where('transaction_id', 'NXS-ONCE')->count());
    }

    #[Test]
    public function fundings_request_row_does_not_burn_the_reference(): void
    {
        // A manual funding REQUEST row (no money moved) carrying
        // the reference must not mark the payment processed.
        DB::table('fundings')->insert([
            'email' => $this->user->email,
            'amount' => 985,
            'reference' => 'NXS-REQUEST-ROW',
            'description' => 'Manual Funding Request. User Ref: X',
            'funding_type' => 'Manual Funding Request',
            'fullname' => 'Adebayo Test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 778,
                'reference' => 'NXS-REQUEST-ROW',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 100000,
                'fees' => 1500,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $payload, ['x-paystack-signature' => $signature])->assertOk();

        $this->assertSame(985.00, $this->balance());
        $this->assertSame(1, DB::table('fundings')->where('reference', 'NXS-REQUEST-ROW')->count());
    }

    #[Test]
    public function declined_credit_does_not_mark_event_succeeded(): void
    {
        // Reference already used for a different credit amount:
        // the wallet credit must decline and the event must fail,
        // not succeed (P1-19).
        app(\App\Services\WalletService::class)->credit($this->user, 100.00, 'Other credit', 'NXS-CONFLICT');

        $event = PaymentWebhookEvent::create([
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'provider_event_id' => '779',
            'reference' => 'NXS-CONFLICT',
            'signature_valid' => true,
            'payload' => [
                'event' => 'charge.success',
                'data' => [
                    'id' => 779,
                    'reference' => 'NXS-CONFLICT',
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 100000,
                    'fees' => 1500,
                    'customer' => ['email' => $this->user->email],
                ],
            ],
            'processing_status' => 'pending',
        ]);

        try {
            ProcessPaymentWebhookEvent::dispatchSync($event->id);
            $this->fail('Expected the declined credit to throw.');
        } catch (\Throwable) {
        }
        $this->assertSame('failed', $event->refresh()->processing_status);
        $this->assertSame(100.00, $this->balance());
    }

    #[Test]
    public function stale_processing_event_is_reclaimed_by_reprocess(): void
    {
        $event = PaymentWebhookEvent::create([
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'provider_event_id' => '780',
            'reference' => 'NXS-STALE',
            'signature_valid' => true,
            'payload' => [
                'event' => 'charge.success',
                'data' => [
                    'id' => 780,
                    'reference' => 'NXS-STALE',
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 100000,
                    'fees' => 1500,
                    'customer' => ['email' => $this->user->email],
                ],
            ],
            'processing_status' => 'processing',
        ]);
        DB::table('payment_webhook_events')->where('id', $event->id)
            ->update(['updated_at' => now()->subMinutes(30)]);

        Artisan::call('payments:reprocess-webhooks');

        $this->assertSame('succeeded', $event->refresh()->processing_status);
        $this->assertSame(985.00, $this->balance());
    }

    #[Test]
    public function earlier_non_success_event_does_not_poison_later_success(): void
    {
        $failed = [
            'event' => 'charge.failed',
            'data' => ['id' => 781, 'reference' => 'NXS-POISON'],
        ];
        $sig = hash_hmac('sha512', json_encode($failed), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $failed, ['x-paystack-signature' => $sig])->assertOk();

        $success = [
            'event' => 'charge.success',
            'data' => [
                'id' => 781,
                'reference' => 'NXS-POISON',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 100000,
                'fees' => 1500,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $sig = hash_hmac('sha512', json_encode($success), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $success, ['x-paystack-signature' => $sig])->assertOk();

        $this->assertSame(985.00, $this->balance());
    }

    #[Test]
    public function virtual_account_resolution_is_exact_active_and_unambiguous(): void
    {
        $job = new ProcessPaymentWebhookEvent(0);

        VirtualAccount::create([
            'user_id' => $this->user->id,
            'gateway' => 'payvessel',
            'account_number' => '0123456789',
            'status' => 'active',
        ]);

        // Exact match resolves.
        $this->assertSame($this->user->id, $job->findUserForPayment(null, '0123456789', null, null, 'payvessel')?->id);
        // Zero-stripped variant does not.
        $this->assertNull($job->findUserForPayment(null, '123456789', null, null, 'payvessel'));
        // Phone tail never resolves money.
        $this->assertNull($job->findUserForPayment(null, null, null, '08031234567', 'payvessel'));

        // Inactive account does not resolve.
        VirtualAccount::query()->update(['status' => 'inactive']);
        $this->assertNull($job->findUserForPayment(null, '0123456789', null, null, 'payvessel'));
    }

    #[Test]
    public function unique_indexes_reject_duplicate_money_rows(): void
    {
        DB::table('transactions')->insert([
            'user_email' => $this->user->email,
            'order_type' => 'Wallet Funding',
            'balance_before' => 0,
            'balance_after' => 100,
            'transaction_id' => 'DUP-1',
            'status' => 'success',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        try {
            DB::table('transactions')->insert([
                'user_email' => $this->user->email,
                'order_type' => 'Wallet Funding',
                'balance_before' => 100,
                'balance_after' => 200,
                'transaction_id' => 'DUP-1',
                'status' => 'success',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Duplicate transaction_id was accepted.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        DB::table('fundings')->insert([
            'email' => $this->user->email, 'amount' => 100, 'reference' => 'DUP-2',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            DB::table('fundings')->insert([
                'email' => $this->user->email, 'amount' => 100, 'reference' => 'DUP-2',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->fail('Duplicate fundings reference was accepted.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}

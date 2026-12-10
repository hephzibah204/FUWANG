<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\BankDetail;
use App\Models\PaymentIntent;
use App\Models\PaymentWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentWebhookFundingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private string $pvSecret = 'pv_secret_test_key_12345';
    private string $ppSecret = 'pp_secret_test_key_12345';
    private string $mfSecret = 'mf_secret_test_key_12345';

    protected function setUp(): void
    {
        parent::setUp();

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
            'payvessel_secret_key' => $this->pvSecret,
            'paypoint_api_key' => 'pp_api_key',
            'paypoint_secret_key' => $this->ppSecret,
            'monnify_api_key' => 'mf_api_key',
            'monnify_secret_key' => $this->mfSecret,
            'monnify_contract_code' => '1234567890',
        ]);
    }

    #[Test]
    public function paystack_credits_once_with_the_configured_service_key(): void
    {
        config(['services.paystack.secret' => 'test-paystack-secret']);
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 101,
                'reference' => 'NXS-TESTCARD',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 50000,
                'fees' => 750,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'test-paystack-secret');
        $failed = PaymentWebhookEvent::create([
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'provider_event_id' => '101',
            'reference' => 'NXS-TESTCARD',
            'signature_valid' => true,
            'payload' => $payload,
            'processing_status' => 'failed',
        ]);
        for ($delivery = 0; $delivery < 2; $delivery++) {
            $this->postJson('/webhooks/paystack', $payload, ['x-paystack-signature' => $signature])
                ->assertOk();
        }
        // Charges are borne by the customer: 500 paid, 7.50 charge, 492.50 credited.
        $this->assertEquals(492.50, (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance'));
        $this->assertSame('succeeded', $failed->refresh()->processing_status);
        $this->assertSame(1, DB::table('fundings')->where('reference', 'NXS-TESTCARD')->count());
    }

    #[Test]
    public function it_successfully_credits_wallet_on_payvessel_webhook()
    {
        BankDetail::create([
            'email' => $this->user->email,
            'psb9' => '9988776655',
            'account_name' => 'Fuwa / Adebayo Test',
        ]);

        $payload = [
            'event' => 'transfer.success',
            'transaction' => [
                'id' => 'PV_TX_1001',
                'reference' => 'PV_REF_1001',
                'amount' => 5000.00,
            ],
            'order' => [
                'settlement_amount' => 5000.00,
                'currency' => 'NGN',
                'bank_account' => '9988776655',
            ],
            'customer' => [
                'email' => 'adebayo@fuwa.ng',
                'name' => 'Adebayo Test',
            ],
        ];

        $json = json_encode($payload);
        $signature = hash_hmac('sha512', $json, $this->pvSecret);

        $response = $this->withHeaders([
            'payvessel-http-signature' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/payvessel', $payload);

        $response->assertStatus(200);
        $response->assertJson(['message' => 'Accepted']);

        // Check user balance: 5000 - 50 fee = 4950
        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(4950.00, (float) $balance->user_balance);

        // Check fundings table
        $this->assertDatabaseHas('fundings', [
            'email' => $this->user->email,
            'reference' => 'PV_REF_1001',
            'funding_type' => 'Automatic Funding',
        ]);

        // Check transactions table
        $this->assertDatabaseHas('transactions', [
            'user_email' => $this->user->email,
            'transaction_id' => 'PV_REF_1001',
            'status' => 'success',
        ]);

        // Check payment webhook events
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider' => 'payvessel',
            'reference' => 'PV_REF_1001',
            'processing_status' => 'succeeded',
        ]);
    }

    #[Test]
    public function it_safely_credits_small_payvessel_deposit_without_crashing()
    {
        $payload = [
            'event' => 'transfer.success',
            'transaction' => [
                'id' => 'PV_TX_SMALL_1',
                'reference' => 'PV_REF_SMALL_1',
                'amount' => 30.00,
            ],
            'order' => [
                'settlement_amount' => 30.00,
                'currency' => 'NGN',
            ],
            'customer' => [
                'email' => 'adebayo@fuwa.ng',
            ],
        ];

        $json = json_encode($payload);
        $signature = hash_hmac('sha512', $json, $this->pvSecret);

        $response = $this->withHeaders([
            'PAYVESSEL_HTTP_SIGNATURE' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/payvessel', $payload);

        $response->assertStatus(200);

        // Should credit the full 30.00 since it is smaller than fee
        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(30.00, (float) $balance->user_balance);
    }

    #[Test]
    public function it_resolves_user_via_virtual_account_number_when_email_differs()
    {
        BankDetail::create([
            'email' => $this->user->email,
            'psb9' => '9988776699',
            'account_name' => 'Fuwa / Adebayo Test',
        ]);

        // The bank payload gives sender's personal email, not Fuwa email
        $payload = [
            'event' => 'transfer.success',
            'transaction' => [
                'id' => 'PV_TX_DIFF_EMAIL',
                'reference' => 'PV_REF_DIFF_EMAIL',
                'amount' => 1000.00,
            ],
            'order' => [
                'settlement_amount' => 1000.00,
                'currency' => 'NGN',
                'bank_account' => '9988776699',
            ],
            'customer' => [
                'email' => 'sender_foreign_bank@gmail.com',
            ],
        ];

        $json = json_encode($payload);
        $signature = hash_hmac('sha512', $json, $this->pvSecret);

        $response = $this->withHeaders([
            'payvessel-http-signature' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/payvessel', $payload);

        $response->assertStatus(200);

        // Should find user via psb9 virtual account number and credit 1000 - 50 = 950
        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(950.00, (float) $balance->user_balance);
    }

    #[Test]
    public function it_successfully_credits_wallet_on_palmpay_webhook()
    {
        BankDetail::create([
            'email' => $this->user->email,
            'palmpay' => '7788990011',
            'account_name' => 'Fuwa / Adebayo Test',
        ]);

        $payload = [
            'transaction_id' => 'PP_TX_5001',
            'settlement_amount' => 2000.00,
            'transaction_status' => 'success',
            'currency' => 'NGN',
            'customer' => [
                'email' => 'adebayo@fuwa.ng',
            ],
            'account_number' => '7788990011',
        ];

        $json = json_encode($payload);
        $signature = hash_hmac('sha256', $json, $this->ppSecret);

        $response = $this->withHeaders([
            'PAYMENTPOINT_SIGNATURE' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/palmpay', $payload);

        $response->assertStatus(200);

        // 2000 - 1% (20) = 1980
        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(1980.00, (float) $balance->user_balance);
    }

    #[Test]
    public function it_successfully_credits_wallet_on_monnify_webhook()
    {
        BankDetail::create([
            'email' => $this->user->email,
            'Wema_account' => '1234509876',
            'account_reference' => 'FUWA-MNFY-REF1',
            'account_name' => 'Fuwa / Adebayo Test',
        ]);

        $payload = [
            'eventType' => 'SUCCESSFUL_TRANSACTION',
            'eventData' => [
                'transactionReference' => 'MNFY_TX_8801',
                'paymentReference' => 'PAY_REF_8801',
                'amountPaid' => 3000.00,
                'settlementAmount' => 3000.00,
                'currency' => 'NGN',
                'customer' => [
                    'email' => 'adebayo@fuwa.ng',
                ],
                'destinationAccountInformation' => [
                    'accountNumber' => '1234509876',
                ],
            ],
        ];

        $json = json_encode($payload);
        $signature = hash_hmac('sha512', $json, $this->mfSecret);

        $response = $this->withHeaders([
            'monnify-signature' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/monnify', $payload);

        $response->assertStatus(200);

        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(3000.00, (float) $balance->user_balance);
    }

    #[Test]
    public function it_is_idempotent_and_prevents_double_crediting()
    {
        $payload = [
            'event' => 'transfer.success',
            'transaction' => [
                'id' => 'PV_TX_REPLAY_1',
                'reference' => 'PV_REF_REPLAY_1',
                'amount' => 1000.00,
            ],
            'order' => [
                'settlement_amount' => 1000.00,
                'currency' => 'NGN',
            ],
            'customer' => [
                'email' => 'adebayo@fuwa.ng',
            ],
        ];

        $json = json_encode($payload);
        $signature = hash_hmac('sha512', $json, $this->pvSecret);

        // First delivery
        $res1 = $this->withHeaders([
            'payvessel-http-signature' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/payvessel', $payload);

        $res1->assertStatus(200);
        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(950.00, (float) $balance->user_balance);

        // Second delivery (replay/retry from gateway)
        $res2 = $this->withHeaders([
            'payvessel-http-signature' => $signature,
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/payvessel', $payload);

        $res2->assertStatus(200);

        // Balance should still be 950.00, NOT 1900.00!
        $balanceAfter = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(950.00, (float) $balanceAfter->user_balance);
    }

    #[Test]
    public function it_rejects_invalid_signatures_with_403()
    {
        $payload = [
            'event' => 'transfer.success',
            'transaction' => [
                'reference' => 'PV_REF_FAKE',
            ],
            'order' => [
                'settlement_amount' => 1000.00,
            ],
            'customer' => [
                'email' => 'adebayo@fuwa.ng',
            ],
        ];

        $response = $this->withHeaders([
            'payvessel-http-signature' => 'invalid_fake_signature_hash',
            'Content-Type' => 'application/json',
        ])->postJson('/webhooks/payvessel', $payload);

        $response->assertStatus(403);

        $balance = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(0.00, (float) $balance->user_balance);
    }

    #[Test]
    public function similar_manual_credit_does_not_suppress_a_genuine_webhook()
    {
        BankDetail::create([
            'email' => $this->user->email,
            'psb9' => '9988776655',
            'account_name' => 'Fuwa / Adebayo Test',
        ]);

        // Simulate admin manually crediting the user earlier
        $manualRef = (string) \Illuminate\Support\Str::uuid();
        app(\App\Services\WalletService::class)->credit(
            $this->user,
            4950.00,
            'Admin Credit: Manual funding for failed webhook',
            $manualRef
        );

        DB::table('fundings')->insert([
            'email' => $this->user->email,
            'amount' => 4950.00,
            'reference' => $manualRef,
            'description' => 'Manual funding for failed webhook',
            'funding_type' => 'Admin Credit',
            'fullname' => 'admin@fuwa.ng',
            'created_at' => now()->subMinutes(15),
            'updated_at' => now()->subMinutes(15),
        ]);

        $balanceBefore = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(4950.00, (float) $balanceBefore->user_balance);

        // Webhook event was pending in database
        $event = PaymentWebhookEvent::create([
            'provider' => 'payvessel',
            'event_type' => 'transfer.success',
            'reference' => 'PV_REF_MANUAL_PROTECTED',
            'email' => $this->user->email,
            'amount' => 5000.00,
            'signature_valid' => true,
            'payload' => [
                'order' => [
                    'settlement_amount' => 5000.00,
                    'bank_account' => '9988776655',
                ],
                'customer' => [
                    'email' => $this->user->email,
                ],
                'transaction' => [
                    'reference' => 'PV_REF_MANUAL_PROTECTED',
                ],
            ],
            'processing_status' => 'pending',
            'created_at' => now()->subMinutes(20),
        ]);

        // Run the processor job
        \App\Jobs\ProcessPaymentWebhookEvent::dispatchSync($event->id);

        // Batch 11, P1-18: amount similarity proves nothing. The
        // manual credit carried a different reference, so this
        // genuine transfer credits on top: 4950 + 4950.
        $balanceAfter = AccountBalance::where('email', $this->user->email)->first();
        $this->assertEquals(9900.00, (float) $balanceAfter->user_balance);

        $event->refresh();
        $this->assertEquals('succeeded', $event->processing_status);
        $this->assertStringNotContainsString('Resolved via existing manual credit', (string) $event->processing_error);
    }

    #[Test]
    public function paystack_credits_when_received_amount_differs_only_by_rounding(): void
    {
        // Production case 2026-12-07: the intent expected 1015.25
        // but Paystack reported 1015.23, and the funding died on
        // the exact-match amount check. A variance of one naira or
        // less is gateway rounding; credit what actually arrived.
        config(['services.paystack.secret' => 'test-paystack-secret']);
        PaymentIntent::create([
            'user_id' => $this->user->id,
            'reference' => 'NXS-VARIANCE',
            'gateway' => 'paystack',
            'amount_expected' => 1015.25,
            'currency' => 'NGN',
            'status' => 'pending',
        ]);
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 202,
                'reference' => 'NXS-VARIANCE',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 101523,
                'fees' => 1523,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $payload, ['x-paystack-signature' => $signature])->assertOk();
        $this->assertEquals(1000.00, (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance'));
    }

    #[Test]
    public function paystack_credits_received_amount_when_transfer_lands_short(): void
    {
        // Production pattern 2026-12-03..10: seven fundings stranded
        // on "Amount mismatch" because bank/POS transfers arrived
        // different from the amount typed when starting the funding.
        // Identified money is credited at the amount that arrived.
        config(['services.paystack.secret' => 'test-paystack-secret']);
        PaymentIntent::create([
            'user_id' => $this->user->id,
            'reference' => 'NXS-BIGDIFF',
            'gateway' => 'paystack',
            'amount_expected' => 1015.25,
            'currency' => 'NGN',
            'status' => 'pending',
        ]);
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 303,
                'reference' => 'NXS-BIGDIFF',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 50000,
                'fees' => 750,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $payload, ['x-paystack-signature' => $signature])->assertOk();
        $this->assertEquals(492.50, (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance'));
        $this->assertSame(1, DB::table('fundings')->where('reference', 'NXS-BIGDIFF')->count());
    }

    #[Test]
    public function paystack_credits_received_amount_when_transfer_exceeds_intent(): void
    {
        // Production case 2026-12-10: agent started a 3,000 funding
        // and transferred 3,147.21; the wallet was never credited.
        config(['services.paystack.secret' => 'test-paystack-secret']);
        PaymentIntent::create([
            'user_id' => $this->user->id,
            'reference' => 'NXS-OVERPAID',
            'gateway' => 'paystack',
            'amount_expected' => 3000.00,
            'currency' => 'NGN',
            'status' => 'pending',
        ]);
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 404,
                'reference' => 'NXS-OVERPAID',
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => 314721,
                'fees' => 14721,
                'customer' => ['email' => $this->user->email],
            ],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'test-paystack-secret');
        $this->postJson('/webhooks/paystack', $payload, ['x-paystack-signature' => $signature])->assertOk();
        // 3,147.21 paid = 3,000 funding + 147.21 charge (1.5% + 100 flat).
        $this->assertEquals(3000.00, (float) AccountBalance::where('user_id', $this->user->id)->value('user_balance'));
    }

    #[Test]
    public function failed_webhook_alerts_admins_once_per_distinct_failure(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \App\Models\SystemSetting::set('agent_support_email', 'ops@fuwa.ng');

        $event = PaymentWebhookEvent::create([
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'provider_event_id' => '505',
            'reference' => 'NXS-UNKNOWN-USER',
            'email' => 'ghost@example.com',
            'amount' => 2500.00,
            'signature_valid' => true,
            'payload' => [
                'event' => 'charge.success',
                'data' => [
                    'id' => 505,
                    'reference' => 'NXS-UNKNOWN-USER',
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 250000,
                    'customer' => ['email' => 'ghost@example.com'],
                ],
            ],
            'processing_status' => 'pending',
        ]);

        foreach ([1, 2] as $attempt) {
            try {
                \App\Jobs\ProcessPaymentWebhookEvent::dispatchSync($event->id);
            } catch (\Throwable) {
                // Expected: user not found.
            }
        }

        $this->assertSame('failed', $event->refresh()->processing_status);
        // One alert for the first failure; the identical retry stays quiet.
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\AdminFundingFailureMail::class, 1);
    }
}

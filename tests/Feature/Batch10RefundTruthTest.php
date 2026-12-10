<?php

namespace Tests\Feature;

use App\Mail\AdminRefundFailureMail;
use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\FeatureToggle;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationPrice;
use App\Models\VerificationResult;
use App\Services\PaidActionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class Batch10RefundTruthTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(float $balance = 1000): User
    {
        $user = User::create([
            'fullname' => 'Refund Customer',
            'username' => 'refund_' . uniqid(),
            'email' => 'refund_' . uniqid() . '@example.com',
            'password' => Hash::make('secret'),
            'user_status' => 'active',
        ]);
        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $balance,
            'api_key' => 'user',
        ]);
        return $user;
    }

    private function balance(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->firstOrFail()->user_balance;
    }

    private function debit(User $user, float $amount, string $txId, string $status = 'success'): void
    {
        $before = $this->balance($user);
        AccountBalance::where('user_id', $user->id)->update(['user_balance' => $before - $amount]);
        Transaction::create([
            'user_email' => $user->email,
            'order_type' => 'Test Service',
            'balance_before' => $before,
            'balance_after' => $before - $amount,
            'transaction_id' => $txId,
            'status' => $status,
        ]);
    }

    public function test_refund_exact_amount_once_double_call_credits_once(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $this->debit($user, 250, 'DEBIT-B10-1');
        $wallet = app(WalletService::class);

        $first = $wallet->failAndRefundDetailed($user, 250, 'Test Service', 'DEBIT-B10-1');
        $second = $wallet->failAndRefundDetailed($user, 250, 'Test Service', 'DEBIT-B10-1');

        $this->assertTrue($first['ok']);
        $this->assertTrue($first['applied']);
        $this->assertTrue($second['ok']);
        $this->assertFalse($second['applied']);
        $this->assertTrue($second['duplicate']);
        $this->assertSame(1000.0, $this->balance($user));
        $this->assertSame(1, Transaction::where('transaction_id', 'DEBIT-B10-1-RF')->count());
    }

    public function test_legacy_rf_credit_blocks_second_refund(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $this->debit($user, 800, 'BVNRET-B10');
        // Legacy BVN auto-refund shape already credited the wallet.
        app(WalletService::class)->credit($user, 800, 'Refund – BVN Retrieval Not Found', 'RF-BVNRET-B10');

        $result = app(WalletService::class)->failAndRefundDetailed($user, 800, 'BVN Retrieval Not Found', 'BVNRET-B10');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertSame(1000.0, $this->balance($user));
        $this->assertSame('refunded', Transaction::where('transaction_id', 'BVNRET-B10')->firstOrFail()->status);
    }

    public function test_debit_stamped_refunded_without_credit_is_repaired(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $this->debit($user, 300, 'DEBIT-B10-2', 'refunded');

        $result = app(WalletService::class)->failAndRefundDetailed($user, 300, 'Test Service', 'DEBIT-B10-2');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['applied']);
        $this->assertSame(1000.0, $this->balance($user));
    }

    public function test_amount_mismatch_fails_and_alerts_admins(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $this->debit($user, 250, 'DEBIT-B10-3');

        $result = app(WalletService::class)->failAndRefundDetailed($user, 999, 'Test Service', 'DEBIT-B10-3');

        $this->assertFalse($result['ok']);
        $this->assertSame(750.0, $this->balance($user));
        Mail::assertQueued(AdminRefundFailureMail::class);
    }

    public function test_credit_duplicate_shapes(): void
    {
        Mail::fake();
        $user = $this->makeUser(0);
        $wallet = app(WalletService::class);

        $this->assertTrue($wallet->credit($user, 500, 'Wallet Funding', 'FUND-B10')['ok']);
        // Same successful credit, exact amount: duplicate ok.
        $dup = $wallet->credit($user, 500, 'Wallet Funding – Paystack', 'FUND-B10');
        $this->assertTrue($dup['ok']);
        $this->assertTrue($dup['duplicate']);
        // Different amount under same reference: conflict.
        $this->assertFalse($wallet->credit($user, 700, 'Wallet Funding', 'FUND-B10')['ok']);
        // Reusing a debit id as a credit: conflict.
        $this->debit($user, 100, 'DEBIT-B10-4');
        $this->assertFalse($wallet->credit($user, 100, 'Refund', 'DEBIT-B10-4')['ok']);
        $this->assertSame(400.0, $this->balance($user));
    }

    public function test_paid_action_soft_failure_refunds_and_reports_failure(): void
    {
        Mail::fake();
        $user = $this->makeUser();

        $paid = app(PaidActionService::class)->run($user, 400, 'API: Test', 'TST', function () {
            return ['ok' => false, 'message' => 'Provider rejected the request.'];
        });

        $this->assertFalse($paid['ok']);
        $this->assertTrue($paid['refunded']);
        $this->assertStringContainsString('Your wallet has been refunded.', $paid['message']);
        $this->assertSame(1000.0, $this->balance($user));
        $this->assertSame('refunded', Transaction::where('transaction_id', $paid['txId'])->firstOrFail()->status);
    }

    public function test_paid_action_status_false_refunds(): void
    {
        Mail::fake();
        $user = $this->makeUser();

        $paid = app(PaidActionService::class)->run($user, 150, 'API: Test', 'TST', function () {
            return ['status' => false, 'message' => 'Not found.'];
        });

        $this->assertFalse($paid['ok']);
        $this->assertSame(1000.0, $this->balance($user));
    }

    public function test_paid_action_refund_failure_is_honest_and_alerts(): void
    {
        Mail::fake();
        $user = $this->makeUser();

        $paid = app(PaidActionService::class)->run($user, 400, 'API: Test', 'TST', function ($txId) use ($user) {
            // A conflicting entry already owns the refund reference.
            Transaction::create([
                'user_email' => $user->email,
                'order_type' => 'Conflicting entry',
                'balance_before' => 600,
                'balance_after' => 601,
                'transaction_id' => $txId . '-RF',
                'status' => 'success',
            ]);
            throw new \RuntimeException('Provider exploded.');
        });

        $this->assertFalse($paid['ok']);
        $this->assertFalse($paid['refunded']);
        $this->assertStringContainsString('could not be completed automatically', $paid['message']);
        Mail::assertQueued(AdminRefundFailureMail::class);
    }

    public function test_failed_personalization_submit_refunds_exact_debit(): void
    {
        Mail::fake();
        FeatureToggle::query()->updateOrCreate(
            ['feature_name' => 'identity_verification'],
            ['is_active' => true]
        );
        $user = $this->makeUser(5000);
        $user->forceFill(['email_verified_at' => now()])->save();
        VerificationPrice::create([
            'nin_by_nin_price' => 200,
            'validation_price' => 500,
            'ipe_clearance_price' => 700,
            'personalization_price' => 100,
        ]);
        ApiCenter::create([
            'robosttech_api_key' => 'robost-key-test',
            'robosttech_endpoint_personalization' => 'https://robosttech.com/api/personalization',
        ]);
        CustomApi::create([
            'name' => 'Band 1 API',
            'service_type' => 'personalization',
            'provider_identifier' => 'robosttech',
            'endpoint' => 'https://robosttech.com/api/personalization',
            'api_key' => 'robost-key-test',
            'status' => true,
            'priority' => 1,
            'supported_modes' => ['personalization', 'personalization_status'],
        ]);
        Http::fake([
            'https://robosttech.com/api/personalization' => Http::response([
                'success' => true,
                'request_status' => 'failed',
                'message' => 'Record not found.',
            ], 200),
        ]);

        $response = $this->actingAs($user)->postJson(route('services.personalization.verify'), [
            'tracking_id' => 'TRK-B10-FAIL',
            'network_band' => 'band_1',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', false);
        $response->assertJsonPath('refunded', true);
        $this->assertSame(5000.0, $this->balance($user));
        $record = VerificationResult::where('identifier', 'TRK-B10-FAIL')->firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertNotEmpty($record->response_data['wallet_transaction_id'] ?? null);
        $this->assertSame(100.0, (float) ($record->response_data['amount_paid'] ?? 0));
        $this->assertTrue($record->response_data['refunded'] ?? false);
    }
}

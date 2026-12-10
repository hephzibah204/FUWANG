<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\VtuTransaction;
use App\Services\ClubkonnectPrintingService;
use App\Services\VirtualAccounts\Providers\MonnifyVirtualAccountProvider;
use App\Services\VirtualAccounts\VirtualAccountService;
use App\Services\VtuSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch13VtuVirtualAccountTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'batch13@example.com'): User
    {
        return User::create([
            'fullname' => 'Batch Thirteen',
            'username' => 'batch13'.substr(md5($email), 0, 6),
            'email' => $email,
            'password' => 'password',
            'number' => '08012345678',
        ]);
    }

    /** Wallet debited $total for a pending PIN order of $quantity. */
    private function pinOrder(User $user, string $ref, int $quantity, float $total, string $service = 'vtu_recharge_card'): VtuTransaction
    {
        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => 1000 - $total,
            'api_key' => 'user',
        ]);
        Transaction::create([
            'user_email' => $user->email,
            'order_type' => 'Recharge Card Printing',
            'balance_before' => 1000,
            'balance_after' => 1000 - $total,
            'transaction_id' => $ref,
            'status' => 'pending',
        ]);

        return VtuTransaction::create([
            'user_id' => $user->id,
            'service_type' => $service,
            'direction' => 'debit',
            'amount' => $total,
            'fee' => 0,
            'total' => $total,
            'transaction_id' => $ref,
            'status' => 'pending',
            'request_payload' => ['quantity' => $quantity],
        ]);
    }

    private function balance(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->value('user_balance');
    }

    #[Test]
    public function short_pin_response_refunds_the_difference(): void
    {
        $user = $this->makeUser();
        $tx = $this->pinOrder($user, 'RCP-SHORT1', 3, 300);

        $settled = app(VtuSettlementService::class)->settle($tx, 'success', [
            'pins' => [
                ['pin' => '1111222233334444', 'sno' => 'S1'],
                ['pin' => '5555666677778888', 'sno' => 'S2'],
                ['pin' => '', 'sno' => 'S3'],
            ],
        ]);

        $this->assertSame('success', $settled->status);
        // One of three PINs missing: 100 of the 300 debit comes back.
        $this->assertSame(800.0, $this->balance($user));
        $this->assertSame(2, $settled->response_payload['_pin_shortfall']['delivered_quantity']);
        $this->assertSame(100.0, (float) $settled->response_payload['_pin_shortfall']['refund_amount']);
        $this->assertTrue(Transaction::where('transaction_id', 'RCP-SHORT1-PIN-SHORTFALL-1')->exists());
    }

    #[Test]
    public function zero_pins_is_pending_not_success_and_later_failure_refunds(): void
    {
        $user = $this->makeUser();
        $tx = $this->pinOrder($user, 'RCP-ZERO1', 2, 200);

        $settled = app(VtuSettlementService::class)->settle($tx, 'success', ['pins' => []]);
        $this->assertSame('pending', $settled->status);
        $this->assertSame(800.0, $this->balance($user));

        $settled = app(VtuSettlementService::class)->settle($settled, 'failed', ['status' => 'failed']);
        $this->assertSame('failed', $settled->status);
        $this->assertSame(1000.0, $this->balance($user));
    }

    #[Test]
    public function blank_exam_pin_is_not_success(): void
    {
        $user = $this->makeUser();
        $tx = $this->pinOrder($user, 'WAEC-BLANK1', 1, 4000, 'vtu_epin');
        // Balance fixture assumed 1000 start; fix the debit shape.
        AccountBalance::where('user_id', $user->id)->update(['user_balance' => 1000]);
        Transaction::where('transaction_id', 'WAEC-BLANK1')->update(['balance_before' => 5000, 'balance_after' => 1000]);

        foreach ([['pin' => ''], ['pin' => '-'], ['pins' => [['pin' => '  ', 'sno' => 'S1']]]] as $payload) {
            $settled = app(VtuSettlementService::class)->settle($tx->fresh(), 'success', $payload);
            $this->assertSame('pending', $settled->status);
        }
        $this->assertSame(1000.0, $this->balance($user));

        $settled = app(VtuSettlementService::class)->settle($tx->fresh(), 'success', ['pin' => '123456789012', 'serial' => 'W1']);
        $this->assertSame('success', $settled->status);
    }

    #[Test]
    public function order_received_is_pending_not_success(): void
    {
        Http::fake([
            '*nellobytesystems.com*' => Http::response(['status' => 'ORDER_RECEIVED', 'orderid' => 'ORD-1'], 200),
        ]);

        $result = app(ClubkonnectPrintingService::class)->purchase(
            'vtu_data_card',
            ['network' => 'MTN', 'quantity' => 5, 'plan_type' => '1'],
            'RCP-ORDER1'
        );

        $this->assertFalse($result['status']);
        $this->assertTrue($result['pending']);
    }

    #[Test]
    public function pending_or_blank_virtual_accounts_are_not_presented_and_success_needs_active(): void
    {
        $user = $this->makeUser();
        VirtualAccount::create([
            'user_id' => $user->id, 'gateway' => 'monnify',
            'account_number' => '9000000001', 'bank_name' => 'Wema Bank',
            'account_name' => 'Batch Thirteen', 'currency' => 'NGN', 'status' => 'pending',
        ]);
        VirtualAccount::create([
            'user_id' => $user->id, 'gateway' => 'paystack',
            'account_number' => '', 'bank_name' => 'Wema Bank',
            'account_name' => 'Batch Thirteen', 'currency' => 'NGN', 'status' => 'active',
        ]);
        VirtualAccount::create([
            'user_id' => $user->id, 'gateway' => 'flutterwave',
            'account_number' => '9000000002', 'bank_name' => '',
            'account_name' => 'Batch Thirteen', 'currency' => 'NGN', 'status' => 'active',
        ]);

        $service = app(VirtualAccountService::class);
        $this->assertSame([], $service->presentAccounts($user));

        $result = $service->ensureAccounts($user);
        $this->assertFalse($result['status']);
        $this->assertTrue($result['pending']);
        $this->assertSame([], $result['accounts']);

        VirtualAccount::create([
            'user_id' => $user->id, 'gateway' => 'palmpay',
            'account_number' => '9000000003', 'bank_name' => 'PalmPay',
            'account_name' => 'Batch Thirteen', 'currency' => 'NGN', 'status' => 'active',
        ]);

        $presented = $service->presentAccounts($user);
        $this->assertCount(1, $presented);
        $this->assertSame('9000000003', $presented[0]['accountNumber']);
        $this->assertTrue($service->ensureAccounts($user)['status']);
    }

    #[Test]
    public function provider_pending_status_is_persisted_not_active(): void
    {
        ApiCenter::create([
            'monnify_api_key' => 'mn_key',
            'monnify_secret_key' => 'mn_secret',
            'monnify_contract_code' => 'mn_contract',
        ]);
        $user = $this->makeUser();
        \App\Models\VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'bvn_verification',
            'identifier' => '22209291663',
            'provider_name' => 'Test',
            'response_data' => ['bvn' => '22209291663'],
            'status' => 'success',
            'reference_id' => 'BVN-BATCH13',
        ]);

        Http::fake([
            'https://api.monnify.com/api/v1/auth/login' => Http::response([
                'responseBody' => ['accessToken' => 'token'],
            ], 200),
            'https://api.monnify.com/api/v2/bank-transfer/reserved-accounts' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => [
                    'status' => 'PENDING',
                    'accountName' => 'Batch Thirteen',
                    'accounts' => [
                        ['bankName' => 'Wema Bank', 'accountNumber' => '9000000010'],
                        ['bankName' => '', 'accountNumber' => ''],
                    ],
                ],
            ], 200),
        ]);

        $result = app(MonnifyVirtualAccountProvider::class)->create($user);
        $this->assertTrue($result->ok, (string) $result->message);
        $this->assertSame('pending', $result->status);

        $row = VirtualAccount::where('user_id', $user->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('pending', $row->status);
        $this->assertNull($row->activated_at);
        $this->assertSame([], app(VirtualAccountService::class)->presentAccounts($user));
    }

    #[Test]
    public function blades_only_show_success_with_real_pin_or_active_account(): void
    {
        foreach (['jamb', 'nabteb', 'neco', 'waec'] as $exam) {
            $blade = file_get_contents(resource_path("views/services/education/{$exam}.blade.php"));
            $this->assertStringContainsString("deliveredPin !== '-'", $blade, $exam);
            $this->assertStringContainsString('response.pending', $blade, $exam);
        }

        $dashboard = file_get_contents(resource_path('views/dashboard.blade.php'));
        $this->assertStringContainsString("a.status || '') === 'active'", $dashboard);
        $this->assertStringNotContainsString('Accounts regenerated successfully', $dashboard);

        $fund = file_get_contents(resource_path('views/wallet/fund.blade.php'));
        $this->assertStringContainsString("a.status || '') === 'active'", $fund);
    }
}

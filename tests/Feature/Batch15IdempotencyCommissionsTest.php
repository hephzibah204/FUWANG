<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\EnrollmentAgent;
use App\Models\LicenseDiscountCode;
use App\Models\LicenseDiscountRedemption;
use App\Models\Referral;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VtuTransaction;
use App\Services\LicenseDiscountService;
use App\Services\PaidActionService;
use App\Services\Referrals\ReferralService;
use App\Services\VtuReconciliationService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class Batch15IdempotencyCommissionsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(float $balance = 10000): User
    {
        $user = User::create([
            'fullname' => 'Batch Fifteen',
            'username' => 'b15_' . uniqid(),
            'email' => 'b15_' . uniqid() . '@example.com',
            'password' => Hash::make('secret'),
            'user_status' => 'active',
        ]);
        AccountBalance::create([
            'user_id' => $user->id, 'email' => $user->email,
            'user_balance' => $balance, 'api_key' => 'user',
        ]);
        return $user;
    }

    private function makeAgent(User $user): EnrollmentAgent
    {
        return EnrollmentAgent::create([
            'user_id' => $user->id, 'full_name' => 'Batch Agent',
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'residential_address' => 'A', 'office_address' => 'B',
            'bvn' => '12345678901', 'nin' => '12345678901', 'state' => 'Lagos',
            'status' => 'pending', 'license_status' => 'unpaid',
        ]);
    }

    private function balance(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->firstOrFail()->user_balance;
    }

    private function enableMatrix(): void
    {
        SystemSetting::set('matrix_enabled', 'true');
        SystemSetting::set('matrix_depth', 1);
        SystemSetting::set('matrix_level_1_percentage', 10);
    }

    private function refer(User $referrer, User $referred): void
    {
        Referral::create([
            'referrer_user_id' => $referrer->id,
            'referred_user_id' => $referred->id,
            'referral_code' => 'B15CODE',
            'status' => 'funded',
            'registered_at' => now(),
            'reward_amount' => 0,
            'reward_status' => 'none',
        ]);
    }

    public function test_double_submit_same_key_debits_once_and_replays_reference(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $paid = app(PaidActionService::class);
        $calls = 0;
        $action = function () use (&$calls) {
            $calls++;
            return ['status' => true, 'reference_id' => 'REF-ONE'];
        };

        $first = $paid->run($user, 500, 'Test Service', 'TST', $action, 'key-1', ['identifier' => '123']);
        $second = $paid->run($user, 500, 'Test Service', 'TST', $action, 'key-1', ['identifier' => '123']);

        $this->assertTrue($first['ok']);
        $this->assertTrue($second['ok']);
        $this->assertTrue($second['replayed'] ?? false);
        $this->assertSame($first['txId'], $second['txId']);
        $this->assertSame(1, $calls);
        $this->assertSame(9500.0, $this->balance($user));
    }

    public function test_same_key_different_payload_refused_without_debit(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $paid = app(PaidActionService::class);

        $paid->run($user, 500, 'Test Service', 'TST', fn () => ['status' => true], 'key-2', ['identifier' => '123']);
        $conflict = $paid->run($user, 500, 'Test Service', 'TST', fn () => ['status' => true], 'key-2', ['identifier' => '999']);

        $this->assertFalse($conflict['ok']);
        $this->assertTrue($conflict['conflict'] ?? false);
        $this->assertSame(9500.0, $this->balance($user));
    }

    public function test_commission_once_on_success_none_on_failure_or_pending(): void
    {
        Mail::fake();
        $this->enableMatrix();
        $referrer = $this->makeUser(0);
        $buyer = $this->makeUser();
        $this->refer($referrer, $buyer);
        $paid = app(PaidActionService::class);

        $paid->run($buyer, 1000, 'Test Service', 'TST', fn () => ['status' => true], 'key-ok', ['identifier' => '1']);
        // Replay must not pay commission again.
        $paid->run($buyer, 1000, 'Test Service', 'TST', fn () => ['status' => true], 'key-ok', ['identifier' => '1']);
        $this->assertSame(100.0, $this->balance($referrer));

        $paid->run($buyer, 1000, 'Test Service', 'TST', fn () => ['ok' => false, 'message' => 'No result'], 'key-fail', ['identifier' => '2']);
        $this->assertSame(100.0, $this->balance($referrer));

        $pending = $paid->run($buyer, 1000, 'Test Service', 'TST', fn () => ['status' => 'pending'], 'key-pend', ['identifier' => '3']);
        $this->assertTrue($pending['pending']);
        $this->assertSame(100.0, $this->balance($referrer));
    }

    public function test_commission_clawed_back_on_refund(): void
    {
        Mail::fake();
        $this->enableMatrix();
        $referrer = $this->makeUser(0);
        $buyer = $this->makeUser();
        $this->refer($referrer, $buyer);

        $result = app(PaidActionService::class)->run($buyer, 1000, 'Test Service', 'TST', fn () => ['status' => true], 'key-claw', ['identifier' => '1']);
        $this->assertSame(100.0, $this->balance($referrer));
        $this->assertSame(9000.0, $this->balance($buyer));

        $refund = app(WalletService::class)->failAndRefundDetailed($buyer, 1000, 'Test Service', $result['txId']);
        $this->assertTrue($refund['ok']);
        $this->assertSame(10000.0, $this->balance($buyer));
        $this->assertSame(0.0, $this->balance($referrer));

        // Second refund call changes nothing.
        app(WalletService::class)->failAndRefundDetailed($buyer, 1000, 'Test Service', $result['txId']);
        $this->assertSame(0.0, $this->balance($referrer));
    }

    public function test_self_and_cycle_referrals_never_pay_buyer(): void
    {
        Mail::fake();
        $this->enableMatrix();
        SystemSetting::set('matrix_depth', 3);
        SystemSetting::set('matrix_level_2_percentage', 10);
        SystemSetting::set('matrix_level_3_percentage', 10);
        $a = $this->makeUser();
        $b = $this->makeUser(0);
        $this->refer($b, $a);
        $this->refer($a, $b); // cycle A <-> B

        app(ReferralService::class)->processTransaction($a, 1000, 'SRC-CYCLE-1');

        $this->assertSame(100.0, $this->balance($b));
        $this->assertSame(10000.0, $this->balance($a));
    }

    public function test_discount_last_use_reserved_once_and_percent_clamped(): void
    {
        $service = app(LicenseDiscountService::class);
        $code = LicenseDiscountCode::create([
            'code' => 'B15LAST', 'percent' => 150, 'max_uses' => 1, 'is_active' => true,
        ]);
        $quote = $service->quote($code, 1000);
        $this->assertSame(0.0, $quote['payable']);

        $code->update(['percent' => 50]);
        $userOne = $this->makeUser();
        $userTwo = $this->makeUser();
        $agentOne = $this->makeAgent($userOne);
        $agentTwo = $this->makeAgent($userTwo);

        $service->reserve($code, $userOne, $agentOne, 'LIC-1', 500);
        $this->expectException(\DomainException::class);
        $service->reserve($code, $userTwo, $agentTwo, 'LIC-2', 500);
    }

    public function test_stale_discount_reservation_expires_and_frees_use(): void
    {
        $service = app(LicenseDiscountService::class);
        $code = LicenseDiscountCode::create([
            'code' => 'B15STALE', 'percent' => 50, 'max_uses' => 1, 'is_active' => true,
        ]);
        $userOne = $this->makeUser();
        $userTwo = $this->makeUser();
        $agentOne = $this->makeAgent($userOne);
        $agentTwo = $this->makeAgent($userTwo);

        $reservation = $service->reserve($code, $userOne, $agentOne, 'LIC-OLD', 500);
        LicenseDiscountRedemption::where('id', $reservation->id)
            ->update(['updated_at' => now()->subDays(2)]);

        $fresh = $service->reserve($code, $userTwo, $agentTwo, 'LIC-NEW', 500);
        $this->assertSame('LIC-NEW', $fresh->reference);
    }

    public function test_vtu_pending_age_sweep_refunds_stranded_debit(): void
    {
        Mail::fake();
        $user = $this->makeUser(9000);
        Transaction::create([
            'user_email' => $user->email, 'order_type' => 'vtu_airtime',
            'balance_before' => 10000, 'balance_after' => 9000,
            'transaction_id' => 'VTU-B15-OLD', 'status' => 'pending',
        ]);
        $tx = VtuTransaction::create([
            'user_id' => $user->id, 'service_type' => 'vtu_airtime',
            'direction' => 'debit', 'amount' => 1000, 'fee' => 0, 'total' => 1000,
            'transaction_id' => 'VTU-B15-OLD', 'status' => 'pending',
            'request_payload' => [], 'response_payload' => [],
        ]);
        VtuTransaction::where('id', $tx->id)->update(['created_at' => now()->subDays(4)]);

        $settled = app(VtuReconciliationService::class)->reconcile($tx->fresh());

        $this->assertSame('failed', $settled->status);
        $this->assertSame(10000.0, $this->balance($user));
    }
}

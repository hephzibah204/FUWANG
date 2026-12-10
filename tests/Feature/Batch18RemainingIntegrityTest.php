<?php

namespace Tests\Feature;

use App\Models\AgentLicenseTransaction;
use App\Models\CustomApi;
use App\Models\EnrollmentAgent;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Admin\RevenueBreakdownService;
use App\Services\Admin\RevenueService;
use App\Services\KycService;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class Batch18RemainingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function tx(string $type, float $before, float $after, string $status = 'success'): void
    {
        Transaction::create([
            'user_email' => 'buyer@example.com', 'order_type' => $type,
            'balance_before' => $before, 'balance_after' => $after,
            'transaction_id' => 'T' . uniqid(), 'status' => $status,
        ]);
    }

    public function test_revenue_single_definition(): void
    {
        $this->tx('NIN Verification', 1000, 300);          // 700 sale
        $this->tx('Driver License Verification', 1000, 500); // 500 sale, must count
        $this->tx('Wallet Funding', 0, 5000);              // credit, not revenue
        $this->tx('Refund: NIN Verification', 300, 1000);  // 700 refund, subtract
        $this->tx('Commission Credit', 0, 100);            // not revenue
        $this->tx('Agent License', 200000, 0);             // duplicate of licence row
        $this->tx('NIN Verification', 1000, 300, 'failed'); // not counted

        $agent = EnrollmentAgent::create([
            'user_id' => User::factory()->create()->id, 'full_name' => 'Rev Agent', 'phone_number' => '08012345678',
            'residential_address' => 'x', 'office_address' => 'y', 'state' => 'Lagos',
            'status' => 'approved', 'accepted_terms' => true, 'license_status' => 'paid', 'bvn' => '12345678901', 'nin' => '12345678901',
        ]);
        AgentLicenseTransaction::create([
            'agent_id' => $agent->id, 'user_id' => $agent->user_id, 'amount' => 200000, 'payment_method' => 'wallet',
            'reference' => 'LIC-' . uniqid(), 'status' => 'completed',
        ]);

        $revenue = app(RevenueService::class);
        // wallet: 700 + 500 - 700 = 500; licence once: 200000
        $this->assertSame(500.0, $revenue->walletRevenue());
        $this->assertSame(200000.0, $revenue->licenceRevenue());
        $this->assertSame(200500.0, $revenue->total());
        // Breakdown agrees with the same definition.
        $summary = app(RevenueBreakdownService::class)->summary();
        $this->assertSame(200500.0, $summary['totals']['total']);
    }

    public function test_stranger_nin_does_not_raise_tier(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]); $user->forceFill(['kyc_tier' => 1])->save();
        VerificationResult::create([
            'user_id' => $user->id, 'service_type' => 'nin_verification',
            'identifier' => '12345678901', 'status' => 'success',
            'reference_id' => 'VR-' . uniqid(), 'response_data' => [],
        ]);
        $this->assertSame(1, app(KycService::class)->refreshUserTier($user->fresh()));

        VerificationResult::create([
            'user_id' => $user->id, 'service_type' => 'kyc_tier_nin',
            'identifier' => '12345678901', 'status' => 'success',
            'reference_id' => 'VR-' . uniqid(), 'response_data' => [],
        ]);
        $this->assertSame(2, app(KycService::class)->refreshUserTier($user->fresh()));
    }

    public function test_generic_provider_route_refused_plainly(): void
    {
        $provider = CustomApi::create([
            'name' => 'Generic', 'provider_identifier' => 'prembly',
            'service_type' => 'nin', 'endpoint' => 'https://example.invalid/verify',
            'status' => true,
        ]);
        $result = app(SmartSwitcherService::class)->callProvider(
            $provider, Request::create('/', 'POST', ['number' => '12345678901']), 'nin'
        );
        $this->assertFalse($result['status']);
        $this->assertStringNotContainsStringIgnoringCase('prembly', $result['message']);
    }

    public function test_lagos_day_boundary(): void
    {
        // 00:30 Lagos on 11 Dec = 23:30 UTC on 10 Dec; Lagos day start
        // in UTC is 23:00 UTC on 10 Dec.
        $now = \Carbon\Carbon::parse('2026-12-10 23:30:00', 'UTC');
        $this->assertSame('2026-12-10 23:00:00', RevenueService::lagosDayStartUtc($now)->format('Y-m-d H:i:s'));
    }
}

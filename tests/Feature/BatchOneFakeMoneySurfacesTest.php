<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\EnrollmentAgent;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BatchOneFakeMoneySurfacesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAgentDocuments();
        Cache::flush();
        SystemSetting::clearLocalCache();

        $this->user = User::factory()->create(['kyc_tier' => 2]);
        AccountBalance::create([
            'user_id' => $this->user->id,
            'email' => $this->user->email,
            'user_balance' => 10000,
        ]);
    }

    private function createAgent(): EnrollmentAgent
    {
        return EnrollmentAgent::create([
            'user_id' => $this->user->id,
            'full_name' => 'Batch One Agent',
            'utility_bill_path' => 'agent_kyc/test-utility-bill.pdf',
            'picture_path' => 'agent_kyc/test-passport.jpg',
            'shop_picture_paths' => ['agent_kyc/test-shop.jpg'],
            'bank_name' => 'Wema Bank',
            'bank_account_number' => '0122845844',
            'bank_account_name' => 'Batch One Agent',
            'phone_number' => '08099887766',
            'residential_address' => 'Sample Residential 1',
            'office_address' => 'Sample Office 1',
            'bvn' => '12345678901',
            'nin' => '12345678901',
            'state' => 'Lagos',
            'status' => 'approved',
            'license_status' => 'unpaid',
        ]);
    }

    #[Test]
    public function every_mock_agency_service_is_refused_without_a_debit(): void
    {
        foreach (['transfer', 'cash_in', 'cash_out', 'account_opening'] as $serviceType) {
            $this->actingAs($this->user)
                ->postJson(route('services.agency.request'), [
                    'service_type' => $serviceType,
                    'customer_name' => 'Test Customer',
                    'customer_phone' => '08012345678',
                    'amount' => 5000,
                ])
                ->assertStatus(503)
                ->assertJson([
                    'status' => false,
                    'message' => 'Agency banking is not available yet. No charge was made.',
                ]);
        }

        $this->assertSame(10000.0, (float) $this->user->fresh()->balance->user_balance);
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function agency_page_shows_unavailable_state_instead_of_mock_transfer(): void
    {
        $this->actingAs($this->user)
            ->get(route('services.agency'))
            ->assertOk()
            ->assertSee('Agency banking services are not available yet.')
            ->assertSee('No charge will be made for these services.')
            ->assertDontSee('ADENIYI OLUWAFEMI JAMES')
            ->assertDontSee('Authorize Transfer')
            ->assertDontSee('id="transferForm"', false);
    }

    #[Test]
    public function unresolved_licence_fee_is_null_and_never_quoted_as_100000(): void
    {
        $this->createAgent();

        $this->assertNull(EnrollmentAgent::getEffectiveLicenseFee());

        $this->actingAs($this->user)
            ->getJson(route('agent.license.info'))
            ->assertOk()
            ->assertJsonPath('pricing.effective_fee', null)
            ->assertJsonPath('pricing.promo_price', null)
            ->assertJsonPath('pricing.regular_price', null);

        $this->actingAs($this->user)
            ->get(route('agent.dashboard'))
            ->assertOk()
            ->assertSee('LICENCE FEE NOT SET')
            ->assertSee('Licence payment is not available right now because the licence fee has not been set.')
            ->assertDontSee('₦100,000')
            ->assertDontSee('Pay for License Now')
            ->assertDontSee('id="accreditLicenseModal"', false);
    }

    #[Test]
    public function wallet_licence_payment_refuses_without_debit_when_fee_is_unresolved(): void
    {
        $this->createAgent();

        $this->actingAs($this->user)
            ->postJson(route('agent.license.pay_wallet'))
            ->assertStatus(503)
            ->assertJson([
                'status' => false,
                'message' => 'Licence payment is not available right now because the licence fee has not been set. Please try again later.',
            ]);

        $this->assertSame(10000.0, (float) $this->user->fresh()->balance->user_balance);
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function configured_regular_licence_fee_is_the_single_source(): void
    {
        $this->createAgent();
        SystemSetting::set('agent_license_regular_price', 200000);
        SystemSetting::set('agent_license_promo_price', 100000);
        SystemSetting::set('agent_license_promo_ends_at', '2026-01-01 00:00:00');
        Cache::flush();
        SystemSetting::clearLocalCache();

        $this->assertSame(200000.0, EnrollmentAgent::getEffectiveLicenseFee());

        $this->actingAs($this->user)
            ->get(route('agent.dashboard'))
            ->assertOk()
            ->assertSee('LICENSE FEE: ₦200,000.00')
            ->assertDontSee('₦100,000');
    }
}

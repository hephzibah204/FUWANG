<?php

namespace Tests\Feature;

use App\Models\EnrollmentAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Owner ruling 2026-12-08: enrollment agents must henceforth provide
 * pictures of their shop or office and bank account details for
 * commission payments, alongside the Utility Bill, Passport Picture
 * and BVN number. The CAC certificate is optional, and no BVN licence
 * is required to start working.
 */
class AgentRequiredDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private EnrollmentAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        if (class_exists(\Laravel\Telescope\Telescope::class)) {
            \Laravel\Telescope\Telescope::stopRecording();
        }

        $this->user = User::factory()->create(['kyc_tier' => 3]);
        $this->agent = EnrollmentAgent::create([
            'user_id' => $this->user->id,
            'full_name' => 'New Requirement Agent',
            'phone_number' => '08099887766',
            'residential_address' => 'Sample Residential 1',
            'office_address' => 'Sample Office 1',
            'nin' => '12345678901',
            'bvn' => '',
            'state' => 'Lagos',
            'status' => 'approved',
        ]);
    }

    public function test_missing_documents_list_names_every_new_requirement_but_never_cac(): void
    {
        $missing = $this->agent->missingRequiredDocuments();

        $this->assertContains('Utility Bill', $missing);
        $this->assertContains('Passport Picture', $missing);
        $this->assertContains('BVN', $missing);
        $this->assertContains('Shop or Office Picture', $missing);
        $this->assertContains('Bank Account Details', $missing);
        $this->assertNotContains('CAC Certificate', $missing);
        $this->assertNotContains('Business Registration', $missing);
    }

    public function test_complete_agent_without_cac_has_nothing_missing(): void
    {
        $this->fakeAgentDocuments();
        $this->agent->update([
            'utility_bill_path' => 'agent_kyc/bill.pdf',
            'picture_path' => 'agent_kyc/passport.jpg',
            'bvn' => '12345678901',
            'shop_picture_paths' => ['agent_kyc/shop.jpg'],
            'bank_name' => 'GTBank',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'New Requirement Agent',
            // business_registration_doc_path deliberately left empty.
        ]);

        $this->assertSame([], $this->agent->fresh()->missingRequiredDocuments());
    }

    private function fakeBankApi(): void
    {
        config(['services.paystack.secret' => 'sk_test_bank']);
        Http::fake([
            'api.paystack.co/bank/resolve*' => Http::response([
                'status' => true,
                'data' => ['account_name' => 'RESOLVED ACCOUNT NAME', 'account_number' => '0987654321'],
            ]),
            'api.paystack.co/bank*' => Http::response([
                'status' => true,
                'data' => [['name' => 'Access Bank', 'code' => '044']],
            ]),
        ]);
    }

    public function test_upload_docs_stores_shop_pictures_bank_details_and_bvn(): void
    {
        $this->agent->update(['status' => 'pending']);
        Storage::fake('public');
        $this->fakeBankApi();

        $response = $this->actingAs($this->user)->post(route('agent.onboarding.upload_docs'), [
            'shop_pictures' => [
                UploadedFile::fake()->image('shop-front.jpg'),
                UploadedFile::fake()->image('shop-inside.jpg'),
            ],
            'bank_code' => '044',
            'bank_account_number' => '0987654321',
            'bvn' => '22345678901',
        ]);

        $response->assertSessionHas('success');

        $agent = $this->agent->fresh();
        $this->assertCount(2, $agent->shop_picture_paths);
        foreach ($agent->shop_picture_paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        // The stored account name is the bank's resolved name, and the
        // bank name comes from the bank list, not from typed input.
        $this->assertSame('Access Bank', $agent->bank_name);
        $this->assertSame('044', $agent->bank_code);
        $this->assertSame('0987654321', $agent->bank_account_number);
        $this->assertSame('RESOLVED ACCOUNT NAME', $agent->bank_account_name);
        $this->assertSame('22345678901', $agent->bvn);
        $this->assertContains('Shop or Office Picture', $this->agent->missingRequiredDocuments());
        $this->assertNotContains('Shop or Office Picture', $agent->missingRequiredDocuments());
        $this->assertNotContains('Bank Account Details', $agent->missingRequiredDocuments());
        $this->assertNotContains('BVN', $agent->missingRequiredDocuments());
    }

    public function test_bvn_cannot_be_changed_once_set(): void
    {
        Storage::fake('public');
        $this->agent->update(['bvn' => '12345678901']);

        $this->actingAs($this->user)->post(route('agent.onboarding.upload_docs'), [
            'bvn' => '99999999999',
        ]);

        $this->assertSame('12345678901', $this->agent->fresh()->bvn);
    }

    public function test_unresolvable_bank_account_is_not_saved(): void
    {
        $this->agent->update(['status' => 'pending']);
        config(['services.paystack.secret' => 'sk_test_bank']);
        Http::fake([
            'api.paystack.co/bank/resolve*' => Http::response([
                'status' => false,
                'message' => 'Account number not found',
            ], 404),
            'api.paystack.co/bank*' => Http::response([
                'status' => true,
                'data' => [['name' => 'Access Bank', 'code' => '044']],
            ]),
        ]);

        $response = $this->actingAs($this->user)->post(route('agent.onboarding.upload_docs'), [
            'bank_code' => '044',
            'bank_account_number' => '0987654321',
        ]);

        $response->assertSessionHasErrors('bank_account_number');
        $agent = $this->agent->fresh();
        $this->assertNull($agent->bank_account_number);
        $this->assertNull($agent->bank_account_name);
    }

    public function test_invalid_bank_account_number_is_rejected(): void
    {
        $this->agent->update(['status' => 'pending']);
        $response = $this->actingAs($this->user)->post(route('agent.onboarding.upload_docs'), [
            'bank_code' => '044',
            'bank_account_number' => '12345',
        ]);

        $response->assertSessionHasErrors('bank_account_number');
        $this->assertNull($this->agent->fresh()->bank_account_number);
    }
}

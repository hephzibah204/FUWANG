<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AgentLicenseTransaction;
use App\Models\ApiToken;
use App\Models\EnrollmentAgent;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Batch17AgentWorkflowGuardsTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        foreach (['agent_kyc/bill.pdf', 'agent_kyc/passport.jpg', 'agent_kyc/shop.jpg'] as $path) {
            Storage::disk('public')->put($path, 'x');
        }
        SystemSetting::set('agent_license_regular_price', 200000);
        $this->admin = Admin::factory()->create(['is_super_admin' => true]);
    }

    private function agent(array $overrides = []): EnrollmentAgent
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        return EnrollmentAgent::create(array_merge([
            'user_id' => $user->id, 'full_name' => 'Guard Agent ' . uniqid(),
            'phone_number' => '08012345678', 'residential_address' => 'x', 'office_address' => 'y',
            'bvn' => (string) random_int(10000000000, 99999999999),
            'nin' => (string) random_int(10000000000, 99999999999),
            'state' => 'Lagos', 'status' => 'pending', 'accepted_terms' => true,
            'utility_bill_path' => 'agent_kyc/bill.pdf', 'picture_path' => 'agent_kyc/passport.jpg',
            'shop_picture_paths' => ['agent_kyc/shop.jpg'],
            'bank_name' => 'GTBank', 'bank_account_number' => '0123456789', 'bank_account_name' => 'Guard Agent',
            'license_status' => 'unpaid',
        ], $overrides));
    }

    public function test_suspension_revokes_tokens_sessions_and_api_access(): void
    {
        $agent = $this->agent(['status' => 'approved']);
        $token = ApiToken::create(['user_id' => $agent->user_id, 'name' => 't', 'token_hash' => hash('sha256', 'x'), 'last_four' => 'xxxx', 'abilities' => ['*']]);
        DB::table('sessions')->insert(['id' => 'sess1', 'user_id' => $agent->user_id, 'ip_address' => '127.0.0.1', 'user_agent' => 't', 'payload' => 'x', 'last_activity' => time()]);

        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.suspend', $agent->id))->assertSessionHas('success');

        $this->assertSame('suspended', $agent->fresh()->status);
        $this->assertNotNull($token->fresh()->revoked_at);
        $this->assertSame(0, DB::table('sessions')->where('id', 'sess1')->count());
        $this->assertSame('suspended', $agent->user->fresh()->api_access_status);
    }

    public function test_unapproved_and_incomplete_agents_cannot_be_approved_or_pay(): void
    {
        $incomplete = $this->agent(['utility_bill_path' => null, 'accepted_terms' => false]);
        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.approve', $incomplete->id))->assertSessionHas('error');
        $this->assertSame('pending', $incomplete->fresh()->status);

        $suspended = $this->agent(['status' => 'suspended']);
        $this->actingAs($suspended->user)->postJson(route('agent.license.pay_wallet'))
            ->assertStatus(422)->assertJsonFragment(['status' => false]);
        $this->assertSame('unpaid', $suspended->fresh()->license_status);

        // Compliance re-post cannot free a suspended agent.
        $this->actingAs($suspended->user)->post(route('agent.onboarding.accept_compliance'), [
            'agree_no_non_appearance' => 1, 'agree_no_illegal_enrollment' => 1, 'agree_data_privacy' => 1,
            'agree_no_terminal_tampering' => 1, 'agree_legal_liability' => 1,
        ])->assertSessionHas('error');
        $this->assertSame('suspended', $suspended->fresh()->status);
    }

    public function test_admin_licence_methods_amount_reference_and_revoke_guards(): void
    {
        $agent = $this->agent();
        // Wallet/paystack mark-paid removed; below-fee refused.
        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.licenses.mark_paid', $agent->id), [
            'payment_method' => 'wallet', 'amount' => 200000,
        ])->assertSessionHasErrors('payment_method');
        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.licenses.mark_paid', $agent->id), [
            'payment_method' => 'admin_manual', 'amount' => 100, 'payment_reference' => 'REF-1',
        ])->assertSessionHas('error');
        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.licenses.mark_paid', $agent->id), [
            'payment_method' => 'admin_manual', 'amount' => 200000, 'payment_reference' => 'REF-1',
        ])->assertSessionHas('success');
        $this->assertSame(1, $agent->fresh()->licensesOwned());

        $other = $this->agent();
        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.licenses.mark_paid', $other->id), [
            'payment_method' => 'admin_manual', 'amount' => 200000, 'payment_reference' => 'REF-1',
        ])->assertSessionHas('error');
        $this->assertSame('unpaid', $other->fresh()->license_status);

        // Correction edits in place, no second licence minted.
        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.licenses.update', $agent->id), [
            'license_status' => 'paid', 'amount' => 200000, 'payment_method' => 'admin_manual', 'payment_reference' => 'REF-1B',
        ])->assertSessionHas('success');
        $this->assertSame(1, AgentLicenseTransaction::where('agent_id', $agent->id)->where('status', 'completed')->count());

        $this->actingAs($this->admin, 'admin')->post(route('admin.agents.licenses.revoke', $agent->id), ['reason' => 'test'])
            ->assertSessionHas('success');
        $this->assertSame(0, $agent->fresh()->licensesOwned());
    }

    public function test_paid_agent_proof_upload_keeps_paid_and_enrollment_docs_enforced(): void
    {
        $agent = $this->agent(['status' => 'approved', 'license_status' => 'paid', 'license_fee_paid' => 200000, 'license_payment_reference' => 'ORIGINAL']);
        $this->actingAs($agent->user)->post(route('agent.license.upload_proof'), [
            'payment_proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
            'amount_paid' => 200000, 'bank_name' => 'GTBank', 'payment_date' => '2026-12-01',
            'transaction_reference' => 'ADDITIONAL-1',
        ])->assertSessionHas('success');
        $fresh = $agent->fresh();
        $this->assertSame('paid', $fresh->license_status);
        $this->assertSame('ORIGINAL', $fresh->license_payment_reference);

        // Missing shop picture file (path only) counts as missing.
        $agent->update(['shop_picture_paths' => ['agent_kyc/gone.jpg']]);
        $this->assertContains('Shop or Office Picture', $agent->fresh()->missingRequiredDocuments());

        // Legacy claim requires proof and documents.
        $unpaid = $this->agent(['status' => 'approved']);
        $this->actingAs($unpaid->user)->post(route('agent.license.claim_legacy'), [
            'legacy_notes' => 'paid before',
        ])->assertSessionHasErrors(['legacy_reference', 'legacy_proof_file']);
    }

    public function test_no_payout_or_bonus_promises_on_agent_surfaces(): void
    {
        foreach (glob(resource_path('views/agent/*.blade.php')) as $file) {
            $html = file_get_contents($file);
            $this->assertStringNotContainsString('Commission Bonus', $html, $file);
            $this->assertStringNotContainsString('commission payments', $html, $file);
            $this->assertStringNotContainsString('Active Perk', $html, $file);
            $this->assertStringNotContainsString('Top Agents Leaderboard', $html, $file);
        }
        $this->assertStringNotContainsString('Bonus', $this->agent()->getCurrentTier()['bonus'] === 'No bonus scheme is active' ? '' : 'Bonus');
    }

    public function test_id_verify_requires_unguessable_token(): void
    {
        $agent = $this->agent(['status' => 'approved', 'license_status' => 'paid', 'company_agent_code' => 'LAG-123']);
        $this->get(route('agent.id_card.verify', ['code' => 'LAG-123']))->assertOk()->assertDontSee('VERIFIED ACTIVE AGENT');
        $this->get(route('agent.id_card.verify', ['code' => (string) $agent->id]))->assertOk()->assertDontSee('VERIFIED ACTIVE AGENT');
        $this->get(route('agent.id_card.verify', ['code' => $agent->ensureIdVerifyToken()]))
            ->assertOk()->assertSee('VERIFIED ACTIVE AGENT');
    }
}

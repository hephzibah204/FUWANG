<?php

namespace Tests\Feature;

use App\Models\EnrollmentAgent;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch9CertificateTruthTest extends TestCase
{
    use RefreshDatabase;

    private function record(User $user, array $attrs = []): VerificationResult
    {
        return VerificationResult::create(array_merge([
            'user_id' => $user->id,
            'service_type' => 'nin_verification',
            'identifier' => '12345678901',
            'provider_name' => 'Band 1',
            'reference_id' => 'TST-' . uniqid(),
            'status' => 'pending',
            'response_data' => ['firstname' => 'Ada', 'wallet_transaction_id' => 'SECRET-INTERNAL'],
        ], $attrs));
    }

    #[Test]
    public function pending_certificate_shows_in_progress_not_verified(): void
    {
        $user = User::factory()->create();
        $r = $this->record($user);
        $res = $this->actingAs($user)->get(route('services.identity.report', $r->id));
        $res->assertOk()->assertSee('IN PROGRESS')->assertDontSee('VERIFIED')
            ->assertDontSee('SECRET-INTERNAL')->assertDontSee('Official Verification Certificate');
    }

    #[Test]
    public function failed_certificate_shows_failed_and_success_shows_verified(): void
    {
        $user = User::factory()->create();
        $failed = $this->record($user, ['status' => 'failed']);
        $this->actingAs($user)->get(route('services.identity.report', $failed->id))
            ->assertOk()->assertSee('FAILED')->assertDontSee('VERIFIED');

        $ok = $this->record($user, ['status' => 'successful', 'response_data' => ['firstname' => 'Ada', 'nin' => '12345678901']]);
        $this->actingAs($user)->get(route('services.identity.report', $ok->id))
            ->assertOk()->assertSee('VERIFIED');
    }

    #[Test]
    public function slip_refused_for_failed_bvn_and_no_nin_records(): void
    {
        $user = User::factory()->create();
        $failed = $this->record($user, ['status' => 'failed', 'response_data' => ['nin' => '12345678901']]);
        $this->actingAs($user)->get(route('services.nin.slip', [$failed->id, 'premium_slip']))->assertForbidden();

        $bvn = $this->record($user, ['service_type' => 'bvn_verification', 'status' => 'successful', 'response_data' => ['nin' => '12345678901']]);
        $this->actingAs($user)->get(route('services.nin.slip', [$bvn->id, 'premium_slip']))->assertForbidden();

        $noNin = $this->record($user, ['status' => 'successful', 'response_data' => ['firstname' => 'Ada']]);
        $this->actingAs($user)->get(route('services.nin.slip', [$noNin->id, 'standard_slip']))->assertForbidden();
    }

    #[Test]
    public function unpaid_approved_agent_card_does_not_claim_accredited(): void
    {
        $user = User::factory()->create();
        EnrollmentAgent::create([
            'user_id' => $user->id, 'full_name' => 'Agent Test', 'phone_number' => '08012345678',
            'state' => 'Lagos', 'company_agent_code' => 'LAG-900', 'status' => 'approved',
            'license_status' => 'unpaid', 'residential_address' => 'x', 'office_address' => 'y',
            'bvn' => '22334455667', 'nin' => '11223344556',
        ]);
        $this->actingAs($user)->get(route('agent.id_card'))
            ->assertOk()->assertSee('LICENCE NOT PAID')
            ->assertDontSee('VERIFIED AGENT')->assertDontSee('ASSIGNED')->assertDontSee('0800-FUWA-AGENT');
        $this->get(route('agent.id_card.verify', ['code' => 'LAG-900']))
            ->assertOk()->assertDontSee('VERIFIED ACTIVE AGENT');
    }

    #[Test]
    public function ipe_csv_ready_without_new_tracking_id_is_rejected(): void
    {
        $admin = \App\Models\Admin::create([
            'name' => 'Admin', 'username' => 'admin9', 'email' => 'admin@test.local',
            'password' => bcrypt('secret123'), 'is_super_admin' => true,
        ]);
        $user = User::factory()->create();
        $r = $this->record($user, [
            'service_type' => 'ipe_clearance', 'identifier' => 'OLDTID123456789',
            'status' => 'waiting_for_review', 'reference_id' => 'CLR-TEST01',
        ]);
        $csv = "Reference ID,Status,New Tracking ID\nCLR-TEST01,ready,\n";
        $file = UploadedFile::fake()->createWithContent('import.csv', $csv);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.verifications.ipe_clearance.import'), ['file' => $file])
            ->assertRedirect();
        $this->assertSame('waiting_for_review', $r->fresh()->status);

        $csv2 = "Reference ID,Status,New Tracking ID\nCLR-TEST01,ready,NEWTID987654321\n";
        $file2 = UploadedFile::fake()->createWithContent('import.csv', $csv2);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.verifications.ipe_clearance.import'), ['file' => $file2]);
        $this->assertSame('successful', $r->fresh()->status);
        $this->assertSame('NEWTID987654321', $r->fresh()->response_data['new_tracking_id']);
    }
}

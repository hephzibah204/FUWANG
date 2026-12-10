<?php
namespace Tests\Feature;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class ClearanceReportWaitingReviewTest extends TestCase
{
    use RefreshDatabase;
    private function rec(User $user, array $data): VerificationResult
    {
        return VerificationResult::create([
            'user_id' => $user->id, 'service_type' => 'ipe_clearance',
            'identifier' => '0TGVNYESQK2ANBF', 'provider_name' => 'dataverify',
            'reference_id' => 'CLR-0FA45A74', 'status' => 'waiting_for_review',
            'admin_note' => 'Provider still processing.', 'response_data' => $data,
        ]);
    }
    #[Test] public function waiting_report_renders(): void
    {
        $user = User::factory()->create();
        $r = $this->rec($user, ['status' => true, 'request_status' => 'pending',
            'category' => 'Improcessing Error', 'user_name' => 'Udeme Essien Bassey',
            'tracking_id' => '0TGVNYESQK2ANBF', 'amount_paid' => 680]);
        $this->actingAs($user)->get(route('services.clearance.report.alias', $r->id))
            ->assertOk()->assertSee('Clearance In Progress')
            ->assertDontSee('Clearance Completed Successfully');
    }
    #[Test] public function nested_array_fields_do_not_crash(): void
    {
        $user = User::factory()->create();
        $r = $this->rec($user, ['status' => true, 'request_status' => 'pending',
            'category' => ['name' => 'Improcessing Error'],
            'user_name' => ['firstname' => 'Udeme', 'lastname' => 'Bassey'],
            'tracking_id' => '0TGVNYESQK2ANBF',
            'message' => ['detail' => 'Request received'],
            'data' => ['request_status' => 'pending']]);
        $this->actingAs($user)->get(route('services.clearance.report.alias', $r->id))
            ->assertOk()->assertSee('Clearance In Progress');
    }
}

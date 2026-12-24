<?php
namespace Tests\Feature;
use App\Mail\DeveloperApplicationDecisionMail;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
class DeveloperDecisionEmailTest extends TestCase {
    use RefreshDatabase;
    public function test_approval_and_rejection_queue_branded_email_once_per_transition(): void {
        Mail::fake();
        $admin = Admin::factory()->create(['is_super_admin' => true]);
        $dev = User::factory()->create(['api_access_status' => 'pending']);
        $this->actingAs($admin, 'admin')->post(route('admin.api_applications.update_status', $dev->id), ['status' => 'approved'])->assertRedirect();
        Mail::assertQueued(DeveloperApplicationDecisionMail::class, fn ($m) => $m->decision === 'approved' && $m->hasTo($dev->email) && $m->queue === 'emails');
        // repeat same status: no second email
        $this->actingAs($admin, 'admin')->post(route('admin.api_applications.update_status', $dev->id), ['status' => 'approved']);
        Mail::assertQueuedCount(1);
        $this->actingAs($admin, 'admin')->post(route('admin.api_applications.update_status', $dev->id), ['status' => 'rejected', 'reason' => 'Incomplete business details']);
        Mail::assertQueued(DeveloperApplicationDecisionMail::class, fn ($m) => $m->decision === 'rejected' && $m->reason === 'Incomplete business details');
        $html = (new DeveloperApplicationDecisionMail($dev, 'approved'))->render();
        $this->assertStringContainsString('#0D1B34', $html);
        $this->assertStringContainsString('https://fuwa.ng/api/v1', $html);
        $this->assertStringNotContainsString('Speedmap', $html);
    }
}

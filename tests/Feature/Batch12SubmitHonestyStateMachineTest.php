<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch12SubmitHonestyStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private function record(string $status, string $ref): VerificationResult
    {
        $user = User::factory()->create();
        $id = DB::table('verification_results')->insertGetId([
            'user_id' => $user->id, 'service_type' => 'validation',
            'identifier' => '12345678901', 'provider_name' => 'DataVerify',
            'status' => $status, 'reference_id' => $ref,
            'response_data' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return VerificationResult::findOrFail($id);
    }

    #[Test]
    public function legacy_statuses_read_as_canonical(): void
    {
        $this->record('success', 'VAL-LEGACY1');
        $this->record('completed', 'VAL-LEGACY2');
        $this->record('processing', 'VAL-LEGACY3');
        $this->assertSame(2, VerificationResult::successful()->count());
        $this->assertSame(1, VerificationResult::pendingLike()->count());
        $this->assertTrue(VerificationResult::where('reference_id', 'VAL-LEGACY1')->first()->isSuccessful());
    }

    #[Test]
    public function writers_emit_canonical_status_only(): void
    {
        $r = VerificationResult::create([
            'user_id' => User::factory()->create()->id, 'service_type' => 'validation',
            'identifier' => '12345678901', 'provider_name' => 'X',
            'status' => 'success', 'reference_id' => 'VAL-CANON1', 'response_data' => [],
        ]);
        $this->assertSame('successful', $r->fresh()->status);
        $r->update(['status' => 'completed']);
        $this->assertSame('successful', $r->fresh()->status);
    }

    #[Test]
    public function terminal_record_is_not_flipped_by_late_poll(): void
    {
        $r = $this->record('successful', 'VAL-TERM1');
        $this->assertFalse($r->transitionTo('failed'));
        $this->assertSame('successful', $r->fresh()->status);
        $f = $this->record('failed', 'VAL-TERM2');
        $this->assertFalse($f->transitionTo('successful'));
        $this->assertSame('failed', $f->fresh()->status);
    }

    #[Test]
    public function pending_record_transitions_once(): void
    {
        $r = $this->record('pending', 'VAL-PEND1');
        $this->assertTrue($r->transitionTo('waiting_for_review'));
        $this->assertTrue($r->transitionTo('successful'));
        $this->assertFalse($r->transitionTo('failed'));
    }

    #[Test]
    public function nested_provider_message_extracts_plain_text(): void
    {
        $this->assertSame('Balance too low', VerificationResult::extractMessage(['balance' => 'Balance too low']));
        $this->assertSame('Nope', VerificationResult::extractMessage(['message' => ['detail' => 'Nope']]));
    }
}

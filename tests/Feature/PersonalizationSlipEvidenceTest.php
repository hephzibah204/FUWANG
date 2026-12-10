<?php

namespace Tests\Feature;

use App\Services\Verification\EvidenceGate;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Owner ruling 2026-12-10: personalisation does not change the
 * tracking ID; it returns a printable NIN slip. The
 * new-tracking-ID rule applies to IPE clearance only.
 */
class PersonalizationSlipEvidenceTest extends TestCase
{
    #[Test]
    public function same_tracking_id_with_slip_evidence_succeeds(): void
    {
        $this->assertSame('successful', EvidenceGate::classifyPersonalization([
            'status' => true,
            'request_status' => 'completed',
            'tracking_id' => '0TGVNYESQK2ANBF',
            'nin' => '12345678901',
            'user_data' => ['firstname' => 'Ada', 'lastname' => 'Bello', 'nin' => '12345678901'],
            'pdf_base64' => base64_encode('%PDF-1.4 slip'),
        ]));

        // NIN plus slip identity fields, no PDF, also completes.
        $this->assertSame('successful', EvidenceGate::classifyPersonalization([
            'request_status' => 'completed',
            'tracking_id' => '0TGVNYESQK2ANBF',
            'nin' => '12345678901',
            'user_data' => [
                'firstname' => 'Ada', 'lastname' => 'Bello',
                'birthdate' => '1992-05-14', 'gender' => 'Female',
                'nin' => '12345678901',
            ],
        ]));
    }

    #[Test]
    public function echo_without_slip_or_terminal_success_stays_pending(): void
    {
        // Echoed name/NIN, no terminal success, no slip.
        $this->assertSame('pending', EvidenceGate::classifyPersonalization([
            'status' => true,
            'tracking_id' => '0TGVNYESQK2ANBF',
            'nin' => '12345678901',
            'user_data' => ['firstname' => 'Ada', 'nin' => '12345678901'],
        ]));

        // Terminal word but no slip evidence at all.
        $this->assertSame('pending', EvidenceGate::classifyPersonalization([
            'request_status' => 'completed',
            'tracking_id' => '0TGVNYESQK2ANBF',
            'new_tracking_id' => '9XYZNEWTRACKING123',
        ]));

        // Slip present but job still pending: pending vetoes.
        $this->assertSame('pending', EvidenceGate::classifyPersonalization([
            'request_status' => 'pending',
            'tracking_id' => '0TGVNYESQK2ANBF',
            'pdf_base64' => base64_encode('%PDF-1.4 slip'),
        ]));
    }

    #[Test]
    public function explicit_failure_fails(): void
    {
        $this->assertSame('failed', EvidenceGate::classifyPersonalization([
            'request_status' => 'failed',
            'tracking_id' => '0TGVNYESQK2ANBF',
        ]));
    }

    #[Test]
    public function clearance_same_tracking_id_is_still_not_success(): void
    {
        // Clearance gate unchanged: classifyJob alone never proves
        // clearance; the client additionally requires a new
        // tracking ID or new NIN (see DataVerifyClient and
        // IpeClearanceStatusMappingTest).
        $payload = [
            'status' => true,
            'request_status' => 'pending',
            'tracking_id' => '0TGVNYESQK2ANBF',
        ];
        $this->assertSame('pending', EvidenceGate::classifyJob($payload));
        $this->assertNull(\App\Models\VerificationResult::extractNewTrackingId($payload, '0TGVNYESQK2ANBF'));
    }
}

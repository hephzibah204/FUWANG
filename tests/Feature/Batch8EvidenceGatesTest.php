<?php

namespace Tests\Feature;

use App\Models\CustomApi;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\Verification\EvidenceGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch8EvidenceGatesTest extends TestCase
{
    use RefreshDatabase;

    private function client(): DataVerifyClient
    {
        return new DataVerifyClient(new CustomApi([
            'name' => 'Test Provider',
            'provider_identifier' => 'dataverify',
            'api_key' => 'test-key',
            'endpoint' => 'https://dataverify.org/api/developers/ipe_status.php',
            'status' => true,
        ]));
    }

    #[Test]
    public function validation_pending_with_status_true_stays_pending(): void
    {
        Http::fake(['*' => Http::response([
            'status' => true,
            'request_status' => 'pending',
            'message' => 'Validation in progress.',
        ], 200)]);

        $res = $this->client()->checkNinValidationStatus('12345678901');

        $this->assertSame('waiting_for_review', $res['status']);
    }

    #[Test]
    public function validation_terminal_request_status_succeeds_and_failure_fails(): void
    {
        Http::fakeSequence()
            ->push(['status' => true, 'request_status' => 'validated'], 200)
            ->push(['status' => true, 'request_status' => 'rejected'], 200);
        $this->assertSame('successful', $this->client()->checkNinValidationStatus('12345678901')['status']);
        $this->assertSame('failed', $this->client()->checkNinValidationStatus('12345678901')['status']);
    }

    #[Test]
    public function validation_bare_true_or_one_is_not_terminal(): void
    {
        Http::fakeSequence()
            ->push(['status' => '1'], 200)
            ->push(['status' => 'true'], 200)
            ->push(['status' => true], 200);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('waiting_for_review', $this->client()->checkNinValidationStatus('12345678901')['status']);
        }
    }

    #[Test]
    public function personalization_same_tracking_id_with_slip_succeeds(): void
    {
        Http::fake(['*' => Http::response([
            'status' => true,
            'request_status' => 'completed',
            'tracking_id' => '0TGVNYESQK2ANBF',
            'nin' => '12345678901',
            'user_data' => ['firstname' => 'Ada', 'nin' => '12345678901'],
            'pdf_base64' => 'JVBERi0=',
        ], 200)]);

        $res = $this->client()->checkPersonalizationStatus('0TGVNYESQK2ANBF');

        // Owner ruling 2026-12-10: personalisation keeps the same
        // tracking ID and returns a printable NIN slip.
        $this->assertSame('successful', $res['status']);
        $this->assertNull($res['new_tracking_id']);
    }

    #[Test]
    public function personalization_new_tracking_id_without_slip_stays_pending(): void
    {
        Http::fake(['*' => Http::response([
            'status' => true,
            'request_status' => 'completed',
            'tracking_id' => '0TGVNYESQK2ANBF',
            'new_tracking_id' => '9XYZNEWTRACKING123',
        ], 200)]);

        $res = $this->client()->checkPersonalizationStatus('0TGVNYESQK2ANBF');

        $this->assertSame('pending', $res['status']);
        $this->assertSame('9XYZNEWTRACKING123', $res['new_tracking_id']);
    }

    #[Test]
    public function bvn_retrieval_success_word_without_bvn_stays_pending(): void
    {
        Http::fakeSequence()
            ->push(['status' => 'completed', 'message' => 'Done'], 200)
            ->push(['status' => 'completed', 'data' => ['bvn' => 'ABCDEFGHIJK']], 200)
            ->push(['status' => 'completed', 'data' => ['bvn' => '12345678901']], 200);
        $res = $this->client()->checkBvnRetrievalStatus('TX1');
        $this->assertSame('pending', $res['status']);
        $this->assertNull($res['bvn']);
        $this->assertSame('pending', $this->client()->checkBvnRetrievalStatus('TX1')['status']);
        $res = $this->client()->checkBvnRetrievalStatus('TX1');
        $this->assertSame('completed', $res['status']);
        $this->assertSame('12345678901', $res['bvn']);
    }

    #[Test]
    public function submit_rejected_with_transaction_id_is_not_accepted(): void
    {
        $this->assertFalse(EvidenceGate::submitAccepted([
            'status' => true, 'request_status' => 'rejected', 'transaction_id' => 'TX9',
        ]));
        $this->assertFalse(EvidenceGate::submitAccepted([
            'status' => 'success', 'message' => 'accepted',
        ]));
        $this->assertTrue(EvidenceGate::submitAccepted([
            'status' => true, 'request_status' => 'pending', 'transaction_id' => 'TX9',
        ]));
    }

    #[Test]
    public function identity_evidence_requires_matching_person(): void
    {
        $this->assertFalse(EvidenceGate::identityEvidence(['nin' => '12345678901'], '12345678901'));
        $this->assertFalse(EvidenceGate::identityEvidence(
            ['nin' => '99999999999', 'firstname' => 'Ada', 'surname' => 'Lovelace'],
            '12345678901'
        ));
        $this->assertTrue(EvidenceGate::identityEvidence(
            ['nin' => '12345678901', 'firstname' => 'Ada', 'surname' => 'Lovelace'],
            '12345678901'
        ));
    }

    #[Test]
    public function bvn_evidence_rejects_failed_empty_and_wrong_person(): void
    {
        $this->assertFalse(EvidenceGate::bvnEvidence(['status' => 'failed', 'data' => []], '12345678901'));
        $this->assertFalse(EvidenceGate::bvnEvidence(
            ['bvn' => '99999999999', 'firstname' => 'Ada', 'lastname' => 'Lovelace'],
            '12345678901'
        ));
        $this->assertFalse(EvidenceGate::bvnEvidence(
            ['bvn' => '12345678901', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'match' => false],
            '12345678901',
            true
        ));
        $this->assertTrue(EvidenceGate::bvnEvidence(
            ['bvn' => '12345678901', 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'match' => true],
            '12345678901',
            true
        ));
    }

    #[Test]
    public function lookup_evidence_rejects_found_false_and_low_match(): void
    {
        $this->assertFalse(EvidenceGate::lookupEvidence([
            'status' => true, 'data' => ['found' => false, 'firstname' => 'Ada'],
        ]));
        $this->assertFalse(EvidenceGate::lookupEvidence([
            'status' => 'success', 'data' => ['firstname' => 'Ada', 'match_score' => 12],
        ]));
        $this->assertFalse(EvidenceGate::lookupEvidence(['status' => true, 'data' => []]));
        $this->assertTrue(EvidenceGate::lookupEvidence([
            'status' => true, 'data' => ['firstname' => 'Ada', 'match_score' => 92],
        ]));
    }

    #[Test]
    public function classify_job_pending_vetoes_success_flags(): void
    {
        $this->assertSame('pending', EvidenceGate::classifyJob([
            'status' => true, 'success' => true, 'request_status' => 'pending',
        ]));
        $this->assertSame('pending', EvidenceGate::classifyJob([
            'success' => true, 'status' => 'completed', 'in-progress' => true,
        ]));
        $this->assertSame('successful', EvidenceGate::classifyJob([
            'success' => true, 'status' => 'completed',
        ]));
        $this->assertSame('failed', EvidenceGate::classifyJob([
            'status' => true, 'request_status' => 'failed',
        ]));
    }
}

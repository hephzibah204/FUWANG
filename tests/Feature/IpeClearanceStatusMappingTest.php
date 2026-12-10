<?php

namespace Tests\Feature;

use App\Models\CustomApi;
use App\Services\DataVerify\DataVerifyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IpeClearanceStatusMappingTest extends TestCase
{
    use RefreshDatabase;

    private function client(): DataVerifyClient
    {
        $provider = new CustomApi([
            'name' => 'Test Provider',
            'provider_identifier' => 'dataverify',
            'api_key' => 'test-key',
            'endpoint' => 'https://dataverify.org/api/developers/ipe_status.php',
            'status' => true,
        ]);

        return new DataVerifyClient($provider);
    }

    #[Test]
    public function pending_request_with_status_true_is_not_cleared(): void
    {
        // Production case 2026-12-10 (CLR-0FA45A74): provider said
        // status:true with request_status "pending" and echoed the
        // original tracking ID. The record was marked successful and
        // a certificate issued for a clearance that never happened.
        Http::fake(['*' => Http::response([
            'status' => true,
            'message' => 'Your IPE Clearance request is currently pending. Please check back later.',
            'request_status' => 'pending',
            'trackingID' => '0TGVNYESQK2ANBF',
        ], 200)]);

        $res = $this->client()->checkIpeClearanceStatus('0TGVNYESQK2ANBF');

        $this->assertSame('waiting_for_review', $res['status']);
        $this->assertNull($res['new_tracking_id']);
    }

    #[Test]
    public function completed_with_new_tracking_id_is_cleared(): void
    {
        Http::fake(['*' => Http::response([
            'status' => true,
            'message' => 'Clearance completed.',
            'request_status' => 'completed',
            'trackingID' => '0TGVNYESQK2ANBF',
            'new_tracking_id' => '9XYZNEWTRACKING123',
        ], 200)]);

        $res = $this->client()->checkIpeClearanceStatus('0TGVNYESQK2ANBF');

        $this->assertSame('successful', $res['status']);
        $this->assertSame('9XYZNEWTRACKING123', $res['new_tracking_id']);
    }

    #[Test]
    public function completed_claim_without_new_tracking_id_stays_under_review(): void
    {
        Http::fake(['*' => Http::response([
            'status' => true,
            'message' => 'Clearance completed.',
            'request_status' => 'completed',
            'trackingID' => '0TGVNYESQK2ANBF',
        ], 200)]);

        $res = $this->client()->checkIpeClearanceStatus('0TGVNYESQK2ANBF');

        $this->assertSame('waiting_for_review', $res['status']);
    }

    #[Test]
    public function rejected_request_is_failed(): void
    {
        Http::fake(['*' => Http::response([
            'status' => true,
            'message' => 'Request rejected.',
            'request_status' => 'rejected',
            'trackingID' => '0TGVNYESQK2ANBF',
        ], 200)]);

        $res = $this->client()->checkIpeClearanceStatus('0TGVNYESQK2ANBF');

        $this->assertSame('failed', $res['status']);
    }
}

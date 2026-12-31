<?php
namespace Tests\Feature;
use App\Models\SystemSetting;
use App\Services\Speedmap\SpeedmapClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class SpeedmapResponseParsingTest extends TestCase
{
    use RefreshDatabase;
    private function client(): SpeedmapClient
    { SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations'); return new SpeedmapClient(); }
    #[Test]
    public function nested_record_with_full_name_is_usable(): void
    {
        Http::fake(['api.speedmap.io/*' => Http::response(['status'=>'verified','reference_id'=>'spm_1',
            'data'=>['identity'=>['full_name'=>'Ada Chiamaka Bello','nin'=>'12345678901','dob'=>'1990-01-02','phone_number'=>'08030000000']]])]);
        $res = $this->client()->verifyNin('12345678901');
        $this->assertTrue($res['ok'], json_encode($res));
        $this->assertSame('Ada', $res['data']['firstname']);
        $this->assertSame('Bello', $res['data']['surname']);
        $this->assertSame('Chiamaka', $res['data']['middlename']);
    }
    #[Test]
    public function summary_full_record_and_status_alias_are_usable(): void
    {
        Http::fake(['api.speedmap.io/*' => Http::response(['status'=>'success','reference_id'=>'spm_2',
            'summary'=>['given_names'=>'Ada','surname'=>'Bello','nin'=>'12345678901']])]);
        $res = $this->client()->verifyNin('12345678901');
        $this->assertTrue($res['ok'], json_encode($res));
        $this->assertSame('Ada', $res['data']['firstname']);
    }
    #[Test]
    public function verified_advanced_record_without_nin_field_carries_verified_nin(): void
    {
        // Live Advanced shape: firstname/surname/middlename/birthdate/
        // gender/photo, no nin field. Retail evidence gates require
        // the NIN, so the verified identifier must be carried through.
        Http::fake(['api.speedmap.io/*' => Http::response(['status'=>'verified','reference_id'=>'spm_4',
            'data'=>['firstname'=>'Ada','surname'=>'Bello','middlename'=>'Chiamaka','birthdate'=>'1990-01-02','gender'=>'F','photo'=>'base64photo']])]);
        $res = $this->client()->verifyNin('12345678901');
        $this->assertTrue($res['ok'], json_encode($res));
        $this->assertSame('12345678901', $res['data']['nin']);
        $this->assertTrue(\App\Services\Verification\EvidenceGate::identityEvidence($res['data'], '12345678901'));
    }
    #[Test]
    public function masked_assertion_only_stays_rejected_with_raw_detail_preserved(): void
    {
        Http::fake(['api.speedmap.io/*' => Http::response(['status'=>'verified','reference_id'=>'spm_3',
            'summary'=>['first_name'=>'A*****'],'error'=>['code'=>'assertion_only','message'=>'Full record not entitled']])]);
        $res = $this->client()->verifyNin('12345678901');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('assertion_only: Full record not entitled', $res['raw_message']);
        $this->assertSame('spm_3', $res['reference_id']);
    }
    #[Test]
    public function string_error_is_preserved_not_crashing(): void
    {
        Http::fake(['api.speedmap.io/*' => Http::response(['status'=>'failed','error'=>'Provider exploded'], 503)]);
        $res = $this->client()->verifyNin('12345678901');
        $this->assertFalse($res['ok']);
        $this->assertSame('Provider exploded', $res['raw_message']);
        $this->assertFalse($res['terminal']);
    }
}

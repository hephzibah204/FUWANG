<?php
namespace Tests\Feature;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Services\Speedmap\SpeedmapClient;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class SpeedmapProviderTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); Cache::flush(); SystemSetting::clearLocalCache(); }
    private function provider(bool $status = true): CustomApi
    {
        return CustomApi::create(['name'=>'Speedmap','provider_identifier'=>'speedmap','service_type'=>'nin_verification',
            'supported_modes'=>['nin','phone','share_code','selfie','bvn'],'endpoint'=>'https://api.speedmap.io',
            'config'=>['base_url'=>'https://api.speedmap.io'],'status'=>$status,'priority'=>0,'timeout_seconds'=>10]);
    }
    private function verified(array $data = []): array
    {
        return ['reference_id'=>'spm_test','status'=>'verified','match'=>true,'mode'=>'sandbox',
            'data'=>array_merge(['first_name'=>'Ada','last_name'=>'Bello','nin'=>'12345678901','date_of_birth'=>'1990-01-02','gender'=>'female','phone'=>'08030000000'],$data)];
    }
    #[Test] public function unconfigured_is_never_candidate(): void
    {
        $p = $this->provider();
        $this->assertFalse(SpeedmapClient::isConfigured($p));
        $this->assertFalse(app(SmartSwitcherService::class)->getCandidateProviders('nin')->contains('id', $p->id));
    }
    #[Test] public function nin_maps_full_record_with_bearer_and_reason(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_test_x', 'integrations');
        Http::fake(['api.speedmap.io/v1/verify/nin/advanced' => Http::response($this->verified())]);
        $res = (new SpeedmapClient($this->provider()))->verifyNin('12345678901');
        $this->assertTrue($res['ok']);
        $this->assertSame('Ada', $res['data']['firstname']);
        $this->assertSame('spm_test', $res['data']['reference_id']);
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/v1/verify/nin/advanced') && $r->header('Authorization') === ['Bearer sk_test_x'] && $r['method'] === 'nin' && $r['reason'] === 'financialProducts');
    }
    #[Test] public function share_code_and_selfie_use_advanced_tier(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_test_x', 'integrations');
        Http::fake(['api.speedmap.io/v1/verify/nin/advanced' => Http::response($this->verified())]);
        $c = new SpeedmapClient($this->provider());
        $this->assertTrue($c->verifyShareCode('spm001')['ok']);
        $this->assertTrue($c->verifySelfie('12345678901', base64_encode('jpeg'))['ok']);
        Http::assertSentCount(2);
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/v1/verify/nin/advanced') && $r['method'] === 'share_code');
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/v1/verify/nin/advanced') && $r['method'] === 'in_person');
    }
    #[Test] public function assertion_only_verified_is_not_a_result(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_test_x', 'integrations');
        Http::fake(['*' => Http::response(['status'=>'verified','summary'=>['first_name'=>'A*****']])]);
        $res = (new SpeedmapClient($this->provider()))->verifyNin('12345678901');
        $this->assertFalse($res['ok']);
    }
    #[Test] public function configured_speedmap_is_first_candidate_and_bvn_works(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        $dv = CustomApi::create(['name'=>'DataVerify','provider_identifier'=>'dataverify','service_type'=>'nin_verification',
            'supported_modes'=>['nin'],'endpoint'=>'https://dataverify.org','config'=>[],'status'=>true,'priority'=>1]);
        $sp = $this->provider();
        $candidates = app(SmartSwitcherService::class)->getCandidateProviders('nin');
        $this->assertSame($sp->id, $candidates->first()->id);
        Http::fake(['api.speedmap.io/v1/verify/bvn' => Http::response($this->verified(['bvn'=>'22222222221','nin'=>null]))]);
        $res = app(SmartSwitcherService::class)->callProvider($sp, Request::create('/','POST',['number'=>'22222222221']), 'bvn');
        $this->assertTrue($res['status']);
    }
    #[Test] public function not_found_is_terminal(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_test_x', 'integrations');
        Http::fake(['*' => Http::response(['status'=>'not_found','error'=>['code'=>'NOT_FOUND','message'=>'No record found']], 404)]);
        $res = (new SpeedmapClient($this->provider()))->verifyPhone('08030000000');
        $this->assertFalse($res['ok']); $this->assertTrue($res['terminal']);
    }
}

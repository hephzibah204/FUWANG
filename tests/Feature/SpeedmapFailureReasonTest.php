<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\CustomApi;
use App\Models\FeatureToggle;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Speedmap\SpeedmapCatalog;
use App\Services\Speedmap\SpeedmapClient;
use App\Services\Speedmap\SpeedmapFailureReason;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SpeedmapFailureReasonTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); SystemSetting::clearLocalCache(); SystemSetting::set('speedmap_api_key','sk_live_x','integrations'); }

    #[Test] public function suspended_nin_gives_reason_and_nimc_route(): void
    {
        Http::fake(['*' => Http::response(['status'=>'not_found','error'=>['code'=>'nin_suspended',
            'message'=>'This NIN is suspended on the national identity record and cannot be verified.']], 200)]);
        $res = (new SpeedmapClient())->verifyNin('12345678901');
        $this->assertFalse($res['ok']);
        $this->assertTrue($res['terminal']);
        $this->assertSame('nin_suspended', $res['reason_code']);
        $this->assertStringContainsString('suspended', $res['message']);
        $this->assertStringContainsString('NIMC office', $res['message']);
        $this->assertStringNotContainsString('Speedmap', $res['message']);
    }

    #[Test] public function every_catalogue_service_not_found_is_specific(): void
    {
        foreach (array_keys(SpeedmapCatalog::all()) as $slug) {
            $r = SpeedmapFailureReason::map(['status'=>'not_found','message'=>'No record found'], 200, $slug);
            $this->assertTrue($r['terminal'], $slug);
            $this->assertStringNotContainsString('Speedmap', $r['message'], $slug);
            $this->assertStringNotContainsString('temporarily unavailable', $r['message'], $slug);
        }
        $this->assertStringContainsString('passport', SpeedmapFailureReason::map(['status'=>'not_found'],200,'passport')['message']);
        $this->assertStringContainsString('RC number', SpeedmapFailureReason::map(['status'=>'not_found'],200,'business')['message']);
    }

    #[Test] public function technical_codes_never_expose_internals(): void
    {
        foreach (['insufficient_balance','unauthorized','not_entitled','product_not_enabled','rate_limited','verification_unavailable','provider_unavailable','wallet_frozen'] as $code) {
            $r = SpeedmapFailureReason::map(['error'=>['code'=>$code,'message'=>'Speedmap wallet detail']], 503, 'nin');
            $this->assertTrue($r['technical'], $code);
            $this->assertFalse($r['terminal'], $code);
            $this->assertSame('Verification is temporarily unavailable. Please try again shortly.', $r['message'], $code);
        }
    }

    #[Test] public function input_reasons_are_actionable(): void
    {
        $cases = [
            [['error'=>['code'=>'invalid_otp','message'=>'bad']],'otp','incorrect or has expired'],
            [['message'=>'Share code expired'],'share-code','fresh share code'],
            [['message'=>'Face mismatch'],'face','does not match'],
            [['message'=>'Document unreadable'],'document','sharp'],
            [['message'=>'Account name mismatch'],'bank-account','does not match'],
            [['error'=>['code'=>'payload_too_large','message'=>'big']],'document','too large'],
            [['error'=>['code'=>'provider_rejected_request','message'=>'bad']],'bvn','not valid'],
        ];
        foreach ($cases as [$json,$slug,$needle]) {
            $r = SpeedmapFailureReason::map($json, 422, $slug);
            $this->assertStringContainsString($needle, $r['message'], $slug);
            $this->assertStringNotContainsString('Speedmap', $r['message'], $slug);
        }
    }

    #[Test] public function catalogue_failure_shows_reason_and_refund(): void
    {
        Http::fake(['*' => Http::response(['status'=>'not_found','message'=>'No record found'], 200)]);
        $u = User::create(['fullname'=>'Test User','username'=>'u'.uniqid(),'email'=>'u'.uniqid().'@example.com',
            'password'=>Hash::make('secret'),'user_status'=>'active','email_verified_at'=>now()]);
        AccountBalance::create(['user_id'=>$u->id,'email'=>$u->email,'user_balance'=>5000,'api_key'=>'user']);
        FeatureToggle::firstOrCreate(['feature_name'=>'identity_verification'],['is_active'=>true]);
        $this->actingAs($u)->post(route('services.identity.submit','passport'),
            ['passport_number'=>'A12345678','idempotency_key'=>'reason-1'])
            ->assertSessionHas('error', fn ($m) => str_contains($m,'No record was found for this passport number')
                && str_contains($m,'Your wallet has been refunded.')
                && !str_contains($m,'Speedmap'));
        $this->assertSame(5000.0, (float) AccountBalance::where('email',$u->email)->value('user_balance'));
    }

    #[Test] public function switcher_keeps_raw_for_admin_customer_gets_reason(): void
    {
        $p = CustomApi::create(['name'=>'Speedmap','provider_identifier'=>'speedmap','service_type'=>'nin_verification',
            'supported_modes'=>['nin'],'endpoint'=>'https://api.speedmap.io','config'=>[],'status'=>true,'priority'=>0]);
        Http::fake(['*' => Http::response(['status'=>'not_found','error'=>['code'=>'nin_suspended',
            'message'=>'This NIN is suspended on the national identity record and cannot be verified.']], 200)]);
        $res = app(SmartSwitcherService::class)->verifyNin(Request::create('/','POST',['number'=>'12345678901']), 'nin');
        $this->assertFalse($res['status']);
        $this->assertTrue($res['terminal']);
        $this->assertStringContainsString('NIMC office', $res['message']);
        $this->assertStringNotContainsString('Speedmap', $res['message']);
        $this->assertStringContainsString('suspended on the national identity', implode(' ', $res['errors']));
    }
}

<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\FeatureToggle;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Speedmap\SpeedmapCatalog;
use App\Services\Speedmap\SpeedmapClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class SpeedmapCatalogueServicesTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); SystemSetting::clearLocalCache(); SystemSetting::set('speedmap_api_key','sk_test_x','integrations'); }
    private function user(float $bal=5000): User
    {
        $u=User::create(['fullname'=>'Test User','username'=>'u'.uniqid(),'email'=>'u'.uniqid().'@example.com','password'=>Hash::make('secret'),'user_status'=>'active','email_verified_at'=>now()]);
        AccountBalance::create(['user_id'=>$u->id,'email'=>$u->email,'user_balance'=>$bal,'api_key'=>'user']);
        FeatureToggle::firstOrCreate(['feature_name'=>'identity_verification'],['is_active'=>true]);
        return $u;
    }
    #[Test] public function catalogue_has_18_services_priced_above_cost(): void
    {
        $all=SpeedmapCatalog::all(); $this->assertCount(18,$all);
        foreach($all as $slug=>$s){ $this->assertGreaterThan($s['cost'],SpeedmapCatalog::price($slug),$slug); }
        SystemSetting::set('speedmap_price_passport',650,'integrations'); SystemSetting::clearLocalCache();
        $this->assertSame(650.0,SpeedmapCatalog::price('passport'));
    }
    #[Test] public function every_service_calls_its_endpoint(): void
    {
        Http::fake(['*'=>Http::response(['status'=>'verified','id'=>'otp_1','reference_id'=>'r1','summary'=>['first_name'=>'Ada'],'data'=>['first_name'=>'Ada','last_name'=>'Bello','nin'=>'12345678901','gender'=>'female']])]);
        $in=['nin'=>'12345678901','share_code'=>'ABC123','bvn'=>'22222222221','phone'=>'08030000000','image'=>base64_encode('img'),'account_number'=>'0123456789','bank_code'=>'058','rc_number'=>'RC123','passport_number'=>'A12345678','license_number'=>'LAG123','vin'=>'VIN123','name'=>'Ada Bello','amount'=>1000,'document_type'=>'nin_slip','front_image'=>base64_encode('card')];
        $c=new SpeedmapClient();
        foreach(array_keys(SpeedmapCatalog::all()) as $slug){ $r=$c->verifyService($slug,$in); $this->assertTrue($r['ok'],$slug.': '.($r['message']??'')); }
        Http::assertSentCount(18);
        $this->assertTrue($c->verifyOtp('otp_1','123456')['ok']);
    }
    #[Test] public function hub_and_form_render_without_provider_name(): void
    {
        $u=$this->user();
        $this->actingAs($u)->get(route('services.identity.hub'))->assertOk()->assertSee('Identity Verification')->assertDontSee('Speedmap');
        $this->actingAs($u)->get(route('services.identity.show','document'))->assertOk()->assertSee('Photo of Card')->assertDontSee('Speedmap');
    }
    #[Test] public function submit_debits_once_and_stores_result(): void
    {
        Http::fake(['*'=>Http::response(['status'=>'verified','reference_id'=>'r9','data'=>['first_name'=>'Ada','last_name'=>'Bello','nin'=>'12345678901','gender'=>'female','photo'=>'abc']])]);
        $u=$this->user();
        $this->actingAs($u)->post(route('services.identity.submit','nin-advanced'),['nin'=>'12345678901','idempotency_key'=>'key-1'])->assertRedirect();
        $this->assertSame(4800.0,(float)AccountBalance::where('email',$u->email)->value('user_balance'));
        $this->assertSame(1,VerificationResult::where('user_id',$u->id)->count());
        $this->actingAs($u)->post(route('services.identity.submit','nin-advanced'),['nin'=>'12345678901','idempotency_key'=>'key-1']);
        $this->assertSame(4800.0,(float)AccountBalance::where('email',$u->email)->value('user_balance'));
    }
    #[Test] public function stackapi_tin_plate_address_disabled_until_keys_then_work(): void
    {
        $this->assertFalse(\App\Services\StackApi\StackApiClient::isConfigured());
        SystemSetting::set('stackapi_secret_key','Psk-test-x','integrations');
        SystemSetting::set('stackapi_public_key','Ppk-test-x','integrations'); SystemSetting::clearLocalCache();
        $this->assertTrue(\App\Services\StackApi\StackApiClient::isConfigured());
        Http::fake(['api.stackapi.app/v1/identity/address-verifications'=>Http::response(['data'=>['id'=>'addr1','status'=>'in_progress']],201),'*'=>Http::response(['status'=>'verified','id'=>'chk1','data'=>['name'=>'Ada Bello','tin'=>'12345678-0001']])]);
        $c=new \App\Services\StackApi\StackApiClient();
        $this->assertTrue($c->verifyTin('12345678')['ok']);
        $this->assertTrue($c->verifyPlate('ABC123DE')['ok']);
        $r=$c->submitAddress(['street'=>'1 Road','lga'=>'Ikeja','state'=>'Lagos','landmark'=>'Gate','firstname'=>'Ada','lastname'=>'Bello','phone'=>'08030000000','dob'=>'1990-01-02','idType'=>'NIN','idNumber'=>'12345678901'],'REF1');
        $this->assertTrue($r['ok']); $this->assertTrue($r['pending']);
        $this->assertGreaterThan(15000,\App\Services\StackApi\StackApiClient::price('address'));
    }
    #[Test] public function failure_refunds_wallet(): void
    {
        Http::fake(['*'=>Http::response(['status'=>'not_found','error'=>['message'=>'Not found']],404)]);
        $u=$this->user();
        $this->actingAs($u)->post(route('services.identity.submit','passport'),['passport_number'=>'A12345678','idempotency_key'=>'key-2']);
        $this->assertSame(5000.0,(float)AccountBalance::where('email',$u->email)->value('user_balance'));
    }
}

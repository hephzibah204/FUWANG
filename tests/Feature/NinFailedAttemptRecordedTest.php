<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class NinFailedAttemptRecordedTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); Cache::flush(); SystemSetting::clearLocalCache(); }
    private function user(float $bal=1000): User {
        $u=User::factory()->create();
        AccountBalance::create(['user_id'=>$u->id,'email'=>$u->email,'user_balance'=>$bal,'api_key'=>'user']);
        return $u;
    }
    #[Test]
    public function paid_nin_failure_creates_failed_record_with_provider_error_and_refunds(): void
    {
        $user=$this->user();
        SystemSetting::set('speedmap_api_key','sk_live_x','integrations');
        CustomApi::create(['name'=>'Speedmap','provider_identifier'=>'speedmap','service_type'=>'nin_verification','endpoint'=>'https://api.speedmap.io','status'=>true,'priority'=>0,'supported_modes'=>['nin']]);
        Http::fake(['api.speedmap.io/*'=>Http::response(['status'=>'failed','error'=>['code'=>'insufficient_balance','message'=>'Payment required']],402)]);
        $res=$this->actingAs($user)->postJson(route('services.nin.verify'),['mode'=>'nin','number'=>'12345678901']);
        $res->assertOk()->assertJson(['status'=>false]);
        $this->assertStringNotContainsString('Speedmap',$res->getContent());
        $record=VerificationResult::where('user_id',$user->id)->where('service_type','nin_verification')->latest()->first();
        $this->assertNotNull($record,'paid failed attempt must be recorded');
        $this->assertSame('failed',$record->status);
        $this->assertStringContainsString('Speedmap',(string)$record->getRawOriginal('provider_name'));
        $data=is_array($record->response_data)?$record->response_data:[];
        $this->assertStringContainsString('Payment required',(string)($data['failure_reason']??''));
        $this->assertTrue((bool)($data['refunded']??false));
        $this->assertSame(1000.0,(float)AccountBalance::where('user_id',$user->id)->value('user_balance'));
    }
    #[Test]
    public function explicit_unconfigured_speedmap_is_refused_before_debit(): void
    {
        $user=$this->user();
        $row=CustomApi::create(['name'=>'Speedmap','provider_identifier'=>'speedmap','service_type'=>'nin_verification','endpoint'=>'https://api.speedmap.io','status'=>true,'priority'=>0,'supported_modes'=>['nin']]);
        Http::fake();
        $res=$this->actingAs($user)->postJson(route('services.nin.verify'),['mode'=>'nin','number'=>'12345678901','api_provider_id'=>$row->id]);
        $res->assertOk()->assertJson(['status'=>false]);
        $this->assertSame(1000.0,(float)AccountBalance::where('user_id',$user->id)->value('user_balance'));
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'speedmap'));
    }
}

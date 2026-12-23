<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\DeveloperApiRequestLog;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\PaidActionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
class DeveloperApiRound3Test extends TestCase {
 use RefreshDatabase;
 protected function setUp():void{parent::setUp();Cache::flush();SystemSetting::clearLocalCache();}
 private function dev(float $bal=5000,array $abilities=['*'],?array $allow=null):array{
  $u=User::create(['fullname'=>'Dev','email'=>'d'.uniqid().'@example.com','password'=>Hash::make('Password@123'),'kyc_tier'=>2,'api_access_status'=>'approved','email_verified_at'=>now()]);
  AccountBalance::create(['user_id'=>$u->id,'email'=>$u->email,'user_balance'=>$bal]);
  $plain='plain-'.uniqid();
  $t=ApiToken::create(['user_id'=>$u->id,'name'=>'t','token_hash'=>hash('sha256',$plain),'abilities'=>$abilities,'rate_limit_per_minute'=>60,'environment'=>'live','ip_allowlist'=>$allow]);
  return [$u,'nx_'.$plain,$t];
 }
 public function test_reconciliation_pagination_me_balance_and_opaque_404():void{
  [$u,$key]=$this->dev(2289.80); [$other]=$this->dev();
  $mine=[]; for($i=0;$i<3;$i++)$mine[]=VerificationResult::create(['user_id'=>$u->id,'service_type'=>'nin_verification','identifier'=>'12345678901','provider_name'=>'x','status'=>'successful','response_data'=>[]]);
  $theirs=VerificationResult::create(['user_id'=>$other->id,'service_type'=>'nin_verification','identifier'=>'12345678901','provider_name'=>'x','status'=>'successful','response_data'=>[]]);
  $this->assertStringStartsWith('vrf_',$mine[0]->public_id);
  $this->assertSame(20,strlen($mine[0]->reference_id)); // VRF- + 16 hex
  $h=['Authorization'=>'Bearer '.$key];
  $this->withHeaders($h)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.balance_kobo',228980)->assertJsonPath('data.currency','NGN');
  $p1=$this->withHeaders($h)->getJson('/api/v1/verifications?limit=2')->assertOk()->assertJsonPath('has_more',true);
  $this->assertCount(2,$p1->json('data'));
  $p2=$this->withHeaders($h)->getJson('/api/v1/verifications?limit=2&starting_after='.$p1->json('next_cursor'))->assertOk()->assertJsonPath('has_more',false);
  $this->assertCount(1,$p2->json('data'));
  Transaction::create(['user_email'=>$u->email,'order_type'=>'API: NIN Verification','balance_before'=>2369.80,'balance_after'=>2289.80,'transaction_id'=>'NINAPI-TEST1','status'=>'successful']);
  $this->withHeaders($h)->getJson('/api/v1/charges')->assertOk()
    ->assertJsonPath('data.0.amount_charged_kobo',8000)->assertJsonPath('data.0.balance_after_kobo',228980)->assertJsonPath('data.0.currency','NGN');
  $this->withHeaders($h)->getJson('/api/v1/verifications/'.$mine[0]->public_id)->assertOk(); $this->assertStringContainsString('no-store',(string)$this->withHeaders($h)->getJson('/api/v1/verifications/'.$mine[0]->public_id)->headers->get('Cache-Control'));
  $this->withHeaders($h)->getJson('/api/v1/verifications/'.$theirs->public_id)->assertNotFound();
  $this->withHeaders($h)->getJson('/api/v1/verifications/vrf_doesnotexist')->assertNotFound();
  $this->withHeaders($h)->getJson('/api/v1/verifications/'.$theirs->id)->assertNotFound();
 }
 public function test_paid_action_kobo_fields_and_request_log():void{
  [$u,$key]=$this->dev(1000);
  $out=app(PaidActionService::class)->run($u,80.0,'API: NIN Verification','NINAPI',fn()=>['status'=>true,'message'=>'ok']);
  $this->assertTrue($out['ok']);
  $this->assertSame(8000,$out['result']['amount_charged_kobo']);
  $this->assertSame('NGN',$out['result']['currency']);
  $this->assertSame(92000,$out['result']['balance_after_kobo']);
  $this->withHeader('Authorization','Bearer '.$key)->getJson('/api/v1/me')->assertOk()->assertHeader('X-API-Version','v1');
  $log=DeveloperApiRequestLog::where('user_id',$u->id)->latest('id')->first();
  $this->assertNotNull($log->latency_ms); $this->assertNotEmpty($log->correlation_id);
  $this->withHeader('Authorization','Bearer '.$key)->getJson('/api/v1/request-logs')->assertOk()->assertJsonPath('data.0.path','/api/v1/me');
 }
 public function test_ip_allowlist_scoped_and_rotation_grace():void{
  [$u,$key,$token]=$this->dev(5000,['verifications'],['203.0.113.9']);
  $this->withHeader('Authorization','Bearer '.$key)->getJson('/api/v1/verifications')->assertForbidden();
  $token->forceFill(['ip_allowlist'=>['127.0.0.1']])->save();
  $this->withHeader('Authorization','Bearer '.$key)->getJson('/api/v1/verifications')->assertOk();
  $this->assertSame('127.0.0.1',$token->fresh()->last_used_ip);
  // scoped: verifications-only cannot use account /me
  $this->withHeader('Authorization','Bearer '.$key)->getJson('/api/v1/me')->assertForbidden();
  $this->actingAs($u)->postJson('/developer/tokens',['name'=>'scoped','abilities'=>['account'],'ip_allowlist'=>['127.0.0.1']])->assertOk();
  $scoped=ApiToken::where('user_id',$u->id)->where('name','scoped')->first();
  $this->assertSame(['account'],$scoped->abilities); $this->assertSame(['127.0.0.1'],$scoped->ip_allowlist);
  $r=$this->actingAs($u)->postJson('/developer/tokens/'.$token->id.'/rotate')->assertOk();
  $this->assertStringStartsWith('nx_',$r->json('token'));
  $this->assertNotNull($token->fresh()->grace_expires_at);
  $this->assertTrue($token->fresh()->expires_at->isFuture());
  $new=ApiToken::find($r->json('token_id'));
  $this->assertSame($token->id,$new->rotated_from_id);
  $this->withHeader('Authorization','Bearer '.$r->json('token'))->getJson('/api/v1/verifications')->assertOk();
  $this->withHeader('Authorization','Bearer '.$key)->getJson('/api/v1/verifications')->assertOk(); // grace
 }
 public function test_docs_no_localhost_and_changelog():void{
  $yaml=file_get_contents(public_path('api-docs/openapi.yaml'));
  $this->assertStringNotContainsString('localhost',$yaml);
  $this->assertStringContainsString('/charges:',$yaml);
  $this->assertStringContainsString('amount_charged_kobo',$yaml);
  $guide=file_get_contents(public_path('api-docs/integration-guide.md'));
  $this->assertStringContainsString('Versioning policy and changelog',$guide);
  $this->assertStringContainsString('Idempotency-Key',$guide);
 }
}

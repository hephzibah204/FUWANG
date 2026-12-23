<?php
namespace Tests\Feature;
use App\Jobs\DeliverDeveloperWebhook;
use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\DeveloperApiRequestLog;
use App\Models\DeveloperWebhookDelivery;
use App\Models\DeveloperWebhookEndpoint;
use App\Models\IdempotencyKey;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\DeveloperApi\DeveloperWebhookService;
use App\Services\IdempotencyService;
use App\Support\LogRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
class DeveloperApiRound2Top5Test extends TestCase {
 use RefreshDatabase;
 protected function setUp():void{parent::setUp();Cache::flush();SystemSetting::clearLocalCache();}
 private function dev(string $env='live',float $bal=0):array{
  $u=User::create(['fullname'=>'Dev','email'=>'d'.uniqid().'@example.com','password'=>Hash::make('Password@123'),'kyc_tier'=>2,'api_access_status'=>'approved','email_verified_at'=>now()]);
  AccountBalance::create(['user_id'=>$u->id,'email'=>$u->email,'user_balance'=>$bal]);
  $plain='plain-'.uniqid();
  ApiToken::create(['user_id'=>$u->id,'name'=>'t','token_hash'=>hash('sha256',$plain),'abilities'=>['*'],'rate_limit_per_minute'=>60,'environment'=>$env]);
  return [$u,($env==='test'?'nx_test_':'nx_').$plain];
 }
 public function test_webhook_register_signed_delivery_and_completion_event():void{
  Queue::fake();[$u,$key]=$this->dev('live',5000);
  $r=$this->withHeader('Authorization','Bearer '.$key)->postJson('/api/v1/webhooks',['url'=>'https://example.com/hook','events'=>['clearance.completed']]);
  $r->assertCreated()->assertJsonPath('status',true);
  $secret=$r->json('data.secret');$this->assertStringStartsWith('whsec_',$secret);
  $svc=app(DeveloperWebhookService::class);
  $this->assertSame(1,$svc->dispatch($u->id,'clearance.completed',['result_id'=>7]));
  $this->assertSame(0,$svc->dispatch($u->id,'wallet.refunded',['amount'=>1]));
  Queue::assertPushed(DeliverDeveloperWebhook::class);
  Http::fake(['example.com/*'=>Http::response('ok',200)]);
  $d=DeveloperWebhookDelivery::first();
  (new DeliverDeveloperWebhook($d->id))->handle();
  $this->assertSame('delivered',$d->fresh()->status);
  Http::assertSent(function($req)use($secret){
   $sig=$req->header('X-Fuwa-Signature')[0]??'';
   preg_match('/t=(\d+),v1=([a-f0-9]+)/',$sig,$m);
   return $m && hash_equals(hash_hmac('sha256',$m[1].'.'.$req->body(),$secret),$m[2]);
  });
 }
 public function test_test_key_deterministic_no_spend():void{
  [$u,$key]=$this->dev('test',0);
  $this->withHeader('Authorization','Bearer '.$key)->postJson('/api/v1/verifications/nin',['nin'=>'12345678901']+['reason'=>'kycVerification','consent'=>['obtained'=>true,'method'=>'online_checkbox','timestamp'=>now()->subHour()->toIso8601String()]])
   ->assertOk()->assertJsonPath('test_mode',true)->assertJsonPath('data.first_name','Test');
  $this->withHeader('Authorization','Bearer '.$key)->postJson('/api/v1/verifications/nin',['nin'=>'00000000000']+['reason'=>'kycVerification','consent'=>['obtained'=>true,'method'=>'online_checkbox','timestamp'=>now()->subHour()->toIso8601String()]])->assertNotFound();
  $this->withHeader('Authorization','Bearer '.$key)->postJson('/api/v1/verifications/clearance',['tracking_id'=>'99999999999']+['reason'=>'kycVerification','consent'=>['obtained'=>true,'method'=>'online_checkbox','timestamp'=>now()->subHour()->toIso8601String()]])->assertStatus(202);
  $this->withHeader('Authorization','Bearer '.$key)->postJson('/api/v1/verifications/nin',['nin'=>'51515151515']+['reason'=>'kycVerification','consent'=>['obtained'=>true,'method'=>'online_checkbox','timestamp'=>now()->subHour()->toIso8601String()]])->assertStatus(502);
  $this->assertSame(0.0,(float)AccountBalance::where('user_id',$u->id)->value('user_balance'));
 }
 public function test_auth_failures_logged_and_throttled():void{
  for($i=0;$i<30;$i++)$this->withHeader('Authorization','Bearer nx_bad'.$i)->getJson('/api/v1/me')->assertUnauthorized();
  $this->assertGreaterThanOrEqual(30,DeveloperApiRequestLog::where('endpoint_slug','auth_failure')->count());
  $this->withHeader('Authorization','Bearer nx_bad')->getJson('/api/v1/me')->assertStatus(429)->assertHeader('Retry-After');
 }
 public function test_error_envelope_and_headers_on_exception():void{
  $r=$this->getJson('/api/v1/me');
  $r->assertUnauthorized()->assertJsonPath('error.code','unauthorized')->assertJsonStructure(['error'=>['code','message','request_id']]);
  $r->assertHeader('X-Content-Type-Options','nosniff');$r->assertHeader('WWW-Authenticate','Bearer');
  $this->assertNotEmpty($r->headers->get('X-Correlation-ID'));
 }
 public function test_redaction_idempotency_stub_and_prune():void{
  $red=LogRedactor::redact(['nin'=>'12345678901','bvn'=>'222','share_code'=>'ABC','selfie'=>str_repeat('A',300),'ok'=>'yes']);
  $this->assertSame('[REDACTED]',$red['nin']);$this->assertSame('[REDACTED]',$red['selfie']);$this->assertSame('yes',$red['ok']);
  $svc=app(IdempotencyService::class);
  $claim=$svc->claim('test',1,'k1',['nin'=>'123']);
  $svc->complete($claim['record'],['ok'=>true,'txId'=>'TX1','result'=>['status'=>'successful','reference_id'=>'R1','data'=>['nin'=>'12345678901','photo'=>'x']]]);
  $stored=IdempotencyKey::first()->response;
  $this->assertSame('R1',$stored['result']['reference_id']);
  $this->assertStringNotContainsString('12345678901',json_encode($stored));
  DeveloperApiRequestLog::create(['method'=>'GET','path'=>'/api/v1/me','status_code'=>200,'requested_at'=>now()->subDays(100)]);
  $this->artisan('developer-api:prune-logs',['--days'=>90])->assertExitCode(0);
  $this->assertSame(0,DeveloperApiRequestLog::count());
 }
}

<?php
namespace Tests\Feature;
use App\Models\EnrollmentAgent;
use App\Models\User;
use App\Services\AccountKycIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class AgentNinIdentityStepTest extends TestCase {
 use RefreshDatabase;
 private function agent(bool $verified=false): array {
  $user=User::factory()->create(['email_verified_at'=>now()]);
  $agent=EnrollmentAgent::create(['user_id'=>$user->id,'full_name'=>'Bayo Test','phone_number'=>'08098765432','state'=>'Ogun','residential_address'=>'A','office_address'=>'B','bvn'=>'22334455667','nin'=>'11223344556','nin_verified'=>$verified,'nin_server_status'=>$verified?'verified':'pending_fallback','status'=>'approved','picture_path'=>'agents/photos/x.jpg','machine_imei'=>'356789012345678']);
  return [$user,$agent];
 }
 public function test_pending_card_links_to_exact_step_with_guide(): void {
  [$user]= $this->agent();
  $this->actingAs($user)->get(route('agent.dashboard'))->assertOk()
   ->assertSee('href="#nin-identity-step"',false)->assertSee('Tap to verify')
   ->assertSee('You do not upload a NIN slip here')->assertSee('Verify my NIN')
   ->assertSee('75% Health');
 }
 public function test_verify_success_updates_status(): void {
  [$user,$agent]=$this->agent();
  $this->mock(AccountKycIdentityService::class,function($m){$m->shouldReceive('verifyNinForTier')->once()->andReturn(['status'=>true,'message'=>'ok','data'=>[]]);});
  $this->actingAs($user)->post(route('agent.nin_verify'),['nin'=>'11223344556'])->assertSessionHas('success');
  $this->assertTrue($agent->fresh()->nin_verified);
  $this->assertSame('verified',$agent->fresh()->nin_server_status);
 }
 public function test_verify_failure_queues_retry_plainly(): void {
  [$user,$agent]=$this->agent();
  $this->mock(AccountKycIdentityService::class,function($m){$m->shouldReceive('verifyNinForTier')->once()->andThrow(new \RuntimeException('provider down'));});
  $this->actingAs($user)->post(route('agent.nin_verify'),['nin'=>'11223344556'])->assertSessionHas('info');
  $this->assertFalse($agent->fresh()->nin_verified);
  $this->assertSame('pending_fallback',$agent->fresh()->nin_server_status);
 }
 public function test_wrong_nin_rejected_without_provider_call(): void {
  [$user]=$this->agent();
  $this->mock(AccountKycIdentityService::class,function($m){$m->shouldNotReceive('verifyNinForTier');});
  $this->actingAs($user)->post(route('agent.nin_verify'),['nin'=>'99999999999'])->assertSessionHasErrors('nin');
 }
}

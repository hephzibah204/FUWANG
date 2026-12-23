<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
class DeveloperApiMe500RegressionTest extends TestCase {
 use RefreshDatabase;
 public function test_me_ok_when_balance_email_keyed_and_last_used_ip_column_missing(): void {
  Cache::flush(); SystemSetting::clearLocalCache();
  $u = User::create(['fullname'=>'Dev','email'=>'me500@example.com','password'=>Hash::make('Password@123'),'kyc_tier'=>2,'api_access_status'=>'approved','email_verified_at'=>now()]);
  $other = User::create(['fullname'=>'Other','email'=>'other500@example.com','password'=>Hash::make('Password@123'),'kyc_tier'=>2]);
  // Balance row keyed by email only (user_id points elsewhere): relation misses, fallback must find it.
  AccountBalance::create(['user_id'=>$other->id,'email'=>$u->email,'user_balance'=>2289.80]);
  $plain = 'plain-'.uniqid();
  ApiToken::create(['user_id'=>$u->id,'name'=>'t','token_hash'=>hash('sha256',$plain),'abilities'=>['*'],'rate_limit_per_minute'=>60,'environment'=>'live']);
  // Simulate code deployed before round-3 migration ran.
  Schema::table('api_tokens', fn($t) => $t->dropColumn('last_used_ip'));
  $this->withHeader('Authorization','Bearer nx_'.$plain)->getJson('/api/v1/me')
    ->assertOk()->assertJsonPath('data.balance_kobo', 228980)->assertJsonPath('data.email','me500@example.com');
 }
}

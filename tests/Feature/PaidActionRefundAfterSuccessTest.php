<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaidActionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
class PaidActionRefundAfterSuccessTest extends TestCase {
 use RefreshDatabase;
 private function userWithBalance(): User {
  $u = User::create(['fullname'=>'Dev','email'=>'paid'.uniqid().'@example.com','password'=>Hash::make('Password@123'),'kyc_tier'=>2]);
  AccountBalance::create(['user_id'=>$u->id,'email'=>$u->email,'user_balance'=>5000]);
  return $u;
 }
 public function test_post_processing_failure_after_success_never_refunds(): void {
  $u = $this->userWithBalance();
  // Simulate a crash in post-success bookkeeping (mark success).
  $this->app->instance(WalletService::class, new class extends WalletService {
   public function markTransactionSuccess(string $transactionId): void { throw new \RuntimeException('bookkeeping boom'); }
  });
  $out = app(PaidActionService::class)->run($u, 80.0, 'API: NIN Verification', 'NINAPI',
   fn () => ['status'=>true,'message'=>'NIN verified.','result_id'=>1,'data'=>['firstname'=>'A']]);
  $this->assertTrue($out['ok']);
  $this->assertEquals(4920.0, (float) AccountBalance::where('email',$u->email)->value('user_balance'));
  $this->assertSame(0, Transaction::where('transaction_id','like','%-RF')->count());
 }
 public function test_action_throw_still_refunds(): void {
  $u = $this->userWithBalance();
  $out = app(PaidActionService::class)->run($u, 80.0, 'API: NIN Verification', 'NINAPI',
   function () { throw new \RuntimeException('provider down'); });
  $this->assertFalse($out['ok']); $this->assertTrue($out['refunded']);
  $this->assertEquals(5000.0, (float) AccountBalance::where('email',$u->email)->value('user_balance'));
 }
 public function test_failure_result_still_refunds(): void {
  $u = $this->userWithBalance();
  $out = app(PaidActionService::class)->run($u, 80.0, 'API: NIN Verification', 'NINAPI',
   fn () => ['status'=>false,'message'=>'not found']);
  $this->assertFalse($out['ok']); $this->assertTrue($out['refunded']);
  $this->assertEquals(5000.0, (float) AccountBalance::where('email',$u->email)->value('user_balance'));
 }
}

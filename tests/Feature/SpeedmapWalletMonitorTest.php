<?php
namespace Tests\Feature;
use App\Models\SystemSetting;
use App\Models\VerificationResult;
use App\Services\Speedmap\SpeedmapWalletMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class SpeedmapWalletMonitorTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); Cache::flush(); SystemSetting::clearLocalCache(); }
    private function record(array $data, string $provider = 'speedmap'): void
    {
        VerificationResult::create(['service_type'=>'nin_verification','identifier'=>'x','provider_name'=>$provider,
            'user_id'=>\App\Models\User::factory()->create()->id,'status'=>'successful','reference_id'=>'r'.bin2hex(random_bytes(3)),'response_data'=>$data]);
    }
    #[Test] public function unset_opening_balance_is_truthful(): void
    {
        $s = SpeedmapWalletMonitor::summary();
        $this->assertNull($s['balance']);
        $this->assertSame('not_configured', $s['status']);
    }
    #[Test] public function spend_tracked_from_billing_and_catalogue_cost(): void
    {
        SpeedmapWalletMonitor::setOpening(10000, 5000);
        $this->record(['_billing_amount_kobo'=>10000]); // ₦100 billed
        $this->record(['_service'=>'phone']); // ₦50 catalogue cost
        $s = SpeedmapWalletMonitor::summary();
        $this->assertSame(9850.0, $s['balance']);
        $this->assertSame('ok', $s['status']);
    }
    #[Test] public function capitalised_provider_name_and_ledger_spend_reduce_balance(): void
    {
        SpeedmapWalletMonitor::setOpening(2250000, 5000);
        // Main NIN/BVN paths store provider_name 'Speedmap', no billing
        // captured historically: negotiated NIN fallback ₦50.
        $this->record([], 'Speedmap');
        // Billed not-found phone check: no successful record, ledger only.
        \Illuminate\Support\Facades\DB::table('speedmap_spend_ledger')->insert([
            'endpoint'=>'/v1/verify/phone','status'=>'not_found','amount_kobo'=>5000,
            'created_at'=>now()->addSecond(),'updated_at'=>now()->addSecond(),
        ]);
        $s = SpeedmapWalletMonitor::summary();
        $this->assertSame(100.0, $s['spend']);
        $this->assertSame(2249900.0, $s['balance']);
    }
    #[Test] public function client_ledgers_billed_not_found(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_test', 'integrations');
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            'status'=>'not_found','billing'=>['amount_kobo'=>5000],
        ], 200)]);
        $res = (new \App\Services\Speedmap\SpeedmapClient())->verifyPhone('08030000000');
        $this->assertFalse($res['ok']);
        $this->assertSame(5000, $res['billing_amount_kobo']);
        $this->assertDatabaseHas('speedmap_spend_ledger', ['endpoint'=>'/v1/verify/phone','status'=>'not_found','amount_kobo'=>5000]);
    }
    #[Test] public function low_balance_flagged(): void
    {
        SpeedmapWalletMonitor::setOpening(4000, 5000);
        $s = SpeedmapWalletMonitor::summary();
        $this->assertSame('low', $s['status']);
        $this->assertSame('bg-warning', $s['badge_class']);
    }
}

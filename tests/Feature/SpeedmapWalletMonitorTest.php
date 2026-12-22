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
    private function record(array $data): void
    {
        VerificationResult::create(['service_type'=>'nin_verification','identifier'=>'x','provider_name'=>'speedmap',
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
    #[Test] public function low_balance_flagged(): void
    {
        SpeedmapWalletMonitor::setOpening(4000, 5000);
        $s = SpeedmapWalletMonitor::summary();
        $this->assertSame('low', $s['status']);
        $this->assertSame('bg-warning', $s['badge_class']);
    }
}

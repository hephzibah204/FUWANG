<?php
namespace Tests\Feature;
use App\Services\Speedmap\SpeedmapClient;
use Tests\TestCase;
class ProviderTimeoutBudgetTest extends TestCase
{
    public function test_provider_calls_bounded_under_origin_limit(): void
    {
        $this->assertLessThanOrEqual(15, SpeedmapClient::TIMEOUT);
        $this->assertLessThanOrEqual(5, SpeedmapClient::CONNECT_TIMEOUT);
        foreach (['app/Services/Verification/SmartSwitcherService.php','app/Services/DataVerify/DataVerifyClient.php'] as $f) {
            $src = file_get_contents(base_path($f));
            $this->assertStringNotContainsString('timeout(45)', $src, $f);
            $this->assertStringNotContainsString('?: 60', $src, $f);
            $this->assertStringContainsString('connectTimeout(5)', $src, $f);
        }
        $switcher = file_get_contents(base_path('app/Services/Verification/SmartSwitcherService.php'));
        $this->assertStringContainsString('microtime(true) + 25', $switcher);
        $this->assertStringContainsString('Failover budget exhausted', $switcher);
    }
}

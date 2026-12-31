<?php
namespace Tests\Feature;
use App\Models\SystemSetting;
use App\Services\Speedmap\SpeedmapClient;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class SpeedmapFailedStatusFailoverTest extends TestCase
{
    use RefreshDatabase;
    #[Test]
    public function generic_failed_status_is_not_terminal_and_402_is_technical(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        Http::fake(['api.speedmap.io/*' => Http::response(
            ['status' => 'failed', 'error' => ['code' => 'insufficient_balance', 'message' => 'Payment required']], 402)]);
        $res = (new SpeedmapClient())->verifyNin('12345678901');
        $this->assertFalse($res['ok']);
        $this->assertFalse($res['terminal'], 'generic failed must fail over, not halt');
        $class = SmartSwitcherService::classifyProviderError($res['message'], $res['http_status'], $res['response_code'], $res['terminal']);
        $this->assertTrue($class['technical']);
        $this->assertFalse($class['terminal']);
    }
    #[Test]
    public function not_found_stays_terminal(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        Http::fake(['api.speedmap.io/*' => Http::response(['status' => 'not_found', 'message' => 'No record found'], 200)]);
        $res = (new SpeedmapClient())->verifyNin('12345678901');
        $this->assertTrue($res['terminal']);
    }
}

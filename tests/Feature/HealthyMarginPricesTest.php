<?php
namespace Tests\Feature;
use App\Models\SystemSetting;
use App\Services\Speedmap\SpeedmapCatalog;
use Tests\TestCase;
class HealthyMarginPricesTest extends TestCase {
    public function test_developer_defaults_carry_healthy_margin(): void {
        // cost => [key, floor]
        foreach ([250=>['developer_api_cac_price',400],200=>['developer_api_drivers_license_price',350],150=>['developer_api_voters_card_price',250]] as $cost=>[$key,$floor]) {
            $this->assertGreaterThanOrEqual($cost*1.5, $floor, $key);
        }
        $src = file_get_contents(app_path('Http/Controllers/Api/IdentityApiController.php'));
        $this->assertStringContainsString("'developer_api_cac_price', 400.0", $src);
        $this->assertStringContainsString("'developer_api_drivers_license_price', 350.0", $src);
        $this->assertStringContainsString("'developer_api_voters_card_price', 250.0", $src);
    }
    public function test_retail_catalogue_margins_healthy(): void {
        foreach (SpeedmapCatalog::all() as $slug=>$svc) {
            $this->assertGreaterThanOrEqual(max($svc['cost']*1.5, $svc['cost']+30), $svc['price'], $slug);
        }
    }
}

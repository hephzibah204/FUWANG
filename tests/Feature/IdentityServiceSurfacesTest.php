<?php
namespace Tests\Feature;
use Tests\TestCase;
class IdentityServiceSurfacesTest extends TestCase {
 public function test_all_surfaces_link_all_21_identity_services(): void {
  $partial=file_get_contents(resource_path('views/partials/identity-service-links.blade.php'));
  $this->assertStringContainsString('SpeedmapCatalog::all()',$partial);
  foreach(['services.tin_verify','services.plate_number','services.address_verify'] as $r) $this->assertStringContainsString($r,$partial);
  foreach(['services/price-list.blade.php','marketing/home.blade.php','layouts/nexus.blade.php','layouts/app.blade.php'] as $v)
   $this->assertStringContainsString('partials.identity-service-links',file_get_contents(resource_path('views/'.$v)),$v);
  $hub=file_get_contents(resource_path('views/services/identity/catalogue.blade.php'));
  foreach(['services.tin_verify','services.plate_number','services.address_verify'] as $r) $this->assertStringContainsString($r,$hub);
  $this->assertStringContainsString('services.identity.hub',file_get_contents(resource_path('views/components/nexus/mobile-nav.blade.php')));
  $this->assertCount(18,\App\Services\Speedmap\SpeedmapCatalog::all());
 }
 public function test_price_accepts_admin_model(): void { $this->assertSame(200.0, \App\Services\Speedmap\SpeedmapCatalog::price('nin-advanced', new \App\Models\Admin())); }
}

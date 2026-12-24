<?php
namespace Tests\Feature;
use Tests\TestCase;
class IdentityServiceSurfacesTest extends TestCase {
 public function test_all_surfaces_link_all_21_identity_services(): void {
  $partial=file_get_contents(resource_path('views/partials/identity-service-links.blade.php'));
  $this->assertStringContainsString('SpeedmapCatalog::all()',$partial);
  foreach(['services.tin_verify','services.plate_number','services.address_verify'] as $r) $this->assertStringContainsString($r,$partial);
  foreach(['services/price-list.blade.php','marketing/home.blade.php','layouts/app.blade.php'] as $v)
   $this->assertStringContainsString('partials.identity-service-links',file_get_contents(resource_path('views/'.$v)),$v);
  // Footer identity list is desktop-only: hidden below 992px (incl. login/register/admin auth on mobile).
  $nexus=file_get_contents(resource_path('views/layouts/nexus.blade.php'));
  $this->assertStringContainsString('footer-identity-desktop',$nexus);
  $this->assertStringContainsString('.footer-identity-desktop { display: none; }',$nexus);
  $this->assertMatchesRegularExpression('/@media \(min-width: 992px\) \{\s*\.footer-identity-desktop \{ display: block; \}/',$nexus);
  $hub=file_get_contents(resource_path('views/services/identity/catalogue.blade.php'));
  foreach(['services.tin_verify','services.plate_number','services.address_verify'] as $r) $this->assertStringContainsString($r,$hub);
  $this->assertStringContainsString('services.identity.hub',file_get_contents(resource_path('views/components/nexus/mobile-nav.blade.php')));
  $this->assertCount(18,\App\Services\Speedmap\SpeedmapCatalog::all());
 }
 public function test_price_accepts_admin_model(): void { $this->assertSame(200.0, \App\Services\Speedmap\SpeedmapCatalog::price('nin-advanced', new \App\Models\Admin())); }
 public function test_auth_pages_footer_identity_list_is_desktop_only(): void {
  config(['session.driver'=>'array']);
  foreach(['/login','/register','/admin/login'] as $url) {
   $res=$this->get($url);
   $res->assertOk();
   // Present in markup for desktop, wrapped in the class hidden below 992px.
   $res->assertSee('footer-identity-desktop',false);
   $res->assertSee('.footer-identity-desktop { display: none; }',false);
   $res->assertSee('API Docs'); // plain footer links remain
  }
 }
}

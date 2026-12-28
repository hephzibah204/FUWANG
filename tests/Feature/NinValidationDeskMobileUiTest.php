<?php
namespace Tests\Feature;
use Tests\TestCase;
class NinValidationDeskMobileUiTest extends TestCase {
 public function test_mobile_cards_and_controls(): void {
  $v=file_get_contents(resource_path('views/admin/verifications/nin_validation/index.blade.php'));
  foreach(['nv-desk','nv-engine','nv-actions','@media(max-width:767.98px)','grid-template-columns:1fr 1fr','.nv-desk thead{display:none}','attr(data-label)','data-label="Reference"','data-label="NIN"','data-label="Action"'] as $s) $this->assertStringContainsString($s,$v);
 }
}

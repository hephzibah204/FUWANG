<?php
namespace Tests\Feature;
use App\Http\Controllers\Service\VerificationController;
use App\Models\CustomApi;
use App\Services\Verification\SmartSwitcherService;
use App\Support\DeprecatedProviders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
class DeprecatedProvidersTest extends TestCase
{
    use RefreshDatabase;
    private function row(string $id, string $endpoint): CustomApi
    {
        return CustomApi::create(['name' => ucfirst($id), 'provider_identifier' => $id,
            'service_type' => 'nin_verification', 'supported_modes' => ['nin', 'validation', 'validation_status'],
            'endpoint' => $endpoint, 'status' => true, 'priority' => 1, 'api_key' => 'k', 'timeout_seconds' => 10]);
    }
    #[Test] public function deprecated_rows_never_candidates_for_new_submissions(): void
    {
        foreach (['vuvaa', 'ninauth', 'robosttech', 'verifyme', 'prembly', 'qoreid'] as $id) {
            $p = $this->row($id, "https://{$id}.example/api");
            $this->assertTrue(DeprecatedProviders::isDeprecated($p), $id);
            $this->assertFalse(app(SmartSwitcherService::class)->getCandidateProviders('nin')->contains('id', $p->id), $id);
            $this->assertFalse(app(VerificationController::class)->providerEnabledForNewSubmissions($id, true), $id);
        }
        // Endpoint marker catches a renamed row.
        $renamed = $this->row('band2', 'https://robosttech.com/api');
        $this->assertTrue(DeprecatedProviders::isDeprecated($renamed));
    }
    #[Test] public function dataverify_stays_and_status_polling_allowed(): void
    {
        $dv = $this->row('dataverify', 'https://dataverify.org/api');
        $this->assertFalse(DeprecatedProviders::isDeprecated($dv));
        $robost = $this->row('robosttech', 'https://robosttech.com/api');
        $this->assertFalse(DeprecatedProviders::blockedForMode($robost, 'validation_status'));
        $this->assertTrue(DeprecatedProviders::blockedForMode($robost, 'validation'));
    }
}

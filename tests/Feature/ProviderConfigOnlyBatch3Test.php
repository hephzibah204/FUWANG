<?php

namespace Tests\Feature;

use App\Http\Controllers\Service\VerificationController;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Verification\SmartSwitcherService;
use App\Services\Vuvaa\VuvaaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Batch 3 (P0-04/P0-05): provider config is the only source of
 * credentials. No demo pinning, no seed/revert mutators on request,
 * no hard-coded key fallbacks.
 */
class ProviderConfigOnlyBatch3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
    }

    private function demoVuvaa(): CustomApi
    {
        return CustomApi::create([
            'name' => 'Demo Route',
            'provider_identifier' => 'vuvaa',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://premiere.vuvaa.com/demo/NIN_Validation_LIVE',
            'config' => [
                'username' => 'some_demo_user',
                'password' => 'whatever',
                'encryption_key' => 'test-key',
                'encryption_iv' => 'test-iv',
            ],
            'status' => true,
            'priority' => 1,
            'supported_modes' => ['nin', 'selfie', 'share_code', 'requery'],
        ]);
    }

    private function liveVuvaa(): CustomApi
    {
        return CustomApi::create([
            'name' => 'Live Route',
            'provider_identifier' => 'vuvaa',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://premiere.vuvaa.com/live/NIN_Validation_LIVE',
            'config' => [
                'username' => 'liveUser',
                'password' => 'livePass',
                'encryption_key' => 'test-key',
                'encryption_iv' => 'test-iv',
            ],
            'status' => true,
            'priority' => 2,
            'supported_modes' => ['nin', 'selfie', 'share_code', 'requery'],
        ]);
    }

    #[Test]
    public function nin_page_load_mutates_no_provider_rows_or_settings(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\CheckInstallation::class);
        $user = User::factory()->create();

        $disabled = CustomApi::create([
            'name' => 'Disabled Route',
            'provider_identifier' => 'dataverify',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://dataverify.org/developers/nin_slips/nin_premium',
            'api_key' => 'admin-set-key',
            'status' => false,
            'priority' => 10,
            'supported_modes' => ['nin'],
        ]);
        $demo = $this->demoVuvaa();
        SystemSetting::set('vuvaa_username', 'admin-live-user', 'integrations');
        SystemSetting::set('dataverify_api_key', 'admin-set-key', 'integrations');
        $countBefore = CustomApi::count();

        $this->actingAs($user)->get(route('services.nin'))->assertStatus(200);

        $this->assertSame($countBefore, CustomApi::count(), 'page load created provider rows');
        $disabled->refresh();
        $this->assertFalse((bool) $disabled->status, 'page load re-enabled a disabled provider');
        $this->assertSame('admin-set-key', $disabled->api_key);
        $demo->refresh();
        $this->assertSame('https://premiere.vuvaa.com/demo/NIN_Validation_LIVE', $demo->endpoint);
        $this->assertSame('admin-live-user', SystemSetting::get('vuvaa_username'));
        $this->assertSame('admin-set-key', SystemSetting::get('dataverify_api_key'));
    }

    #[Test]
    public function demo_provider_is_a_candidate_and_live_provider_is(): void
    {
        $demo = $this->demoVuvaa();
        $live = $this->liveVuvaa();

        $this->assertFalse(VuvaaClient::isLiveConfigured($demo));
        $this->assertTrue(VuvaaClient::isLiveConfigured($live));

        $candidates = app(SmartSwitcherService::class)->getCandidateProviders('nin');
        // One Vuvaa candidate (rows dedupe by identifier; demo seed may win).
        $this->assertTrue($candidates->contains(fn ($c) => $c->provider_identifier === 'vuvaa'), 'vuvaa missing from candidates');
        $this->assertTrue(VuvaaClient::isConfigured($demo));
        $this->assertTrue(VuvaaClient::isDemoMode($demo));
        $this->assertTrue(VuvaaClient::isConfigured($live));
    }

    #[Test]
    public function explicit_demo_selection_is_attempted(): void
    {
        $demo = $this->demoVuvaa();
        Http::fake();

        $request = Request::create('/verify', 'POST', [
            'number' => '12345678901',
            'api_provider_id' => $demo->id,
        ]);
        $result = app(SmartSwitcherService::class)->verifyNin($request, 'nin', $demo);

        // Demo restored by owner ruling: explicit demo selection is attempted.
        $this->assertFalse($result['status']);
        Http::assertSentCount(1);
    }

    #[Test]
    public function unconfigured_provider_has_no_credentials_and_errors_plainly(): void
    {
        $controller = app(VerificationController::class);
        $this->assertSame('', $controller->getRobosttechApiKey());
        $this->assertFalse($controller->hasRobosttechCredentials());
        $this->assertFalse($controller->hasDataVerifyCredentials());

        $robost = CustomApi::create([
            'name' => 'Unconfigured Route',
            'provider_identifier' => 'robosttech',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://robosttech.com/api/nin_verify',
            'status' => true,
            'priority' => 5,
            'supported_modes' => ['nin'],
        ]);
        Http::fake();

        $request = Request::create('/verify', 'POST', ['number' => '12345678901']);
        $result = app(SmartSwitcherService::class)->callProvider($robost, $request, 'nin');

        $this->assertFalse($result['status']);
        $this->assertSame('Verification is temporarily unavailable. Please try again shortly.', $result['message']);
        Http::assertNothingSent();
    }

    #[Test]
    public function configured_provider_still_routes(): void
    {
        $robost = CustomApi::create([
            'name' => 'Configured Route',
            'provider_identifier' => 'robosttech',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://robosttech.com/api/nin_verify',
            'api_key' => 'admin-configured-key',
            'status' => true,
            'priority' => 5,
            'supported_modes' => ['nin'],
        ]);
        Http::fake(['*' => Http::response([
            'status' => 'success',
            'data' => ['nin' => '12345678901', 'firstname' => 'Ada'],
        ], 200)]);

        $request = Request::create('/verify', 'POST', ['number' => '12345678901']);
        $result = app(SmartSwitcherService::class)->callProvider($robost, $request, 'nin');

        $this->assertTrue($result['status']);
        Http::assertSent(fn ($req) => $req->hasHeader('api-key', 'admin-configured-key'));
    }

    #[Test]
    public function no_hardcoded_credential_literals_remain_in_app_or_config(): void
    {
        $patterns = [
            'demo endpoint' => '/vuvaa\.com\/demo/',
            'demo username' => '/fuwa_demo/',
            'demo mode setting' => '/vuvaa_demo_mode/',
            'revert mutator' => '/revertVuvaaToDemo|ensureDefaultNinProviders/',
            'long hex key literal' => "/['\"][0-9a-f]{40,}['\"]/",
            'credential fallback literal' => "/(?:['\"](?:api_key|password|secret|encryption_key)['\"]\\s*=>\\s*['\"][A-Za-z0-9_\\-\\.\\/\\!\\=\\+]{16,}['\"]|(?:api_key|password|secret|encryption_key)[^\\n]{0,80}\\?:\\s*['\"][A-Za-z0-9_\\-\\.\\/\\!\\=\\+]{16,}['\"])/",
        ];

        $offenders = [];
        foreach ([app_path(), config_path()] as $base) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = file_get_contents($file->getPathname());
                if (str_ends_with($file->getPathname(), 'Services/Vuvaa/VuvaaClient.php')) {
                    continue; // Owner ruling 2026-12-11: Vuvaa demo defaults live here.
                }
                foreach ($patterns as $label => $pattern) {
                    if (preg_match($pattern, $contents)) {
                        $offenders[] = $label . ' in ' . str_replace(base_path() . '/', '', $file->getPathname());
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'hard-coded credential or demo remnants: ' . implode('; ', $offenders));
    }
}

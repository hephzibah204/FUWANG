<?php
namespace Tests\Feature;
use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Developers must never see a provider name or band label, on any
 * surface: docs, portal, sandbox, OpenAPI, guide, or API responses.
 */
class DeveloperSurfaceProviderSweepTest extends TestCase
{
    use RefreshDatabase;

    private const NAMES = ['vuvaa', 'ninauth', 'robost', 'dataverify', 'verifyme', 'prembly', 'qoreid', 'speedmap', 'stackapi'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
    }

    public function test_developer_docs_portal_sandbox_openapi_have_no_provider_names(): void
    {
        $files = [
            resource_path('views/developer/docs.blade.php'),
            resource_path('views/developer/portal.blade.php'),
            resource_path('views/developer/sandbox.blade.php'),
            resource_path('views/agent/developer.blade.php'),
            public_path('api-docs/openapi.yaml'),
            public_path('api-docs/integration-guide.md'),
        ];
        foreach ($files as $file) {
            $body = strtolower((string) file_get_contents($file));
            foreach (self::NAMES as $name) {
                $this->assertStringNotContainsString($name, $body, basename($file) . " leaks {$name}");
            }
            $this->assertStringNotContainsString('provider_name', $body, basename($file) . ' exposes provider_name');
        }
    }

    public function test_responses_carry_no_provider_or_band_even_for_legacy_records(): void
    {
        $u = User::create(['fullname' => 'Dev', 'email' => 'sweep' . uniqid() . '@example.com',
            'password' => Hash::make('Password@123'), 'kyc_tier' => 2,
            'api_access_status' => 'approved', 'email_verified_at' => now()]);
        AccountBalance::create(['user_id' => $u->id, 'email' => $u->email, 'user_balance' => 5000]);
        $plain = 'plain-' . uniqid();
        ApiToken::create(['user_id' => $u->id, 'name' => 't', 'token_hash' => hash('sha256', $plain),
            'abilities' => ['*'], 'rate_limit_per_minute' => 60, 'environment' => 'live']);
        $h = ['Authorization' => 'Bearer nx_' . $plain];

        foreach (['Speedmap', 'Robosttech', 'DataVerify', 'Vuvaa', 'StackAPI'] as $provider) {
            $r = VerificationResult::create(['user_id' => $u->id, 'service_type' => 'nin_verification',
                'identifier' => '12345678901', 'provider_name' => $provider, 'status' => 'successful',
                'response_data' => ['firstname' => 'Ada', 'provider_name' => $provider,
                    'network_band' => 'Band 1', 'message' => $provider . ' verified this record']]);

            $one = $this->withHeaders($h)->getJson('/api/v1/verifications/' . $r->public_id)->assertOk();
            $body = strtolower($one->getContent());
            foreach (self::NAMES as $name) {
                $this->assertStringNotContainsString($name, $body, "getResult leaks {$name}");
            }
            $this->assertStringNotContainsString('provider_name', $body);
            $this->assertStringNotContainsString('band', $body);
            $this->assertSame('Ada', $one->json('data.result.firstname'));
        }

        $list = $this->withHeaders($h)->getJson('/api/v1/verifications')->assertOk();
        $body = strtolower($list->getContent());
        foreach (self::NAMES as $name) {
            $this->assertStringNotContainsString($name, $body, "verifications list leaks {$name}");
        }
        $this->assertStringNotContainsString('provider_name', $body);
        $this->assertStringNotContainsString('band', $body);
    }

    public function test_error_messages_naming_any_supplier_are_generic(): void
    {
        $switcher = app(SmartSwitcherService::class);
        foreach (['Vuvaa', 'NINAuth', 'RobostTech', 'DataVerify', 'VerifyMe', 'Prembly', 'QoreID', 'Speedmap', 'StackAPI'] as $name) {
            $safe = $switcher->customerSafeMessage($name . ' wallet balance is low');
            $this->assertStringNotContainsStringIgnoringCase($name, $safe);
        }
    }
}

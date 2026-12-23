<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\CustomApi;
use App\Models\DeveloperApiEndpoint;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\DeveloperApi\DeveloperApiCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeveloperApiCriticalHighFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
    }

    private function developer(array $abilities = ['*'], float $balance = 5000.0): array
    {
        $user = User::create([
            'fullname' => 'Dev User',
            'email' => 'dev' . uniqid() . '@example.com',
            'password' => Hash::make('Password@123'),
            'kyc_tier' => 2,
            'api_access_status' => 'approved',
            'email_verified_at' => now(),
        ]);
        AccountBalance::create(['user_id' => $user->id, 'email' => $user->email, 'user_balance' => $balance]);
        $plain = 'plain-' . uniqid();
        ApiToken::create([
            'user_id' => $user->id, 'name' => 'test',
            'token_hash' => hash('sha256', $plain), 'last_four' => substr($plain, -4),
            'abilities' => $abilities, 'rate_limit_per_minute' => 60,
        ]);

        return [$user, 'nx_' . $plain];
    }

    private function balance(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->value('user_balance');
    }

    private function speedmapRow(string $serviceType): CustomApi
    {
        return CustomApi::create([
            'name' => 'Speedmap', 'provider_identifier' => 'speedmap',
            'service_type' => $serviceType, 'endpoint' => 'https://api.speedmap.io',
            'config' => ['base_url' => 'https://api.speedmap.io'],
            'status' => true, 'priority' => 0, 'timeout_seconds' => 10,
        ]);
    }

    private function verifiedNin(): array
    {
        return ['reference_id' => 'spm_1', 'status' => 'verified', 'data' => [
            'first_name' => 'Ada', 'last_name' => 'Bello', 'nin' => '12345678901',
            'date_of_birth' => '1990-01-02', 'gender' => 'female', 'phone' => '08030000000',
        ]];
    }

    public function test_sandbox_execute_refuses_another_developers_key(): void
    {
        [$victim, $victimKey] = $this->developer();
        [$attacker] = $this->developer();

        $res = $this->actingAs($attacker)->postJson(route('developer.sandbox.execute'), [
            'api_key' => $victimKey,
            'endpoint' => '/api/v1/verifications/nin',
            'method' => 'POST',
            'payload' => ['number' => '12345678901', 'mode' => 'nin'],
            'simulation_mode' => false,
        ]);

        $res->assertOk()->assertJson(['status' => false, 'http_status' => 401]);
        $this->assertSame(5000.0, $this->balance($victim));
    }

    public function test_token_abilities_are_enforced_per_group(): void
    {
        [, $accountKey] = $this->developer(['account']);
        $this->withHeader('Authorization', 'Bearer ' . $accountKey)
            ->postJson('/api/v1/verifications/nin', ['number' => '12345678901', 'mode' => 'nin'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])
            ->assertStatus(403)->assertJson(['error' => ['code' => 'insufficient_scope'], 'required_ability' => 'verifications']);

        [, $verifyKey] = $this->developer(['verifications']);
        $this->withHeader('Authorization', 'Bearer ' . $verifyKey)
            ->postJson('/api/v1/vtu/airtime', ['network' => 'MTN', 'amount' => 100, 'phone' => '08012345678'])
            ->assertStatus(403)->assertJson(['error' => ['code' => 'insufficient_scope'], 'required_ability' => 'vtu']);
    }

    public function test_developer_nin_routes_to_speedmap_first_at_80(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        $this->speedmapRow('nin_verification');
        CustomApi::create([
            'name' => 'DataVerify', 'provider_identifier' => 'dataverify',
            'service_type' => 'nin_verification', 'endpoint' => 'https://dataverify.org',
            'status' => true, 'priority' => 1,
        ]);
        Http::fake(['api.speedmap.io/*' => Http::response($this->verifiedNin())]);

        [$user, $key] = $this->developer();
        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->postJson('/api/v1/verifications/nin', ['number' => '12345678901', 'mode' => 'nin'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])
            ->assertOk()->assertJson(['status' => true, 'data' => ['firstname' => 'Ada']]);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.speedmap.io/v1/verify/nin/advanced'));
        $this->assertSame(4920.0, $this->balance($user));
    }

    public function test_developer_nin_never_falls_back_and_refunds_on_failure(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        $this->speedmapRow('nin_verification');
        CustomApi::create([
            'name' => 'DataVerify', 'provider_identifier' => 'dataverify',
            'service_type' => 'nin_verification', 'endpoint' => 'https://dataverify.org',
            'status' => true, 'priority' => 1,
        ]);
        Http::fake([
            'api.speedmap.io/*' => Http::response(['status' => 'error', 'message' => 'upstream down'], 503),
            'dataverify.org/*' => Http::response(['status' => true, 'data' => ['firstname' => 'Ada']]),
        ]);

        [$user, $key] = $this->developer();
        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->postJson('/api/v1/verifications/nin', ['number' => '12345678901', 'mode' => 'nin'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])
            ->assertStatus(502)->assertJson(['status' => false]);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'dataverify.org'));
        $this->assertSame(5000.0, $this->balance($user), 'failed developer NIN must refund in full');
    }

    public function test_developer_nin_demographic_mode_refused_before_debit(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        $this->speedmapRow('nin_verification');
        Http::fake();

        [$user, $key] = $this->developer();
        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->postJson('/api/v1/verifications/nin', [
                'mode' => 'demographic', 'firstname' => 'Ada', 'lastname' => 'Bello',
                'dob' => '1990-01-02', 'gender' => 'female',
            ] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])
            ->assertStatus(422)->assertJson(['status' => false]);

        Http::assertNothingSent();
        $this->assertSame(5000.0, $this->balance($user));
    }

    public function test_developer_bvn_fails_over_in_priority_order(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        $this->speedmapRow('bvn_verification');
        CustomApi::create([
            'name' => 'Generic', 'provider_identifier' => 'generic',
            'service_type' => 'bvn_verification', 'endpoint' => 'https://example.com/bvn',
            'headers' => [], 'status' => true, 'priority' => 5,
        ]);
        Http::fake([
            'api.speedmap.io/*' => Http::response(['status' => 'error', 'message' => 'upstream down'], 503),
            'example.com/*' => Http::response(['status' => 'success', 'data' => [
                'bvn' => '22222222221', 'firstname' => 'Ada', 'lastname' => 'Bello',
            ]]),
        ]);

        [$user, $key] = $this->developer();
        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->postJson('/api/v1/verifications/bvn', ['number' => '22222222221', 'type' => 'basic'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])
            ->assertOk()->assertJson(['status' => true]);

        $this->assertSame(4900.0, $this->balance($user));
    }

    public function test_identity_developer_endpoints_work_and_charge(): void
    {
        SystemSetting::set('speedmap_api_key', 'sk_live_x', 'integrations');
        SystemSetting::set('stackapi_secret_key', 'sk_x', 'integrations');
        SystemSetting::set('stackapi_public_key', 'pk_x', 'integrations');
        Http::fake([
            'api.speedmap.io/v1/verify/business' => Http::response(['status' => 'verified', 'data' => ['company_name' => 'Example Ltd', 'status' => 'active']]),
            'api.speedmap.io/v1/verify/drivers-license' => Http::response(['status' => 'verified', 'data' => ['first_name' => 'Ada', 'last_name' => 'Bello']]),
            'api.speedmap.io/v1/verify/voters-card' => Http::response(['status' => 'verified', 'data' => ['first_name' => 'Ada', 'last_name' => 'Bello']]),
            'api.speedmap.io/v1/verify/phone' => Http::response(['status' => 'verified', 'data' => ['first_name' => 'Ada', 'last_name' => 'Bello', 'date_of_birth' => '1990-01-02']]),
            'api.speedmap.io/v1/verify/nin/advanced' => Http::response($this->verifiedNin()),
            'api.stackapi.app/*' => Http::response(['status' => 'verified', 'data' => ['tin' => '12345678-0001', 'name' => 'Example Ltd']]),
        ]);

        [$user, $key] = $this->developer();
        $h = ['Authorization' => 'Bearer ' . $key];

        $this->withHeaders($h)->postJson('/api/v1/verifications/cac', ['rc_number' => 'RC1234567'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);
        $this->withHeaders($h)->postJson('/api/v1/verifications/tin', ['number' => '12345678-0001'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);
        $this->withHeaders($h)->postJson('/api/v1/verifications/drivers-licence', ['license_number' => 'ABC123'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);
        $this->withHeaders($h)->postJson('/api/v1/verifications/voters-card', ['vin' => 'VIN123'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);
        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', ['phone' => '08012345678'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);
        $this->withHeaders($h)->postJson('/api/v1/verifications/share-code', ['share_code' => 'ABC123'] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);
        $this->withHeaders($h)->postJson('/api/v1/verifications/selfie', ['nin' => '12345678901', 'selfie' => base64_encode('jpeg')] + ['reason' => 'kycVerification', 'consent' => ['obtained' => true, 'method' => 'online_checkbox', 'timestamp' => now()->subHour()->toIso8601String()]])->assertOk()->assertJson(['status' => true]);

        // 300 + 200 + 200 + 150 + 100 + 80 + 150
        $this->assertSame(5000.0 - 1530.0, $this->balance($user));
    }

    public function test_catalogue_is_cached_and_retired_group_absent(): void
    {
        $catalog = app(DeveloperApiCatalog::class);
        $all = $catalog->all();
        $this->assertFalse($all->contains(fn ($e) => str_starts_with($e->slug, 'vuvaa.')));
        $this->assertTrue($all->contains('slug', 'verifications.cac'));
        $this->assertTrue($all->contains('slug', 'verifications.selfie'));

        DeveloperApiEndpoint::create([
            'slug' => 'test.cache_probe', 'group_name' => 'Test', 'name' => 'Probe',
            'method' => 'GET', 'path_pattern' => 'api/v1/probe', 'sort_order' => 999, 'is_enabled' => true,
        ]);
        $this->assertFalse($catalog->all()->contains('slug', 'test.cache_probe'), 'second read must come from cache');

        DeveloperApiCatalog::forgetCache();
        $this->assertTrue($catalog->all()->contains('slug', 'test.cache_probe'));
    }

    public function test_openapi_has_no_dead_or_retired_paths(): void
    {
        $yaml = file_get_contents(public_path('api-docs/openapi.yaml'));
        $this->assertStringNotContainsStringIgnoringCase('vuvaa', $yaml);
        $this->assertStringNotContainsString('api_provider_id', $yaml);

        preg_match_all('/^  (\/[^\s:]+):$/m', $yaml, $m);
        $uris = collect(Route::getRoutes())->map(fn ($r) => '/' . ltrim($r->uri(), '/'))->all();
        foreach ($m[1] as $path) {
            $expected = '/api/v1' . preg_replace('/\{[^}]+\}/', '{id}', $path);
            $found = collect($uris)->contains(fn ($u) => preg_replace('/\{[^}]+\}/', '{id}', $u) === $expected);
            $this->assertTrue($found, "OpenAPI path {$path} has no matching route");
        }
        foreach (['/verifications/cac', '/verifications/tin', '/verifications/drivers-licence',
                  '/verifications/voters-card', '/verifications/phone', '/verifications/share-code',
                  '/verifications/selfie'] as $path) {
            $this->assertContains($path, $m[1]);
        }
    }
}

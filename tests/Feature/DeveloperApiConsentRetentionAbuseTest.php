<?php
namespace Tests\Feature;

use App\Mail\AdminErrorNotificationMail;
use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\DeveloperApiRequestLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\DeveloperApi\DeveloperApiGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DeveloperApiConsentRetentionAbuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
        SystemSetting::set('speedmap_api_key', 'sk_live_test', 'integrations');
    }

    private function dev(float $bal = 5000, ?int $capKobo = null): array
    {
        $u = User::create(['fullname' => 'Dev', 'email' => 'd' . uniqid() . '@example.com',
            'password' => Hash::make('Password@123'), 'kyc_tier' => 2,
            'api_access_status' => 'approved', 'email_verified_at' => now()]);
        AccountBalance::create(['user_id' => $u->id, 'email' => $u->email, 'user_balance' => $bal]);
        $plain = 'plain-' . uniqid();
        $t = ApiToken::create(['user_id' => $u->id, 'name' => 't', 'token_hash' => hash('sha256', $plain),
            'abilities' => ['*'], 'rate_limit_per_minute' => 600, 'environment' => 'live',
            'daily_spend_cap_kobo' => $capKobo]);

        return [$u, 'nx_' . $plain, $t];
    }

    private function consent(array $over = []): array
    {
        return array_merge([
            'reason' => 'kycVerification',
            'consent' => ['obtained' => true, 'method' => 'online_checkbox',
                'timestamp' => now()->subHour()->toIso8601String()],
        ], $over);
    }

    private function fakePhone(): void
    {
        Http::fake(['api.speedmap.io/v1/verify/phone' => Http::response([
            'reference_id' => 'spm_1', 'status' => 'verified',
            'data' => ['first_name' => 'Ada', 'last_name' => 'Bello', 'phone' => '08030000000',
                'photo' => 'base64photo'],
        ])]);
    }

    public function test_consent_required_422_without_debit(): void
    {
        [$u, $key] = $this->dev();
        $h = ['Authorization' => 'Bearer ' . $key];

        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', ['phone' => '08030000000'])
            ->assertStatus(422)->assertJsonPath('error.code', 'consent_required');
        $this->withHeaders($h)->postJson('/api/v1/verifications/nin',
            ['number' => '12345678901', 'mode' => 'nin'] + $this->consent(['reason' => 'curiosity']))
            ->assertStatus(422);
        $this->withHeaders($h)->postJson('/api/v1/verifications/bvn',
            ['number' => '12345678901', 'type' => 'basic'] + $this->consent(
                ['consent' => ['obtained' => false, 'method' => 'otp', 'timestamp' => now()->toIso8601String()]]))
            ->assertStatus(422);
        $this->withHeaders($h)->postJson('/api/v1/verifications/cac',
            ['rc_number' => 'RC123'] + $this->consent(
                ['consent' => ['obtained' => true, 'method' => 'telepathy', 'timestamp' => now()->toIso8601String()]]))
            ->assertStatus(422);

        $this->assertSame(5000.0, (float) $u->balance->fresh()->user_balance);
        $this->assertSame(0, VerificationResult::count());
    }

    public function test_attestation_passes_to_provider_and_is_logged_encrypted_at_rest(): void
    {
        [$u, $key] = $this->dev();
        $this->fakePhone();
        $ts = now()->subHour()->toIso8601String();

        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->postJson('/api/v1/verifications/phone', ['phone' => '08030000000'] + $this->consent(
                ['consent' => ['obtained' => true, 'method' => 'otp', 'timestamp' => $ts]]))
            ->assertOk();

        // Developer attestation, not a hardcoded platform one.
        Http::assertSent(fn ($r) => $r['reason'] === 'kycVerification'
            && $r['consent']['obtained'] === true
            && $r['consent']['method'] === 'otp'
            && $r['consent']['timestamp'] === $ts
            && $r['context']['developer_attestation'] === true);

        $vr = VerificationResult::first();
        $this->assertSame('otp', $vr->consent_method);
        $this->assertSame('kycVerification', $vr->consent_reason);
        $this->assertNotNull($vr->consent_obtained_at);
        $this->assertSame(10000, $vr->amount_charged_kobo);
        $this->assertSame('Ada', $vr->response_data['firstname'] ?? $vr->response_data['first_name']);

        $raw = DB::table('verification_results')->where('id', $vr->id)->value('response_data');
        $this->assertStringStartsWith('enc:v1:', $raw);
        $this->assertStringNotContainsString('Ada', $raw);

        $log = DeveloperApiRequestLog::where('user_id', $u->id)->where('status_code', 200)->latest('id')->first();
        $this->assertSame('otp', $log->consent_method);
        $this->assertSame('kycVerification', $log->consent_reason);
        $this->assertNotEmpty($log->identifier_hash);
        $this->assertStringNotContainsString('08030000000', $log->identifier_hash);
    }

    public function test_dpa_terms_acceptance_required_and_stored(): void
    {
        $u = User::create(['fullname' => 'App', 'email' => 'a' . uniqid() . '@example.com',
            'password' => Hash::make('Password@123'), 'kyc_tier' => 2, 'email_verified_at' => now()]);
        $payload = ['website' => 'https://fintechapp.ng', 'intended_use' => 'KYC onboarding'];

        $this->actingAs($u)->postJson(route('developer.apply'), $payload)->assertStatus(422);
        $this->actingAs($u)->postJson(route('developer.apply'), $payload + ['accept_dpa_terms' => true])
            ->assertOk();

        $u->refresh();
        $this->assertNotNull($u->dpa_accepted_at);
        $this->assertSame(DeveloperApiGuard::DPA_VERSION, $u->dpa_version);
        $this->assertNotNull($u->terms_accepted_at);
        $this->assertSame(DeveloperApiGuard::TERMS_VERSION, $u->terms_version);
    }

    public function test_plaintext_fallback_and_activity_log_excludes_payload(): void
    {
        [$u] = $this->dev();
        $id = DB::table('verification_results')->insertGetId([
            'user_id' => $u->id, 'service_type' => 'nin_verification', 'identifier' => '12345678901',
            'provider_name' => 'x', 'status' => 'successful', 'reference_id' => 'VRF-LEGACY1',
            'response_data' => json_encode(['firstname' => 'Legacy', 'photo' => 'p']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $vr = VerificationResult::find($id);
        $this->assertSame('Legacy', $vr->response_data['firstname']);

        $vr->update(['status' => 'failed']);
        $raw = DB::table('verification_results')->where('id', $id)->value('response_data');
        $this->assertStringStartsWith('enc:v1:', $raw); // upgraded on save

        $props = DB::table('activity_log')->where('subject_id', $id)->pluck('properties')->implode(' ');
        $this->assertStringNotContainsString('Legacy', $props);
        $this->assertStringNotContainsString('12345678901', $props);
        $this->assertStringNotContainsString('response_data', $props);
    }

    public function test_retention_command_and_owner_erasure(): void
    {
        [$u, $key] = $this->dev();
        [$other, $otherKey] = $this->dev();
        $old = VerificationResult::create(['user_id' => $u->id, 'service_type' => 'nin_verification',
            'identifier' => '12345678901', 'provider_name' => 'x', 'status' => 'successful',
            'amount_charged_kobo' => 8000,
            'response_data' => ['firstname' => 'Ada', 'photo' => 'base64']]);
        DB::table('verification_results')->where('id', $old->id)
            ->update(['created_at' => now()->subDays(91)]);
        $recent = VerificationResult::create(['user_id' => $u->id, 'service_type' => 'nin_verification',
            'identifier' => '12345678902', 'provider_name' => 'x', 'status' => 'successful',
            'response_data' => ['firstname' => 'Bello']]);

        Artisan::call('developer-api:prune-verification-data');
        $old->refresh();
        $this->assertNull($old->response_data);
        $this->assertStringStartsWith('erased:', $old->identifier);
        $this->assertNotNull($old->data_erased_at);
        $this->assertSame('successful', $old->status);
        $this->assertSame(8000, $old->amount_charged_kobo);
        $this->assertNotEmpty($old->reference_id);
        $this->assertSame('Bello', $recent->fresh()->response_data['firstname']);

        // Owner erasure now; another developer gets 404.
        $this->withHeader('Authorization', 'Bearer ' . $otherKey)
            ->deleteJson('/api/v1/verifications/' . $recent->public_id)->assertNotFound();
        $this->assertNotNull($recent->fresh()->response_data);
        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->deleteJson('/api/v1/verifications/' . $recent->public_id)
            ->assertOk()->assertJsonPath('reference_id', $recent->reference_id);
        $this->assertNull($recent->fresh()->response_data);
    }

    public function test_daily_spend_cap_429_before_debit_and_portal_settable(): void
    {
        [$u, $key, $token] = $this->dev(5000, 10000); // ₦100/day; phone costs ₦100
        $this->fakePhone();
        $h = ['Authorization' => 'Bearer ' . $key];
        $payload = ['phone' => '08030000000'] + $this->consent();

        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', $payload)->assertOk();
        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', $payload)
            ->assertStatus(429)->assertJsonPath('error.code', 'spend_cap_exceeded');
        $this->assertSame(4900.0, (float) $u->balance->fresh()->user_balance); // one debit only
        $this->assertSame(10000, (int) DB::table('developer_api_daily_spend')
            ->where('api_token_id', $token->id)->value('amount_kobo'));

        // Portal raises the cap; next call goes through.
        $this->actingAs($u)->postJson(route('developer.tokens.spend_cap', $token->id),
            ['daily_spend_cap' => 500])->assertOk()
            ->assertJsonPath('daily_spend_cap_kobo', 50000);
        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', $payload)->assertOk();
    }

    public function test_repeated_cap_breaches_suspend_token(): void
    {
        [$u, $key, $token] = $this->dev(5000, 5000); // cap below one call's price
        $this->fakePhone();
        $h = ['Authorization' => 'Bearer ' . $key];
        $payload = ['phone' => '08030000000'] + $this->consent();

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders($h)->postJson('/api/v1/verifications/phone', $payload)->assertStatus(429);
        }
        $this->assertNotNull($token->fresh()->suspended_at);
        $this->assertSame(5000.0, (float) $u->balance->fresh()->user_balance);
        $this->withHeaders($h)->getJson('/api/v1/me')->assertStatus(403)
            ->assertJsonPath('error.code', 'token_suspended');
        $this->assertDatabaseHas('developer_api_abuse_events', ['event_type' => 'spend_cap_breach']);
    }

    public function test_velocity_alert_then_extreme_suspension(): void
    {
        Mail::fake();
        [$u, $key, $token] = $this->dev();
        $this->fakePhone();
        $hash = app(DeveloperApiGuard::class)->identifierHash(
            Request::create('/api/v1/verifications/phone', 'POST', ['phone' => '08030000000']));
        $seed = function (int $developers, int $offset = 0) use ($hash) {
            for ($i = 0; $i < $developers; $i++) {
                DeveloperApiRequestLog::create(['user_id' => 9000 + $offset + $i, 'method' => 'POST',
                    'path' => '/api/v1/verifications/phone', 'status_code' => 200,
                    'identifier_hash' => $hash, 'requested_at' => now()->subHour()]);
            }
        };
        $payload = ['phone' => '08030000000'] + $this->consent();
        $h = ['Authorization' => 'Bearer ' . $key];

        $seed(5); // alert threshold: 5 other developers + caller
        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', $payload)->assertOk();
        $this->assertDatabaseHas('developer_api_abuse_events', ['event_type' => 'velocity_alert']);
        Mail::assertQueued(AdminErrorNotificationMail::class);
        $this->assertNull($token->fresh()->suspended_at);

        $seed(5, 100); // now 10 seeded + caller = extreme
        $this->withHeaders($h)->postJson('/api/v1/verifications/phone', $payload)
            ->assertStatus(429)->assertJsonPath('error.code', 'token_suspended');
        $this->assertNotNull($token->fresh()->suspended_at);
        $this->assertDatabaseHas('developer_api_abuse_events', ['event_type' => 'velocity_extreme']);
    }
}

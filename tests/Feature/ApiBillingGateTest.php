<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Regression tests for the 2026-11-30 API audit fixes:
 *  - the 403 "access not approved" body must carry status:false plus a
 *    separate access_status field (it previously wrote 'status' twice,
 *    so clients received the string "pending" instead of a boolean);
 *  - the minimum wallet balance gate applies to billable (POST) calls
 *    only, so GET /me and DELETE /auth/token stay usable at ₦0;
 *  - billable calls below the minimum still return 402.
 */
class ApiBillingGateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Telescope must stay fully off for this file: its storage
     * listener re-enables recording at every request, and its tables
     * are not migrated in the test database.
     */
    public function createApplication(): \Illuminate\Foundation\Application
    {
        $_ENV['TELESCOPE_ENABLED'] = 'false';
        $_SERVER['TELESCOPE_ENABLED'] = 'false';

        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // SystemSetting keeps a static cache that survives app reboots
        // inside one test process; never let a previous test's settings
        // (notably api_approve_by_default) leak into this test.
        SystemSetting::clearLocalCache();
        Cache::flush();
    }

    /**
     * @return array{0: User, 1: string} the user and its plain token
     */
    private function makeUser(string $accessStatus, float $balance): array
    {
        $user = User::factory()->create([
            'kyc_tier' => 3,
            'api_access_status' => $accessStatus,
        ]);

        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $balance,
            'api_key' => 'user',
        ]);

        $plain = 'plain-' . bin2hex(random_bytes(8));
        ApiToken::create([
            'user_id' => $user->id,
            'name' => 'gate-test',
            'token_hash' => hash('sha256', $plain),
            'last_four' => substr($plain, -4),
            'abilities' => ['*'],
            'rate_limit_per_minute' => 60,
        ]);

        return [$user, $plain];
    }

    public function test_unapproved_user_gets_a_clean_403_shape(): void
    {
        [, $plain] = $this->makeUser('pending', 500);

        $this->withHeader('Authorization', 'Bearer ' . $plain)
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('status', false)
            ->assertJsonPath('error', 'api_access_denied')
            ->assertJsonPath('access_status', 'pending');
    }

    public function test_low_balance_user_can_still_read_own_profile(): void
    {
        [, $plain] = $this->makeUser('approved', 0);

        $this->withHeader('Authorization', 'Bearer ' . $plain)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_low_balance_user_can_still_revoke_a_token(): void
    {
        [, $plain] = $this->makeUser('approved', 0);

        $this->withHeader('Authorization', 'Bearer ' . $plain)
            ->deleteJson('/api/v1/auth/token')
            ->assertOk();

        $this->assertNotNull(ApiToken::first()->revoked_at);
    }

    public function test_low_balance_user_is_still_blocked_on_billable_calls(): void
    {
        [, $plain] = $this->makeUser('approved', 0);

        $this->withHeader('Authorization', 'Bearer ' . $plain)
            ->postJson('/api/v1/verifications/nin', ['number' => '12345678901', 'mode' => 'nin'])
            ->assertStatus(402)
            ->assertJsonPath('status', false)
            ->assertJsonPath('error', 'fund_not_sufficient');
    }

    public function test_rate_limit_headers_are_present(): void
    {
        [, $plain] = $this->makeUser('approved', 500);

        $response = $this->withHeader('Authorization', 'Bearer ' . $plain)
            ->getJson('/api/v1/me')
            ->assertOk();

        $response->assertHeader('X-RateLimit-Limit', '60');
        $this->assertNotNull($response->headers->get('X-RateLimit-Remaining'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\EnrollmentAgent;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Owner request 2026-11-30: add the developer API to the enrollment
 * agent dashboard. Agents use the same application and token system as
 * the public developer portal, presented inside the agency dashboard.
 */
class AgentDeveloperApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private EnrollmentAgent $agent;

    /**
     * Telescope must stay fully off for this file: its storage
     * listener re-enables recording at every request, and its tables
     * are not migrated in the test database, so a terminate-time
     * flush turns good responses into failures.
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
        // inside one test process; a previous test's settings (notably
        // api_approve_by_default, which the User accessor honours) must
        // not leak into this test's fresh database.
        SystemSetting::clearLocalCache();
        \Illuminate\Support\Facades\Cache::flush();

        $this->stopTelescope();

        $this->user = User::factory()->create(['kyc_tier' => 3]);
        $this->agent = EnrollmentAgent::create([
            'user_id' => $this->user->id,
            'full_name' => 'Developer Agent',
            'phone_number' => '08099887766',
            'residential_address' => 'Sample Residential 1',
            'office_address' => 'Sample Office 1',
            'bvn' => '12345678901',
            'nin' => '12345678901',
            'machine_imei' => '353095051716654',
            'utility_bill_path' => 'agent_kyc/test-utility-bill.pdf',
            'picture_path' => 'agent_kyc/test-passport.jpg',
            'state' => 'Lagos',
            'status' => 'approved',
            'license_status' => 'paid',
            'license_fee_paid' => 200000,
            'license_paid_at' => now(),
        ]);
    }

    /**
     * Telescope's entry queue is static: entries recorded during app
     * boot or a previous test survive into this test's app and are
     * flushed at request termination, where the missing telescope
     * tables turn a good response into a failure. Stop recording and
     * empty the queue.
     */
    private function stopTelescope(): void
    {
        if (class_exists(\Laravel\Telescope\Telescope::class)) {
            \Laravel\Telescope\Telescope::stopRecording();
            \Laravel\Telescope\Telescope::flushEntries();
        }
    }

    public function test_non_agent_is_redirected_to_registration(): void
    {
        $plain = User::factory()->create(['kyc_tier' => 3]);

        $this->actingAs($plain)
            ->get(route('agent.developer.index'))
            ->assertRedirect(route('agent.register'));
    }

    public function test_agent_without_api_access_sees_the_application_form(): void
    {
        $response = $this->actingAs($this->user)->get(route('agent.developer.index'));

        $response->assertOk();
        $response->assertSee('Developer API');
        $response->assertSee('Apply for API access');
        $response->assertSee('Not Applied');
    }

    public function test_agent_can_apply_and_status_becomes_pending(): void
    {
        $response = $this->actingAs($this->user)->post(route('agent.developer.apply'), [
            'accept_dpa_terms' => true,
            'website' => 'agentapp.example.com',
            'company_name' => 'Agent Ventures',
            'intended_use' => 'Verify NIN for customers in my shop app.',
            'estimated_monthly_volume' => '200 verifications',
        ]);

        $response->assertRedirect();
        $this->user->refresh();
        $this->assertSame('pending', $this->user->api_access_status);
        $this->assertSame('https://agentapp.example.com', $this->user->api_application_details['website']);
        $this->assertSame('Agent Ventures', $this->user->api_application_details['company_name']);
    }

    public function test_application_auto_approves_when_the_setting_says_so(): void
    {
        SystemSetting::set('api_approve_by_default', '1');
        Cache::flush();

        $this->actingAs($this->user)->post(route('agent.developer.apply'), [
            'accept_dpa_terms' => true,
            'website' => 'https://agentapp.example.com',
            'intended_use' => 'VTU resale in my app.',
        ]);

        $this->assertSame('approved', $this->user->fresh()->api_access_status);
    }

    public function test_unapproved_agent_cannot_create_a_token(): void
    {
        $this->stopTelescope();

        $this->actingAs($this->user)
            ->postJson(route('agent.developer.tokens.create'), ['name' => 'Shop app'])
            ->assertForbidden();

        $this->assertSame(0, ApiToken::count());
    }

    public function test_approved_agent_can_create_list_and_revoke_tokens(): void
    {
        $this->user->forceFill(['api_access_status' => 'approved'])->save();

        $this->stopTelescope();

        $create = $this->actingAs($this->user)
            ->postJson(route('agent.developer.tokens.create'), ['name' => 'Shop app']);
        $create->assertOk();
        $plain = $create->json('token');
        $this->assertStringStartsWith('nx_', $plain);

        $token = ApiToken::first();
        $this->assertNotNull($token);
        $this->assertSame($this->user->id, $token->user_id);
        $this->assertSame(hash('sha256', substr($plain, 3)), $token->token_hash);
        $this->assertSame(substr($plain, -4), $token->last_four);

        $page = $this->actingAs($this->user)->get(route('agent.developer.index'));
        $page->assertOk();
        $page->assertSee('Shop app');
        $page->assertSee('nx_••••' . $token->last_four);
        $page->assertDontSee($plain);

        $this->actingAs($this->user)
            ->postJson(route('agent.developer.tokens.revoke', $token->id))
            ->assertOk();
        $this->assertNotNull($token->fresh()->revoked_at);
    }

    public function test_agent_cannot_revoke_another_users_token(): void
    {
        $this->user->forceFill(['api_access_status' => 'approved'])->save();
        $other = User::factory()->create(['api_access_status' => 'approved']);
        $foreign = ApiToken::create([
            'user_id' => $other->id,
            'name' => 'Foreign key',
            'token_hash' => hash('sha256', 'foreign'),
            'last_four' => 'eign',
            'abilities' => ['*'],
            'rate_limit_per_minute' => 60,
        ]);

        $this->stopTelescope();

        $this->actingAs($this->user)
            ->postJson(route('agent.developer.tokens.revoke', $foreign->id))
            ->assertNotFound();

        $this->assertNull($foreign->fresh()->revoked_at);
    }

    public function test_dashboard_shows_the_developer_api_card(): void
    {
        $this->stopTelescope();

        $response = $this->actingAs($this->user)->get(route('agent.dashboard'));
        $response->assertOk();
        $response->assertSee('Developer API');
        $response->assertSee(route('agent.developer.index'));
    }
}

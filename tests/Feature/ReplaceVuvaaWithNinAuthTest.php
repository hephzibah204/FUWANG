<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\NinAuth\NinAuthClient;
use App\Services\Verification\SmartSwitcherService;
use App\Support\NetworkBandResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Owner ruling 2026-12-18: NINAuth replaces Vuvaa everywhere. */
class ReplaceVuvaaWithNinAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
    }

    private function vuvaa(): CustomApi
    {
        return CustomApi::create([
            'name' => 'VUVAA', 'provider_identifier' => 'vuvaa',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://premiere.vuvaa.com/demo/NIN_Validation_LIVE',
            'config' => ['username' => 'demo_user', 'password' => 'x', 'encryption_key' => 'k', 'encryption_iv' => 'i'],
            'status' => true, 'priority' => 1,
            'supported_modes' => ['nin', 'selfie', 'share_code', 'requery'],
        ]);
    }

    private function ninauth(): CustomApi
    {
        return CustomApi::create([
            'name' => 'NINAuth', 'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://app.ninauth.nimc.gov.ng',
            'config' => ['client_id' => 'ENT-TEST', 'client_secret' => 'live_sk_testonly'],
            'status' => true, 'priority' => 1,
            'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
        ]);
    }

    private function robost(): CustomApi
    {
        return CustomApi::create([
            'name' => 'RobostTech', 'provider_identifier' => 'robosttech',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://robosttech.com/api', 'api_key' => 'test-key',
            'status' => true, 'priority' => 3,
            'supported_modes' => ['nin', 'phone', 'demographic'],
        ]);
    }

    #[Test]
    public function ninauth_is_first_candidate_and_vuvaa_absent_for_all_modes(): void
    {
        $this->vuvaa();
        $ninauth = $this->ninauth();
        $this->robost();

        foreach (['nin', 'phone', 'share_code', 'selfie'] as $mode) {
            $candidates = app(SmartSwitcherService::class)->getCandidateProviders($mode);
            $this->assertFalse(
                $candidates->contains(fn ($c) => $c->provider_identifier === 'vuvaa'),
                "vuvaa still candidate for {$mode}"
            );
            $this->assertSame($ninauth->id, $candidates->first()?->id, "ninauth not first for {$mode}");
        }
        $this->assertSame('Band 1', NetworkBandResolver::resolve($ninauth));
        $this->assertSame(1, NinAuthClient::BAND);
    }

    #[Test]
    public function migration_disables_vuvaa_and_promotes_ninauth(): void
    {
        $vuvaa = $this->vuvaa();
        $ninauth = $this->ninauth();
        $ninauth->update(['priority' => 7, 'status' => false]);
        SystemSetting::set('ninauth_client_id', 'ENT-TEST', 'integrations');
        SystemSetting::set('ninauth_client_secret', 'live_sk_testonly', 'integrations');

        $migration = require database_path('migrations/2026_12_18_120000_replace_vuvaa_with_ninauth.php');
        $migration->up();

        $this->assertFalse((bool) $vuvaa->fresh()->status);
        $this->assertNotNull(CustomApi::find($vuvaa->id), 'vuvaa row/history must stay readable');
        $ninauth->refresh();
        $this->assertTrue((bool) $ninauth->status);
        $this->assertSame(1, (int) $ninauth->priority);
        $this->assertSame(['nin', 'phone', 'share_code', 'selfie'], $ninauth->supported_modes);
    }

    #[Test]
    public function settings_save_ignores_vuvaa_and_disables_it(): void
    {
        $vuvaa = $this->vuvaa();
        $this->ninauth();

        app(\App\Http\Controllers\Admin\SettingsController::class)->updateApiKeys(
            \Illuminate\Http\Request::create('/', 'POST', [
                'vuvaa_username' => 'should-not-stick',
                'ninauth_client_id' => 'ENT-TEST',
                'ninauth_client_secret' => 'live_sk_testonly',
            ])
        );

        $this->assertFalse((bool) $vuvaa->fresh()->status);
        $this->assertNotSame('should-not-stick', SystemSetting::get('vuvaa_username'));
        $ninauth = CustomApi::where('provider_identifier', 'ninauth')->first();
        $this->assertTrue((bool) $ninauth->status);
        $this->assertSame(1, (int) $ninauth->priority);
    }

    #[Test]
    public function nin_page_offers_ninauth_not_vuvaa(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\CheckInstallation::class);
        $this->vuvaa();
        $this->ninauth();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('services.nin'));
        $response->assertStatus(200);
        $response->assertDontSee('VUVAA');
        $response->assertDontSee('NINAuth'); // customer band label only
        $response->assertSee('Band 1');
    }

    #[Test]
    public function admin_dashboard_and_settings_show_ninauth_not_vuvaa(): void
    {
        $admin = Admin::factory()->create(['is_super_admin' => true]);
        Http::fake(['*' => Http::response(['status' => 'success', 'balance' => '1000.00'], 200)]);

        $dashboard = $this->actingAs($admin, 'admin')->get(route('admin.dashboard', ['refresh' => 1]));
        $dashboard->assertStatus(200);
        $dashboard->assertSee('NINAuth API');
        $dashboard->assertDontSee('VUVAA API');
        $dashboard->assertDontSee('name="vuvaa_username"', false);
        $dashboard->assertSee('name="ninauth_client_id"', false);
        // Solid button text wins in every state (teal-on-teal fix).
        $dashboard->assertSee('color: #0d1b34 !important', false);

        $settings = $this->actingAs($admin, 'admin')->get(route('admin.settings.index'));
        $settings->assertStatus(200);
        $settings->assertSee('NINAuth');
        $settings->assertDontSee('name="vuvaa_username"', false);
        $settings->assertDontSee('Band 7');
    }
}

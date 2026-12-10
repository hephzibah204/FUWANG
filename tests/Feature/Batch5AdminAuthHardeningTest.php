<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class Batch5AdminAuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function nonSuperAdmin(): Admin
    {
        return Admin::factory()->create(['is_super_admin' => false]);
    }

    private function superAdmin(): Admin
    {
        return Admin::factory()->create(['is_super_admin' => true]);
    }

    #[Test]
    public function non_super_admin_blocked_from_gated_groups_super_passes(): void
    {
        $gatedPosts = [
            route('admin.settings.deployment.pull'),
            route('admin.settings.api_keys'),
            route('admin.settings.pricing'),
            route('admin.agents.licenses.mark_paid', 1),
            route('admin.agents.approve', 1),
            route('admin.api_credentials.update'),
        ];

        foreach ($gatedPosts as $url) {
            $this->actingAs($this->nonSuperAdmin(), 'admin')
                ->post($url)
                ->assertRedirect(route('admin.dashboard'));
        }

        $this->actingAs($this->nonSuperAdmin(), 'admin')
            ->get(route('admin.verifications.ipe_clearance.export'))
            ->assertRedirect(route('admin.dashboard'));

        // Super admin passes the gate (may 404/422 downstream, never the gate redirect).
        $response = $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.settings.deployment.clear_cache'));
        $this->assertNotSame(route('admin.dashboard'), $response->headers->get('Location'));

        // Ordinary admin work still works for non-super admins.
        $this->actingAs($this->nonSuperAdmin(), 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk();
        $this->actingAs($this->nonSuperAdmin(), 'admin')
            ->get(route('admin.tickets'))
            ->assertOk();
    }

    #[Test]
    public function agent_approve_is_post_only(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')
            ->get('/admin/agents/1/approve')
            ->assertStatus(405);
    }

    #[Test]
    public function is_super_admin_zero_creates_non_super_and_destroy_guarded(): void
    {
        Permission::create(['name' => 'manage_admins', 'guard_name' => 'admin']);
        $actor = $this->nonSuperAdmin();
        $actor->givePermissionTo('manage_admins');
        $super = $this->superAdmin();

        $this->actingAs($actor, 'admin')->post(route('admin.admins.store'), [
            'username' => 'newadmin',
            'email' => 'newadmin@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'is_super_admin' => '0',
        ])->assertRedirect(route('admin.admins.index'));

        $created = Admin::where('email', 'newadmin@example.com')->first();
        $this->assertNotNull($created);
        $this->assertFalse((bool) $created->is_super_admin);

        // Non-super cannot delete a super admin.
        $this->actingAs($actor, 'admin')
            ->delete(route('admin.admins.destroy', $super))
            ->assertRedirect(route('admin.admins.index'));
        $this->assertDatabaseHas('admins', ['id' => $super->id]);

        // Last super admin cannot be deleted even by a super admin actor path.
        $this->actingAs($super, 'admin')
            ->delete(route('admin.admins.destroy', $super))
            ->assertRedirect(route('admin.admins.index'));
        $this->assertDatabaseHas('admins', ['id' => $super->id]);
    }

    #[Test]
    public function password_token_minting_endpoint_is_gone(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Password123!'),
            'api_access_status' => 'approved',
        ]);

        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertStatus(405);

        $this->assertSame(0, ApiToken::where('user_id', $user->id)->count());
    }

    #[Test]
    public function two_factor_qr_is_local_and_enable_binds_pending_secret(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Password123!')]);

        $response = $this->actingAs($user)->get(route('profile'));
        $response->assertOk();
        $response->assertDontSee('quickchart.io');
        $response->assertDontSee('chart.googleapis.com');

        $pending = session('profile_2fa_pending_secret');
        $this->assertNotEmpty($pending);

        $g2fa = new \PragmaRX\Google2FA\Google2FA;
        $code = $g2fa->getCurrentOtp($pending);

        // Wrong password refused.
        $this->actingAs($user)->postJson(route('profile.2fa.enable'), [
            'secret' => $pending,
            'one_time_password' => $code,
            'current_password' => 'wrong-password',
        ])->assertJson(['status' => false]);

        // Foreign secret refused even with valid code for it.
        $foreign = $g2fa->generateSecretKey();
        $this->actingAs($user)->postJson(route('profile.2fa.enable'), [
            'secret' => $foreign,
            'one_time_password' => $g2fa->getCurrentOtp($foreign),
            'current_password' => 'Password123!',
        ])->assertJson(['status' => false]);

        // Genuine pending secret + password + code works.
        $this->actingAs($user)->postJson(route('profile.2fa.enable'), [
            'secret' => $pending,
            'one_time_password' => $g2fa->getCurrentOtp($pending),
            'current_password' => 'Password123!',
        ])->assertJson(['status' => true]);
    }

    #[Test]
    public function google_unverified_existing_account_not_linked_verified_links(): void
    {
        $unverified = User::factory()->create([
            'email' => 'victim@example.com',
            'email_verified_at' => null,
            'google_id' => null,
        ]);

        $googleUser = \Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $googleUser->shouldReceive('getEmail')->andReturn('victim@example.com');
        $googleUser->shouldReceive('getId')->andReturn('google-123');
        $googleUser->shouldReceive('getName')->andReturn('Victim');
        $googleUser->shouldReceive('getAvatar')->andReturn(null);
        Socialite::shouldReceive('driver->user')->andReturn($googleUser);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull($unverified->fresh()->google_id);
        $this->assertNull($unverified->fresh()->email_verified_at);

    }

    #[Test]
    public function google_verified_existing_account_links(): void
    {
        // Verified account links and signs in.
        $verified = User::factory()->create([
            'email' => 'verified@example.com',
            'email_verified_at' => now(),
            'google_id' => null,
        ]);
        $googleUser2 = \Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $googleUser2->shouldReceive('getEmail')->andReturn('verified@example.com');
        $googleUser2->shouldReceive('getId')->andReturn('google-456');
        $googleUser2->shouldReceive('getName')->andReturn('Verified');
        $googleUser2->shouldReceive('getAvatar')->andReturn(null);
        Socialite::shouldReceive('driver->user')->andReturn($googleUser2);

        $this->get(route('auth.google.callback'));
        $this->assertAuthenticatedAs($verified);
        $this->assertSame('google-456', $verified->fresh()->google_id);
    }

    #[Test]
    public function password_reset_revokes_api_tokens(): void
    {
        $user = User::factory()->create(['password' => Hash::make('OldPassword123!')]);
        $token = ApiToken::create([
            'user_id' => $user->id,
            'name' => 'test',
            'token_hash' => hash('sha256', 'plain'),
            'last_four' => 'lain',
            'abilities' => ['*'],
            'rate_limit_per_minute' => 60,
        ]);

        $resetToken = \Illuminate\Support\Facades\Password::createToken($user);
        $this->post(route('password.update'), [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect(route('login'));

        $this->assertNotNull($token->fresh()->revoked_at);
    }

    #[Test]
    public function open_redirect_targets_refused(): void
    {
        $this->assertFalse(\App\Http\Controllers\Auth\GoogleAuthController::isSafeRelativePath('//evil.com'));
        $this->assertFalse(\App\Http\Controllers\Auth\GoogleAuthController::isSafeRelativePath('https://fuwa.ng.evil.com'));
        $this->assertFalse(\App\Http\Controllers\Auth\GoogleAuthController::isSafeRelativePath('/\\evil.com'));
        $this->assertTrue(\App\Http\Controllers\Auth\GoogleAuthController::isSafeRelativePath('/dashboard'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBottomNavTest extends TestCase
{
    use RefreshDatabase;

    private function bottomNav(string $html): string
    {
        $start = strpos($html, 'nexus-mobile-bottom-nav');
        $this->assertNotFalse($start, 'Bottom nav not rendered');
        $end = strpos($html, '</nav>', $start);

        return substr($html, $start, $end - $start);
    }

    public function test_super_admin_bottom_nav_points_to_admin_pages_never_user_wallet(): void
    {
        $admin = Admin::create([
            'username' => 'nav_super',
            'email' => 'nav-super@example.com',
            'password' => 'Admin@12345',
            'is_super_admin' => true,
        ]);

        $nav = $this->bottomNav($this->actingAs($admin, 'admin')->get(route('admin.dashboard'))->assertOk()->getContent());

        $this->assertStringContainsString(route('admin.dashboard'), $nav);
        $this->assertStringContainsString(route('admin.users.index'), $nav);
        $this->assertStringContainsString(route('admin.settings.index'), $nav);
        $this->assertStringContainsString(route('admin.transactions.index'), $nav);
        $this->assertStringContainsString(route('admin.profile.edit'), $nav);
        $this->assertStringNotContainsString('wallet/fund', $nav);
        $this->assertStringNotContainsString('>Wallet<', $nav);
    }

    public function test_regular_admin_bottom_nav_uses_verifications_not_super_admin_settings(): void
    {
        $admin = Admin::create([
            'username' => 'nav_admin',
            'email' => 'nav-admin@example.com',
            'password' => 'Admin@12345',
            'is_super_admin' => false,
        ]);

        $nav = $this->bottomNav($this->actingAs($admin, 'admin')->get(route('admin.dashboard'))->assertOk()->getContent());

        $this->assertStringContainsString(route('admin.verifications.index'), $nav);
        $this->assertStringNotContainsString(route('admin.settings.index'), $nav);
        $this->assertStringNotContainsString('wallet/fund', $nav);
    }

    public function test_user_bottom_nav_unchanged(): void
    {
        $user = User::factory()->create();

        $nav = $this->bottomNav($this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent());

        $this->assertStringContainsString('Wallet', $nav);
        $this->assertStringContainsString('wallet/fund', $nav);
        $this->assertStringNotContainsString('admin/settings', $nav);
    }
}

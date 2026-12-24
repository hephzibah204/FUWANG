<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeveloperApiStatCardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_stat_cards_link_to_their_sections(): void
    {
        $admin = Admin::create([
            'username' => 'cards_super',
            'email' => 'cards-super@example.com',
            'password' => 'Admin@12345',
            'is_super_admin' => true,
        ]);

        $html = $this->actingAs($admin, 'admin')
            ->get(route('admin.developer_api.index'))
            ->assertOk()
            ->getContent();

        // Pending Apps card goes straight to the filtered pending list.
        $this->assertStringContainsString(
            route('admin.developer_api.index', ['developer_filter' => 'pending']) . '#pending-applications',
            $html
        );
        $this->assertStringContainsString(
            route('admin.developer_api.index', ['developer_filter' => 'approved']) . '#api-applications',
            $html
        );
        $this->assertStringContainsString(
            route('admin.developer_api.index', ['developer_filter' => 'with_tokens']) . '#api-applications',
            $html
        );
        $this->assertStringContainsString('href="#recent-api-usage"', $html);
        $this->assertStringContainsString('href="#website-usage"', $html);
        $this->assertStringContainsString('href="#api-applications"', $html);

        // Anchor targets exist on the page.
        foreach (['pending-applications', 'api-applications', 'recent-api-usage', 'website-usage'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\EnrollmentAgent;
use App\Models\PreApprovedAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Owner screenshots 2026-12-11: shop thumbnails broken while the
 * passport rendered, and claim asked for agent code instead of name.
 */
class AgentOnboardingMediaAndClaimNameTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function owner_can_view_own_shop_picture(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('agent_kyc/shop1.jpg', 'fake-jpeg');
        // Media controller resolves real filesystem candidates.
        $dir = storage_path('app/public/agent_kyc');
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/shop1.jpg', 'fake-jpeg');

        $user = User::factory()->create(['user_status' => 'active']);
        EnrollmentAgent::create([
            'user_id' => $user->id,
            'full_name' => 'Shop Owner Agent',
            'phone_number' => '08012345678',
            'state' => 'Lagos',
            'residential_address' => 'Address',
            'office_address' => 'Address',
            'nin' => '12345678901',
            'bvn' => '12345678901',
            'shop_picture_paths' => ['agent_kyc/shop1.jpg'],
            'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->get(route('agent.media', ['path' => 'agent_kyc/shop1.jpg']))
            ->assertOk();

        $stranger = User::factory()->create(['user_status' => 'active']);
        $this->actingAs($stranger)
            ->get(route('agent.media', ['path' => 'agent_kyc/shop1.jpg']))
            ->assertForbidden();

        @unlink($dir . '/shop1.jpg');
    }

    #[Test]
    public function claim_search_by_full_name_shows_matched_name(): void
    {
        PreApprovedAgent::create([
            'agent_code' => 'FUWA-NAME-001',
            'full_name' => 'Adaeze Claim Tester',
            'email' => 'adaeze@example.com',
            'phone_number' => '08012345678',
            'nin' => '12345678901',
            'is_claimed' => false,
        ]);

        $found = $this->getJson(route('agent.search_preapproved', ['q' => 'Adaeze Claim Tester']))
            ->assertOk()
            ->json('agents.0');
        $this->assertSame('Adaeze C. T.', $found['full_name']);
        $this->assertSame('FUWA-NAME-001', $found['agent_code']);
        $this->assertStringNotContainsString('adaeze@example.com', json_encode($found));

        // Word order does not matter; one word alone finds nothing.
        $this->getJson(route('agent.search_preapproved', ['q' => 'Tester Adaeze']))
            ->assertJsonPath('agents.0.agent_code', 'FUWA-NAME-001');
        $this->getJson(route('agent.search_preapproved', ['q' => 'Adaeze']))
            ->assertJsonPath('agents', []);

        // Owner ruling: email, phone and NIN each find the profile.
        foreach (['adaeze@example.com', '08012345678', '+2348012345678', '12345678901'] as $q) {
            $this->getJson(route('agent.search_preapproved', ['q' => $q]))
                ->assertOk()
                ->assertJsonPath('agents.0.agent_code', 'FUWA-NAME-001')
                ->assertJsonPath('agents.0.full_name', 'Adaeze C. T.');
        }
        // Wrong identifiers find nothing.
        foreach (['other@example.com', '08099999999', '10987654321'] as $q) {
            $this->getJson(route('agent.search_preapproved', ['q' => $q]))
                ->assertJsonPath('agents', []);
        }
    }
}

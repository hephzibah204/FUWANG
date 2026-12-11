<?php

namespace Tests\Feature;

use App\Mail\AgentClaimVerificationMail;
use App\Models\EnrollmentAgent;
use App\Models\PreApprovedAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Batch 4 (P0-13/14/15/16/31/32): agent takeover closed.
 */
class AgentTakeoverBatch4Test extends TestCase
{
    use RefreshDatabase;

    private function rosterAgent(array $overrides = []): PreApprovedAgent
    {
        return PreApprovedAgent::create(array_merge([
            'agent_code' => 'FUWA-SEC-001',
            'full_name' => 'Secure Claim Agent',
            'email' => 'secureclaim@example.com',
            'phone_number' => '08012345678',
            'is_claimed' => false,
        ], $overrides));
    }

    private function claimPayload(string $otp): array
    {
        return [
            'agent_type' => 'existing',
            'company_agent_code' => 'FUWA-SEC-001',
            'claim_otp' => $otp,
            'full_name' => 'Secure Claim Agent',
            'email' => 'secureclaim@example.com',
            'phone_number' => '08012345678',
            'state' => 'Lagos',
            'residential_address' => 'Address',
            'office_address' => 'Address',
            'bvn' => '12345678901',
            'nin' => '10987654321',
            'has_machine' => '1',
            'machine_imei' => '864201041234567',
        ];
    }

    private function requestOtp(string $code = 'FUWA-SEC-001'): string
    {
        Mail::fake();
        $this->postJson(route('agent.send_claim_otp'), ['company_agent_code' => $code])->assertOk();
        $otp = null;
        Mail::assertSent(AgentClaimVerificationMail::class, function ($mail) use (&$otp) {
            $otp = $mail->otp;
            return true;
        });

        return (string) $otp;
    }

    private function makeAgent(string $status): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'user_status' => 'active']);
        EnrollmentAgent::create([
            'user_id' => $user->id,
            'full_name' => 'Agent ' . $status,
            'phone_number' => '08012345678',
            'residential_address' => 'Address',
            'office_address' => 'Address',
            'bvn' => '12345678901',
            'nin' => '10987654321',
            'status' => $status,
        ]);

        return $user;
    }

    #[Test]
    public function otp_locks_after_five_wrong_attempts(): void
    {
        $this->rosterAgent();
        $otp = $this->requestOtp();
        $wrong = $otp === '000000' ? '111111' : '000000';
        $user = User::factory()->create(['email_verified_at' => now(), 'user_status' => 'active']);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->from(route('agent.register'))
                ->post(route('agent.register.submit'), $this->claimPayload($wrong))
                ->assertSessionHasErrors(['claim_otp']);
        }

        // Even the correct code is dead now.
        $this->actingAs($user)->from(route('agent.register'))
            ->post(route('agent.register.submit'), $this->claimPayload($otp))
            ->assertSessionHasErrors(['claim_otp']);
        $this->assertDatabaseMissing('enrollment_agents', ['user_id' => $user->id]);
        $this->assertFalse(PreApprovedAgent::first()->is_claimed);
    }

    #[Test]
    public function genuine_claim_still_works_and_verifies_email(): void
    {
        $this->rosterAgent();
        $otp = $this->requestOtp();

        $response = $this->post(route('agent.register.submit'), array_merge($this->claimPayload($otp), [
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
        ]));

        $response->assertRedirect(route('agent.onboarding.index'));
        $user = User::where('email', 'secureclaim@example.com')->first();
        $this->assertNotNull($user);
        // OTP proved ownership of this address, so it starts verified.
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseHas('pre_approved_agents', [
            'agent_code' => 'FUWA-SEC-001',
            'is_claimed' => true,
            'claimed_by_user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('enrollment_agents', [
            'user_id' => $user->id,
            'company_agent_code' => 'FUWA-SEC-001',
            'status' => 'pending',
        ]);
    }

    #[Test]
    public function register_page_contains_no_roster(): void
    {
        $this->rosterAgent();
        $this->rosterAgent(['agent_code' => 'FUWA-SEC-002', 'full_name' => 'Second Roster Person', 'email' => 'second@example.com']);

        $response = $this->get(route('agent.register'));
        $response->assertOk();
        $response->assertDontSee('FUWA-SEC-001');
        $response->assertDontSee('FUWA-SEC-002');
        $response->assertDontSee('Secure Claim Agent');
        $response->assertDontSee('Second Roster Person');
    }

    #[Test]
    public function search_is_full_name_primary_code_alternative(): void
    {
        $this->rosterAgent();

        // Single word, email, phone and partial code never match.
        foreach (['Secure', 'FUWA-SEC', 'SEC-001'] as $q) {
            $this->getJson(route('agent.search_preapproved', ['q' => $q]))
                ->assertOk()
                ->assertJsonPath('agents', []);
        }

        // Owner ruling 2026-12-11: full name finds the profile.
        $byName = $this->getJson(route('agent.search_preapproved', ['q' => 'secure claim agent']))
            ->assertOk()
            ->json('agents.0');
        $this->assertSame('FUWA-SEC-001', $byName['agent_code']);
        $this->assertSame('Secure C. A.', $byName['full_name']);
        $this->assertArrayNotHasKey('email', $byName);

        $found = $this->getJson(route('agent.search_preapproved', ['q' => 'fuwa-sec-001']))
            ->assertOk()
            ->json('agents.0');
        $this->assertSame('FUWA-SEC-001', $found['agent_code']);
        $this->assertArrayNotHasKey('email', $found);
        $this->assertArrayNotHasKey('phone_number', $found);
    }

    #[Test]
    public function switch_mode_email_match_creates_nothing(): void
    {
        $this->rosterAgent();
        $user = User::factory()->create([
            'email' => 'secureclaim@example.com',
            'email_verified_at' => now(),
            'user_status' => 'active',
        ]);

        $this->actingAs($user)->post(route('agent.switch_mode'), ['mode' => 'agency'])
            ->assertRedirect(route('agent.register', ['type' => 'existing']));

        $this->assertDatabaseMissing('enrollment_agents', ['user_id' => $user->id]);
        $this->assertFalse(PreApprovedAgent::first()->is_claimed);
    }

    #[Test]
    public function suspended_and_rejected_agents_blocked_but_pending_can_onboard(): void
    {
        foreach (['suspended', 'rejected', 'pending'] as $status) {
            $user = $this->makeAgent($status);

            $this->actingAs($user)->get(route('agent.dashboard'))
                ->assertRedirect(route('agent.onboarding.index'));
            $this->actingAs($user)->get(route('agent.developer.index'))
                ->assertRedirect(route('agent.onboarding.index'));
            $this->actingAs($user)->get(route('agent.id_card'))
                ->assertRedirect(route('agent.onboarding.index'));

            // Onboarding portal itself stays reachable.
            $this->actingAs($user)->get(route('agent.onboarding.index'))->assertOk();
        }
    }

    #[Test]
    public function approved_agent_reaches_dashboard(): void
    {
        $user = $this->makeAgent('approved');
        $this->actingAs($user)->get(route('agent.dashboard'))->assertOk();
    }

    #[Test]
    public function new_agent_unverified_until_link_clicked(): void
    {
        $response = $this->post(route('agent.register.submit'), [
            'agent_type' => 'new',
            'full_name' => 'Fresh Agent',
            'email' => 'freshagent@example.com',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'phone_number' => '08099112233',
            'state' => 'Lagos',
            'residential_address' => 'Home Address',
            'office_address' => 'Office Address',
            'bvn' => '12345678901',
            'nin' => '10987654321',
            'has_machine' => '0',
            'machine_imei' => '',
        ]);

        $response->assertRedirect(route('verification.notice'));
        $user = User::where('email', 'freshagent@example.com')->first();
        $this->assertNull($user->email_verified_at);

        // Verified-only agent area stays closed until verification.
        $this->actingAs($user)->get(route('agent.onboarding.index'))
            ->assertRedirect(route('verification.notice'));
    }

    #[Test]
    public function unknown_existing_code_rejected(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'user_status' => 'active']);

        $this->actingAs($user)->from(route('agent.register'))->post(route('agent.register.submit'), [
            'agent_type' => 'existing',
            'company_agent_code' => 'FUWA-NOPE-999',
            'claim_otp' => '123456',
            'full_name' => 'Nobody Agent',
            'email' => $user->email,
            'phone_number' => '08012345678',
            'state' => 'Lagos',
            'residential_address' => 'Address',
            'office_address' => 'Address',
            'bvn' => '12345678901',
            'nin' => '10987654321',
            'has_machine' => '1',
            'machine_imei' => '864201041234567',
        ])->assertSessionHasErrors(['company_agent_code']);

        $this->assertDatabaseMissing('enrollment_agents', ['user_id' => $user->id]);
    }
}

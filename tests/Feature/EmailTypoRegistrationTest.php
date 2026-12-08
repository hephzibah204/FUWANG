<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Support\EmailTypo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Owner ruling 2026-12-08: stop undeliverable email addresses at
 * the registration door. The verification-email investigation found
 * accounts registered as "name@gma" and "name@gmail.co" that could
 * never receive the verification email, while 174 of 186 recent
 * users verified without any problem.
 */
class EmailTypoRegistrationTest extends TestCase
{
    use RefreshDatabase;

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

        SystemSetting::clearLocalCache();
        Cache::flush();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'fullname' => 'Typo Test User',
            'username' => 'TypoTester1',
            'email' => 'typo.tester@gmail.com',
            'phone' => '08133576852',
            'password' => 'Pass123@#',
            'transaction_pin' => '1234',
        ], $overrides);
    }

    public function test_suggester_catches_real_typos_and_leaves_good_domains_alone(): void
    {
        $this->assertSame('akinade@gmail.com', EmailTypo::suggestionFor('akinade@gma'));
        $this->assertSame('akinade@gmail.com', EmailTypo::suggestionFor('akinade@gmail.co'));
        $this->assertSame('akinade@gmail.com', EmailTypo::suggestionFor('akinade@gmial.com'));
        $this->assertSame('bola@yahoo.com', EmailTypo::suggestionFor('bola@yahoo.con'));
        $this->assertSame('bola@hotmail.com', EmailTypo::suggestionFor('bola@hotmial.com'));

        $this->assertNull(EmailTypo::suggestionFor('akinade@gmail.com'));
        $this->assertNull(EmailTypo::suggestionFor('school@brand.new.user@example.com'));
        $this->assertNull(EmailTypo::suggestionFor('admin@mygmail.com'));
        $this->assertNull(EmailTypo::suggestionFor('office@hephzibah.com.ng'));
        $this->assertNull(EmailTypo::suggestionFor('user@gmail.com.ng'));
    }

    public function test_registration_with_gmail_co_is_stopped_with_the_correction(): void
    {
        $response = $this->postJson('/register', $this->payload(['email' => 'typo.tester@gmail.co']));

        $response->assertStatus(422);
        $this->assertStringContainsString('Did you mean typo.tester@gmail.com', (string) $response->json('errors.email.0'));
        $this->assertSame(0, User::where('email', 'like', 'typo.tester%')->count());
    }

    public function test_registration_with_incomplete_domain_is_stopped(): void
    {
        $response = $this->postJson('/register', $this->payload(['email' => 'typo.tester@gma']));

        $response->assertStatus(422);
        $this->assertNotNull($response->json('errors.email.0'));
        $this->assertSame(0, User::where('email', 'like', 'typo.tester%')->count());
    }

    public function test_registration_with_a_good_address_still_succeeds(): void
    {
        $response = $this->postJson('/register', $this->payload());

        $response->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'typo.tester@gmail.com']);
    }

    public function test_agent_registration_with_a_typo_is_stopped_too(): void
    {
        $response = $this->post(route('agent.register.submit'), [
            'agent_type' => 'new',
            'full_name' => 'Typo Agent',
            'phone_number' => '08099887766',
            'email' => 'typo.agent@gmail.co',
            'password' => 'Pass123@#',
            'password_confirmation' => 'Pass123@#',
            'bvn' => '12345678901',
            'nin' => '12345678901',
            'state' => 'Lagos',
            'residential_address' => 'Sample Residential 1',
            'office_address' => 'Sample Office 1',
            'has_machine' => '0',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Did you mean typo.agent@gmail.com', session('errors')->get('email')[0]);
    }

    public function test_verify_page_tells_users_to_check_spam(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        $this->actingAs($user)
            ->get(route('verification.notice'))
            ->assertOk()
            ->assertSee('spam or promotions folder');
    }
}

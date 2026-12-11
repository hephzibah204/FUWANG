<?php

namespace Tests\Feature;

use App\Mail\AdminErrorNotificationMail;
use App\Models\Admin;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AdminErrorNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Regression tests for the 2026-12-11 registration incident: a
 * customer registering with ordinary inputs got the generic
 * "Something went wrong... technical team has been notified"
 * banner. Root cause: Batch 6 hashed transaction PINs (60-char
 * bcrypt) while users.transaction_pin was still varchar(4), so
 * production MySQL strict mode rejected the insert. The widening
 * migration ships with these tests; SQLite cannot enforce varchar
 * length, so the pin-hash assertion pins the contract instead.
 *
 * Also pins the owner ruling that followed: the admin is truly
 * notified by email (queued, deduplicated, no PII), and the
 * customer copy claims notification only when that mail queued.
 */
class RegistrationFailureAndAdminNotifyTest extends TestCase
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
        // Shape of the failing customer's inputs (hyphenated
        // uppercase username, gmail address, 11-digit phone),
        // with invented values.
        return array_merge([
            'fullname' => 'Test Registrant Example',
            'username' => 'AL-EXAMPLE',
            'email' => 'test.registrant3@example.com',
            'phone' => '08037920000',
            'password' => 'ExamplePass12@',
            'transaction_pin' => '2468',
        ], $overrides);
    }

    public function test_registration_with_customer_shaped_inputs_succeeds_and_stores_hashed_pin(): void
    {
        Notification::fake();
        Mail::fake();

        $response = $this->postJson('/register', $this->payload());

        $response->assertOk();
        $response->assertJsonPath('status', 'success');

        $user = User::where('email', 'test.registrant3@example.com')->first();
        $this->assertNotNull($user);
        $storedPin = (string) $user->getRawOriginal('transaction_pin');
        $this->assertTrue(Hash::isHashed($storedPin), 'PIN must be stored hashed');
        $this->assertGreaterThan(4, strlen($storedPin), 'Hashed PIN needs the widened column');
        $this->assertTrue($user->verifyTransactionPin('2468'));

        // No admin error mail for a successful registration.
        Mail::assertNotQueued(AdminErrorNotificationMail::class);
    }

    public function test_unhandled_registration_failure_queues_admin_email_and_copy_says_so(): void
    {
        Mail::fake();
        Admin::create([
            'username' => 'boss',
            'fullname' => 'Boss Admin',
            'email' => 'boss@example.com',
            'password' => 'irrelevant-test-password',
            'is_super_admin' => true,
        ]);

        User::creating(function () {
            throw new \RuntimeException('Insert failed for customer@example.com phone 08037920000');
        });

        $response = $this->postJson('/register', $this->payload());

        $response->assertStatus(500);
        $response->assertJsonPath(
            'message',
            'Something went wrong on our end. The admin has been notified by email. Please try again later.'
        );

        Mail::assertQueued(AdminErrorNotificationMail::class, function ($mail) {
            return $mail->hasTo('boss@example.com')
                && $mail->queue === 'emails'
                && ! str_contains($mail->sanitisedMessage, 'customer@example.com')
                && ! str_contains($mail->sanitisedMessage, '08037920000');
        });

        // Identical failure inside the window: deduplicated, one
        // email total, copy still truthful.
        $second = $this->postJson('/register', $this->payload([
            'username' => 'AL-OTHER',
            'email' => 'other.registrant@example.com',
        ]));
        $second->assertStatus(500);
        Mail::assertQueuedCount(1);
    }

    public function test_copy_does_not_claim_notification_when_queueing_fails(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Queue unavailable'));

        User::creating(function () {
            throw new \RuntimeException('Insert failed');
        });

        $response = $this->postJson('/register', $this->payload());

        $response->assertStatus(500);
        $response->assertJsonPath(
            'message',
            'Something went wrong on our end. Please try again later, or contact support if it keeps happening.'
        );
    }

    public function test_admin_error_email_template_renders(): void
    {
        $html = view('emails.admin.error-notification', [
            'context' => 'POST /register',
            'exceptionClass' => 'RuntimeException',
            'sanitisedMessage' => 'Insert failed',
            'location' => 'RegisterController.php:72',
            'referenceId' => 'abc123',
            'occurredAt' => '11 Dec 2026, 1:24 pm WAT',
        ])->render();

        $this->assertStringContainsString('SERVER ERROR', $html);
        $this->assertStringContainsString('#0D1B34', $html);
        $this->assertStringContainsString('POST /register', $html);
    }

    public function test_notifier_sanitises_pii_and_tokens(): void
    {
        $clean = AdminErrorNotifier::sanitise(
            'Duplicate entry for jane.doe@example.com, NIN 12345678901, key abcdefghijklmnopqrstuvwxyz0123456789ABCD'
        );

        $this->assertStringNotContainsString('jane.doe@example.com', $clean);
        $this->assertStringNotContainsString('12345678901', $clean);
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123456789ABCD', $clean);
    }
}

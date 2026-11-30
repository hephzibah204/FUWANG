<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Regression tests for the 2026-11-30 registration incident: a user
 * who had already registered at 12:23 WAT retried at 12:40 WAT and
 * saw only "An error occurred. Please try again." The server knew
 * the exact errors ("The username has already been taken." /
 * "The email has already been taken.") but the global error handler
 * returned them in a custom envelope (error.details) with no
 * top-level message/errors keys, and the registration page only
 * reads the standard Laravel shape. These tests pin both halves:
 * the handler now mirrors message/errors at the top level, and a
 * duplicate registration returns the real field errors.
 */
class RegistrationErrorSurfacingTest extends TestCase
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

        SystemSetting::clearLocalCache();
        Cache::flush();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'fullname' => 'Folorunsho Janet Oluwadamilola',
            'username' => 'Fuwadammy',
            'email' => 'oluwadamilolamatthew111@gmail.com',
            'phone' => '08133576852',
            'password' => 'Pass123@#',
            'transaction_pin' => '1234',
        ], $overrides);
    }

    public function test_duplicate_registration_returns_the_real_field_errors(): void
    {
        User::factory()->create([
            'username' => 'Fuwadammy',
            'email' => 'oluwadamilolamatthew111@gmail.com',
        ]);

        $response = $this->postJson('/register', $this->payload());

        $response->assertStatus(422);
        $response->assertJsonPath('errors.username.0', 'The username has already been taken.');
        $response->assertJsonPath('errors.email.0', 'The email has already been taken.');
        $response->assertJsonPath('message', 'The username has already been taken.');

        // The platform envelope is still there for existing consumers.
        $response->assertJsonPath('error.type', 'validation_error');
        $response->assertJsonPath('error.details.username.0', 'The username has already been taken.');

        $this->assertSame(1, User::where('email', 'oluwadamilolamatthew111@gmail.com')->count());
    }

    public function test_fresh_registration_still_succeeds(): void
    {
        $response = $this->postJson('/register', $this->payload([
            'username' => 'BrandNewUser1',
            'email' => 'brand.new.user@example.com',
        ]));

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $this->assertDatabaseHas('users', ['email' => 'brand.new.user@example.com']);
    }
}

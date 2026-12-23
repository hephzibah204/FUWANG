<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeveloperPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_requires_login(): void
    {
        $this->get('/developer')->assertRedirect('/login');
    }

    public function test_user_can_view_portal_and_create_and_revoke_token(): void
    {
        $user = User::create([
            'fullname' => 'Dev User',
            'username' => 'dev_user_01',
            'email' => 'dev@example.com',
            'password' => Hash::make('Password@123'),
            'api_access_status' => 'approved',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($user)
            ->get('/developer')
            ->assertOk()
            ->assertSee('₦100.00');

        $this->actingAs($user)
            ->get(route('developer.docs'))
            ->assertOk()
            ->assertSee('₦100.00');

        $res = $this->actingAs($user)
            ->postJson(route('developer.tokens.create'), [
                'name' => 'My App',
            ]);

        $res->assertOk()
            ->assertJson(['status' => true])
            ->assertJsonStructure(['token', 'token_id']);

        $this->assertDatabaseCount('api_tokens', 1);

        $tokenId = (int) $res->json('token_id');
        $token = ApiToken::findOrFail($tokenId);
        $this->assertNotNull($token->token_hash);
        $this->assertNull($token->revoked_at);

        $this->actingAs($user)
            ->postJson(route('developer.tokens.revoke', ['id' => $tokenId]))
            ->assertOk()
            ->assertJson(['status' => true]);

        $token->refresh();
        $this->assertNotNull($token->revoked_at);
    }

    public function test_documentation_is_public_but_portal_and_sandbox_require_login(): void
    {
        // Public, no login: docs page, PDF, guide, OpenAPI, Postman.
        $this->get(route('developer.docs'))->assertOk();
        $this->get(route('developer.docs.pdf'))->assertOk();
        $this->get(route('developer.docs.guide'))->assertOk();
        $this->get(route('developer.openapi.v1'))->assertOk();
        $this->get(route('developer.postman.v1'))->assertOk();

        // Still behind auth.
        $this->get(route('developer.portal'))->assertRedirect('/login');
        $this->get(route('developer.sandbox'))->assertRedirect('/login');
    }
}

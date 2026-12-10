<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\FeatureToggle;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\DataVerify\DataVerifyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * P0-30 / ID-H20: a basic BVN payment must never buy premium BVN data.
 * The verification level is validated, the price follows the level, the
 * client defaults to the basic endpoint, and a disabled provider cannot
 * be selected.
 */
class Batch7BvnPremiumGateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private CustomApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        FeatureToggle::updateOrCreate(
            ['feature_name' => 'bvn_verification'],
            ['is_active' => true]
        );

        SystemSetting::set('bvn_basic_price', 100);
        SystemSetting::set('bvn_premium_price', 500);

        $this->user = User::factory()->create();
        AccountBalance::create([
            'user_id' => $this->user->id,
            'email' => $this->user->email,
            'user_balance' => 2000.00,
        ]);

        $this->provider = CustomApi::create([
            'name' => 'Internal Provider Name',
            'provider_identifier' => 'dataverify',
            'service_type' => 'bvn_verification',
            'endpoint' => 'https://dataverify.org/developers/bvn_slip/bvn_premium.php',
            'api_key' => 'test-api-key',
            'headers' => [],
            'status' => true,
            'timeout_seconds' => 10,
            'retry_count' => 0,
        ]);

        Http::fake([
            'https://dataverify.org/*' => Http::response([
                'status' => 'success',
                'message' => 'BVN verified',
                'user_data' => [
                    'bvn' => '22123456789',
                    'firstName' => 'Test',
                    'lastName' => 'User',
                ],
            ], 200),
        ]);
    }

    private function balance(): float
    {
        return (float) AccountBalance::where('user_id', $this->user->id)->first()->user_balance;
    }

    private function verify(array $payload)
    {
        return $this->actingAs($this->user)->postJson(route('services.bvn.verify'), array_merge([
            'mode' => 'standard',
            'number' => '22123456789',
            'api_provider_id' => $this->provider->id,
        ], $payload));
    }

    public function test_basic_request_hits_basic_endpoint_and_pays_basic_price(): void
    {
        $response = $this->verify(['verification_type' => 'basic']);

        $response->assertOk()->assertJson(['status' => true]);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_standard.php')
            && !str_contains($request->url(), 'bvn_premium'));
        $this->assertSame(1900.00, $this->balance());
    }

    public function test_absent_type_defaults_to_basic_endpoint_and_basic_price(): void
    {
        $response = $this->verify([]);

        $response->assertOk()->assertJson(['status' => true]);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_standard.php')
            && !str_contains($request->url(), 'bvn_premium'));
        $this->assertSame(1900.00, $this->balance());
    }

    public function test_premium_request_hits_premium_endpoint_and_pays_premium_price(): void
    {
        $response = $this->verify(['verification_type' => 'premium']);

        $response->assertOk()->assertJson(['status' => true]);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_premium.php'));
        $this->assertSame(1500.00, $this->balance());
    }

    public function test_uppercase_premium_is_priced_as_premium_not_basic(): void
    {
        $response = $this->verify(['verification_type' => 'Premium']);

        $response->assertOk()->assertJson(['status' => true]);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_premium.php'));
        $this->assertSame(1500.00, $this->balance());
    }

    public function test_invalid_type_is_rejected_without_charge_or_provider_call(): void
    {
        $response = $this->verify(['verification_type' => 'gold']);

        $response->assertStatus(422)->assertJsonValidationErrors('verification_type');
        Http::assertNothingSent();
        $this->assertSame(2000.00, $this->balance());
    }

    public function test_disabled_provider_is_refused_without_charge_or_provider_call(): void
    {
        $this->provider->update(['status' => false]);

        $response = $this->verify(['verification_type' => 'basic']);

        $response->assertStatus(503)->assertJson(['status' => false]);
        $this->assertStringNotContainsString('Internal Provider Name', (string) $response->json('message'));
        Http::assertNothingSent();
        $this->assertSame(2000.00, $this->balance());
    }

    public function test_basic_request_on_legacy_route_does_not_hit_premium_endpoint(): void
    {
        $this->provider->delete();
        ApiCenter::create([
            'dataverify_api_key' => 'test-api-key',
            'dataverify_endpoint_bvn' => 'https://dataverify.org/developers/bvn_slip/bvn_premium.php',
        ]);

        $response = $this->actingAs($this->user)->postJson(route('services.bvn.verify'), [
            'mode' => 'standard',
            'number' => '22123456789',
            'verification_type' => 'basic',
        ]);

        $response->assertOk()->assertJson(['status' => true]);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_standard.php')
            && !str_contains($request->url(), 'bvn_premium'));
        $this->assertSame(1900.00, $this->balance());
    }

    public function test_client_defaults_to_basic_endpoint_for_absent_or_invalid_type(): void
    {
        $client = new DataVerifyClient($this->provider);

        $this->assertTrue($client->verifyBvn('22123456789')['ok']);
        $this->assertTrue($client->verifyBvn('22123456789', '')['ok']);
        $this->assertTrue($client->verifyBvn('22123456789', 'gold')['ok']);
        $this->assertTrue($client->verifyBvn('22123456789', 'basic')['ok']);

        Http::assertSentCount(4);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_standard.php'));
        // No request in this test may have touched the premium endpoint.
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('bvn_premium', $request->url());
        }
    }

    public function test_client_serves_premium_endpoint_only_for_explicit_premium(): void
    {
        $client = new DataVerifyClient($this->provider);

        $this->assertTrue($client->verifyBvn('22123456789', 'premium')['ok']);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'bvn_premium.php'));
    }
}

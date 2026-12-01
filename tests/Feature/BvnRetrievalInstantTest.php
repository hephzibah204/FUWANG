<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\BvnRetrievalRequest;
use App\Models\FeatureToggle;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Instant BVN Retrieval (DataVerify endpoint launched 2026-12-01).
 *
 * The instant flow is the default (SystemSetting bvn_retrieval_mode
 * != "async"): one synchronous call returns the BVN in seconds,
 * a miss refunds the wallet in the same request, and a rare
 * "pending" answer leaves a request that the poller settles through
 * the instant status endpoint (IBVN-prefixed transaction ids).
 */
class BvnRetrievalInstantTest extends TestCase
{
    use RefreshDatabase;

    private const INSTANT_URL = 'https://dataverify.org/api/developers/bvn_retrieval_instant.php';
    private const INSTANT_STATUS_URL = 'https://dataverify.org/api/developers/bvn_retrieval_instant_status.php';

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

        FeatureToggle::updateOrCreate(
            ['feature_name' => 'bvn_verification'],
            ['is_active' => true]
        );

        ApiCenter::create([
            'dataverify_api_key' => 'test-api-key',
            'dataverify_endpoint_bvn_retrieval' => 'https://dataverify.org/api/developers/bvn_retrieval.php',
            'dataverify_endpoint_bvn_retrieval_status' => 'https://dataverify.org/api/developers/bvn_retrieval_status.php',
        ]);

        SystemSetting::set('bvn_retrieval_price', 800);
        SystemSetting::set('bvn_retrieval_mode', 'instant');
    }

    private function fundedUser(float $balance = 2000.00): User
    {
        $user = User::factory()->create();
        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $balance,
        ]);

        return $user;
    }

    private function balanceOf(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->first()->user_balance;
    }

    private function instantFoundResponse(): array
    {
        return [
            'transaction_id' => 'IBVN0ECA3DB88D6F0928A5050EC2',
            'phone' => '08012345678',
            'name' => 'OKON',
            'price' => 550,
            'status' => true,
            'request_status' => 'completed',
            'message' => 'BVN found.',
            'charged' => true,
            'user_data' => [
                'bvn' => '22114455667',
                'first_name' => 'MUSA',
                'middle_name' => 'BABATUNDE',
                'last_name' => 'OKON',
                'gender' => 'MALE',
                'dob' => '15-05-1990',
                'phone' => '08012345678',
                'enrollment_bank' => 'Test Bank',
            ],
            'balance' => 4450,
        ];
    }

    public function test_instant_retrieval_returns_the_bvn_immediately(): void
    {
        $user = $this->fundedUser();

        Http::fake([
            self::INSTANT_URL => Http::response($this->instantFoundResponse(), 200),
        ]);

        $response = $this->actingAs($user)->post(route('services.bvn.retrieve'), [
            'phone' => '08012345678',
            'full_name' => 'Musa Babatunde Okon',
            'dob' => '15-05-1990',
        ]);

        $response->assertRedirect(route('services.bvn'));
        $response->assertSessionHas('status', 'BVN successfully retrieved: 22114455667! It has also been saved to your vault.');

        $this->assertEquals(1200.00, $this->balanceOf($user));

        $this->assertDatabaseHas('bvn_retrieval_requests', [
            'user_id' => $user->id,
            'phone_number' => '08012345678',
            'provider_transaction_id' => 'IBVN0ECA3DB88D6F0928A5050EC2',
            'status' => 'completed',
            'retrieved_bvn' => '22114455667',
            'amount' => 800.00,
        ]);

        $this->assertDatabaseHas('verification_results', [
            'user_id' => $user->id,
            'service_type' => 'bvn_retrieval',
            'identifier' => '22114455667',
            'status' => 'success',
        ]);
    }

    public function test_instant_not_found_refunds_and_records_the_refund(): void
    {
        $user = $this->fundedUser();

        Http::fake([
            self::INSTANT_URL => Http::response([
                'transaction_id' => 'IBVN844E25B77DC8640DACBA1940',
                'status' => false,
                'request_status' => 'failed',
                'charged' => false,
                'refunded' => true,
                'message' => 'No BVN is linked to this phone number and name. You have not been charged.',
            ], 200),
        ]);

        $response = $this->actingAs($user)->post(route('services.bvn.retrieve'), [
            'phone' => '08099999999',
            'full_name' => 'Unknown Person',
        ]);

        $response->assertSessionHasErrors('bvn_retrieval');

        // Wallet fully restored by the PaidActionService refund.
        $this->assertEquals(2000.00, $this->balanceOf($user));

        $this->assertDatabaseHas('bvn_retrieval_requests', [
            'user_id' => $user->id,
            'phone_number' => '08099999999',
            'status' => 'refunded',
            'failure_reason' => 'No BVN is linked to this phone number and name. You have not been charged.',
        ]);
    }

    public function test_instant_pending_is_settled_by_the_poller_via_the_instant_status_endpoint(): void
    {
        $user = $this->fundedUser();

        Http::fake([
            self::INSTANT_URL => Http::response([
                'transaction_id' => 'IBVNPENDING1234567890ABCDEF',
                'status' => true,
                'request_status' => 'pending',
                'message' => 'Search still finishing.',
            ], 200),
        ]);

        $response = $this->actingAs($user)->post(route('services.bvn.retrieve'), [
            'phone' => '08012345678',
            'full_name' => 'Musa Babatunde Okon',
        ]);

        $response->assertRedirect(route('services.bvn'));
        $this->assertEquals(1200.00, $this->balanceOf($user));

        $request = BvnRetrievalRequest::where('user_id', $user->id)->first();
        $this->assertNotNull($request);
        $this->assertEquals('pending', $request->status);
        $this->assertEquals('IBVNPENDING1234567890ABCDEF', $request->provider_transaction_id);

        // The poller must ask the INSTANT status endpoint for an
        // IBVN id. The legacy status endpoint is deliberately left
        // unstubbed: calling it would throw inside the poller and
        // leave the request pending, failing the assertions below.
        Http::fake([
            self::INSTANT_STATUS_URL => Http::response($this->instantFoundResponse(), 200),
        ]);

        $this->artisan('bvn:poll-retrievals')->assertSuccessful();

        $request->refresh();
        $this->assertEquals('completed', $request->status);
        $this->assertEquals('22114455667', $request->retrieved_bvn);
    }

    public function test_instant_provider_error_refunds_without_leaving_a_request(): void
    {
        $user = $this->fundedUser();

        Http::fake([
            self::INSTANT_URL => Http::response([
                'status' => false,
                'message' => 'Temporarily unavailable',
            ], 503),
        ]);

        $response = $this->actingAs($user)->post(route('services.bvn.retrieve'), [
            'phone' => '08012345678',
            'full_name' => 'Musa Babatunde Okon',
        ]);

        $response->assertSessionHasErrors('bvn_retrieval');
        $this->assertEquals(2000.00, $this->balanceOf($user));
        $this->assertDatabaseMissing('bvn_retrieval_requests', [
            'phone_number' => '08012345678',
        ]);
    }

    public function test_async_mode_still_uses_the_queued_endpoint(): void
    {
        SystemSetting::set('bvn_retrieval_mode', 'async');
        $user = $this->fundedUser();

        Http::fake([
            'https://dataverify.org/api/developers/bvn_retrieval.php' => Http::response([
                'status' => 'success',
                'transaction_id' => 'BVNR3F9A1C27D84E6B5F0A9C2D1E',
                'message' => 'BVN Retrieval request received and queued.',
            ], 200),
        ]);

        $response = $this->actingAs($user)->post(route('services.bvn.retrieve'), [
            'phone' => '08012345678',
            'full_name' => 'Musa Babatunde Okon',
        ]);

        $response->assertRedirect(route('services.bvn'));
        $this->assertEquals(1200.00, $this->balanceOf($user));
        $this->assertDatabaseHas('bvn_retrieval_requests', [
            'user_id' => $user->id,
            'provider_transaction_id' => 'BVNR3F9A1C27D84E6B5F0A9C2D1E',
            'status' => 'pending',
        ]);
    }

    public function test_check_status_on_an_instant_pending_request_uses_the_instant_status_endpoint(): void
    {
        $user = $this->fundedUser(1000.00);

        $request = BvnRetrievalRequest::create([
            'user_id' => $user->id,
            'phone_number' => '08012345678',
            'full_name' => 'Musa Babatunde Okon',
            'transaction_id' => 'BVNRET-TEST-INSTANT-001',
            'provider_transaction_id' => 'IBVN0ECA3DB88D6F0928A5050EC2',
            'provider' => 'dataverify',
            'amount' => 800.00,
            'status' => 'pending',
        ]);

        Http::fake([
            self::INSTANT_STATUS_URL => Http::response($this->instantFoundResponse(), 200),
        ]);

        $response = $this->actingAs($user)->post(route('services.bvn.retrieve.check', $request->id));

        $response->assertRedirect(route('services.bvn'));
        $request->refresh();
        $this->assertEquals('completed', $request->status);
        $this->assertEquals('22114455667', $request->retrieved_bvn);

        $this->assertDatabaseHas('verification_results', [
            'user_id' => $user->id,
            'service_type' => 'bvn_retrieval',
            'identifier' => '22114455667',
            'status' => 'success',
        ]);
    }
}

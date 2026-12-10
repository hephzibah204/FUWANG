<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\ApiToken;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Vuvaa\VuvaaCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * P0-06: the provider login, wallet and history endpoints must not exist on
 * the customer API, result-returning endpoints must charge the token
 * owner's wallet, and requery must only serve the caller's own records.
 */
class Batch7VuvaaApiChargeTest extends TestCase
{
    use RefreshDatabase;

    private const CRYPTO_KEY = 'FD!-F=15B46BAD21';
    private const CRYPTO_IV = '0123456789012345';

    private int $userSeq = 0;

    /** @return array{0: User, 1: string} user and bearer token */
    private function makeApiUser(float $balance): array
    {
        $this->userSeq++;
        $user = User::create([
            'fullname' => 'Api User ' . $this->userSeq,
            'email' => 'api' . $this->userSeq . '@example.com',
            'password' => Hash::make('Password@123'),
            'kyc_tier' => 2,
            'api_access_status' => 'approved',
        ]);

        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $balance,
        ]);

        $plain = 'plain-token-batch7-' . $this->userSeq;
        ApiToken::create([
            'user_id' => $user->id,
            'name' => 'test',
            'token_hash' => hash('sha256', $plain),
            'last_four' => substr($plain, -4),
            'abilities' => ['*'],
            'rate_limit_per_minute' => 60,
        ]);

        return [$user, 'nx_' . $plain];
    }

    private function makeProvider(): void
    {
        CustomApi::create([
            'name' => 'Provider',
            'provider_identifier' => 'vuvaa',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://premiere.vuvaa.com/live/NIN_Validation_LIVE',
            'headers' => [],
            'config' => [
                'username' => 'testLiveUser',
                'password' => 'testLivePass',
                'encryption_key' => self::CRYPTO_KEY,
                'encryption_iv' => self::CRYPTO_IV,
            ],
            'status' => true,
            'priority' => 1,
        ]);
    }

    private function fakeProvider(array $verifyPayload, array $requeryPayload = ['code' => '00', 'fname' => 'Ada']): void
    {
        $crypto = new VuvaaCrypto(self::CRYPTO_KEY, self::CRYPTO_IV);
        $loginB64 = $crypto->encryptToBase64(['code' => '00', 'accessToken' => 'provider-secret-token']);
        $verifyB64 = $crypto->encryptToBase64($verifyPayload);
        $requeryB64 = $crypto->encryptToBase64($requeryPayload);

        Http::fake(function ($request) use ($loginB64, $verifyB64, $requeryB64) {
            $url = (string) $request->url();
            if (str_ends_with($url, '/login')) {
                return Http::response(['payload' => $loginB64], 200);
            }
            if (str_ends_with($url, '/verify_nin')) {
                return Http::response(['payload' => $verifyB64], 200);
            }
            if (str_ends_with($url, '/requery')) {
                return Http::response(['payload' => $requeryB64], 200);
            }
            return Http::response(['message' => 'not found'], 404);
        });
    }

    private function balanceOf(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->value('user_balance');
    }

    public function test_login_wallet_and_history_routes_are_gone(): void
    {
        [, $token] = $this->makeApiUser(5000);
        $this->makeProvider();
        $this->fakeProvider(['code' => '00']);

        foreach (['login', 'wallet', 'transaction_history'] as $endpoint) {
            $res = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->postJson('/api/v1/vuvaa/' . $endpoint, []);

            $res->assertNotFound();
            $this->assertStringNotContainsString('provider-secret-token', $res->getContent());
            $this->assertStringNotContainsString('access_token', $res->getContent());
        }

        // Nothing was charged and the provider was never called.
        Http::assertNothingSent();
    }

    public function test_unauthenticated_result_call_is_refused(): void
    {
        $this->makeProvider();
        $this->fakeProvider(['code' => '00', 'fname' => 'Ada']);

        $this->postJson('/api/v1/vuvaa/verify_nin', ['nin' => '74756011111'])
            ->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_verify_nin_debits_wallet_at_server_side_price(): void
    {
        SystemSetting::set('developer_api_nin_price', '150');
        [$user, $token] = $this->makeApiUser(5000);
        $this->makeProvider();
        $this->fakeProvider([
            'code' => '00',
            'reference_id' => 'R1',
            'fname' => 'Ada',
            'nin' => '74756011111',
            'data' => ['validation_units' => 999],
        ]);

        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/vuvaa/verify_nin', [
                'nin' => '74756011111',
                'reference_id' => 'R1',
                // A caller-supplied price must be ignored.
                'price' => 0,
                'amount' => 0,
            ]);

        $res->assertOk()->assertJson(['status' => true])->assertJsonStructure(['data']);
        $this->assertEqualsWithDelta(4850.0, $this->balanceOf($user), 0.001);
        // Provider balance internals never reach the customer.
        $this->assertStringNotContainsString('wallet_units', $res->getContent());
        $this->assertStringNotContainsString('validation_units', $res->getContent());
        $this->assertStringNotContainsString('999', $res->getContent());
    }

    public function test_insufficient_balance_refuses_with_no_result_and_no_charge(): void
    {
        [$user, $token] = $this->makeApiUser(50);
        $this->makeProvider();
        $this->fakeProvider(['code' => '00', 'fname' => 'Ada', 'nin' => '74756011111']);

        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/vuvaa/verify_nin', ['nin' => '74756011111']);

        $res->assertStatus(402)->assertJson(['status' => false]);
        $res->assertJsonMissing(['data']);
        $this->assertStringNotContainsString('Ada', $res->getContent());
        $this->assertEqualsWithDelta(50.0, $this->balanceOf($user), 0.001);
        $this->assertDatabaseCount('verification_results', 0);
        Http::assertNothingSent();
    }

    public function test_provider_failure_refunds_the_debit(): void
    {
        [$user, $token] = $this->makeApiUser(5000);
        $this->makeProvider();
        $this->fakeProvider(['code' => '99', 'message' => 'VUVAA wallet units exhausted']);

        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/vuvaa/verify_nin', ['nin' => '74756011111']);

        $res->assertStatus(502)->assertJson(['status' => false]);
        $res->assertJsonMissing(['data']);
        $this->assertStringNotContainsStringIgnoringCase('vuvaa', $res->getContent());
        $this->assertEqualsWithDelta(5000.0, $this->balanceOf($user), 0.001);
    }

    public function test_requery_of_another_users_record_is_denied_with_no_data(): void
    {
        [$owner] = $this->makeApiUser(5000);
        [, $callerToken] = $this->makeApiUser(5000);
        $this->makeProvider();
        $this->fakeProvider(['code' => '00'], ['code' => '00', 'fname' => 'Ada', 'nin' => '74756011111']);

        VerificationResult::create([
            'user_id' => $owner->id,
            'service_type' => 'vuvaa_verify_nin',
            'identifier' => '74756011111',
            'provider_name' => 'Provider',
            'response_data' => ['reference_id' => 'REF-OTHER-1', 'fname' => 'Ada'],
            'status' => 'success',
            'reference_id' => 'REF-OTHER-1',
        ]);

        $res = $this->withHeader('Authorization', 'Bearer ' . $callerToken)
            ->postJson('/api/v1/vuvaa/requery', ['reference_id' => 'REF-OTHER-1']);

        $res->assertNotFound()->assertJson(['status' => false]);
        $res->assertJsonMissing(['data']);
        $this->assertStringNotContainsString('Ada', $res->getContent());
        // The provider is not even asked.
        Http::assertNothingSent();
    }

    public function test_requery_of_own_record_succeeds_without_charge(): void
    {
        [$user, $token] = $this->makeApiUser(5000);
        $this->makeProvider();
        $this->fakeProvider(['code' => '00'], ['code' => '00', 'fname' => 'Ada', 'nin' => '74756011111']);

        VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'vuvaa_verify_nin',
            'identifier' => '74756011111',
            'provider_name' => 'Provider',
            'response_data' => ['reference_id' => 'REF-OWN-1', 'fname' => 'Ada'],
            'status' => 'success',
            'reference_id' => 'REF-OWN-1',
        ]);

        $res = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/vuvaa/requery', ['reference_id' => 'REF-OWN-1']);

        $res->assertOk()->assertJson(['status' => true])->assertJsonStructure(['data']);
        // The original verification was already paid for.
        $this->assertEqualsWithDelta(5000.0, $this->balanceOf($user), 0.001);
    }
}

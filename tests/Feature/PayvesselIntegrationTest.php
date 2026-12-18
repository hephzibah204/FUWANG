<?php

namespace Tests\Feature;

use App\Models\ApiCenter;
use App\Models\BankDetail;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\VirtualAccounts\Providers\PayvesselVirtualAccountProvider;
use App\Support\PayvesselVirtualAccountPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * PayVessel approval 2026-12-18: verified NIN/BVN in the virtual
 * account payload; webhook sender IP 3.255.23.38 whitelisted.
 */
class PayvesselIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'fullname' => 'Test User',
            'username' => 'pvuser',
            'email' => 'pv@example.com',
            'password' => 'password',
            'number' => '08012345678',
        ]);
    }

    private function seedApiCenter(): void
    {
        ApiCenter::create([
            'payvessel_api_key' => 'pv_key',
            'payvessel_secret_key' => 'pv_secret',
            'payvessel_endpoint' => 'https://payvessel.test/reserve',
            'payvessel_businessid' => 'pv_business',
        ]);
    }

    private function seedVerified(User $user, string $type, string $value): void
    {
        VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => $type.'_verification',
            'identifier' => $value,
            'provider_name' => 'Test',
            'response_data' => [$type => $value],
            'status' => 'success',
            'reference_id' => strtoupper($type).'-TESTREF',
        ]);
    }

    public function test_payload_includes_verified_bvn_and_static_fields(): void
    {
        $user = $this->makeUser();
        $this->seedVerified($user, 'bvn', '22209291663');
        $this->seedVerified($user, 'nin', '12345678901');

        $payload = PayvesselVirtualAccountPayload::build($user, 'pv_business');

        $this->assertSame('22209291663', $payload['bvn']);
        $this->assertArrayNotHasKey('nin', $payload);
        $this->assertSame(['120001'], $payload['bankcode']);
        $this->assertSame('STATIC', $payload['account_type']);
        $this->assertSame('pv_business', $payload['businessid']);
        $this->assertSame('+2348012345678', $payload['phoneNumber']);
    }

    public function test_payload_falls_back_to_verified_nin(): void
    {
        $user = $this->makeUser();
        $this->seedVerified($user, 'nin', '12345678901');

        $payload = PayvesselVirtualAccountPayload::build($user, null);

        $this->assertSame('12345678901', $payload['nin']);
        $this->assertArrayNotHasKey('bvn', $payload);
    }

    public function test_unverified_user_gets_no_account_request(): void
    {
        $this->seedApiCenter();
        $user = $this->makeUser();
        Http::fake();

        $result = (new PayvesselVirtualAccountProvider())->create($user);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('identity verification', $result->message);
        Http::assertNothingSent();
    }

    public function test_create_sends_identity_and_secret_header(): void
    {
        $this->seedApiCenter();
        $user = $this->makeUser();
        $this->seedVerified($user, 'bvn', '22209291663');
        Http::fake([
            'https://payvessel.test/reserve' => Http::response([
                'data' => ['accountNumber' => '9000000001', 'accountName' => 'Test User', 'bankName' => '9PSB'],
            ], 200),
        ]);

        $result = (new PayvesselVirtualAccountProvider())->create($user);

        $this->assertTrue($result->ok);
        Http::assertSent(function ($request) {
            return $request->header('api-key')[0] === 'pv_key'
                && $request->header('api-secret')[0] === 'pv_secret'
                && $request['bvn'] === '22209291663'
                && $request['bankcode'] === ['120001']
                && $request['account_type'] === 'STATIC'
                && $request['businessid'] === 'pv_business';
        });
    }

    public function test_webhook_rejects_non_whitelisted_ip_even_with_valid_signature(): void
    {
        $this->seedApiCenter();
        config(['services.payvessel.webhook_ips' => '3.255.23.38']);
        $payload = ['event' => 'transfer.success', 'transaction' => ['reference' => 'PV-IP-1', 'amount' => 100]];
        $signature = hash_hmac('sha512', json_encode($payload), 'pv_secret');

        $response = $this->call('POST', '/webhooks/payvessel', [], [], [], [
                'REMOTE_ADDR' => '203.0.113.9',
                'HTTP_PAYVESSEL_HTTP_SIGNATURE' => $signature,
                'CONTENT_TYPE' => 'application/json',
            ], json_encode($payload));

        $response->assertStatus(403);
    }

    public function test_webhook_accepts_whitelisted_payvessel_ip(): void
    {
        $this->seedApiCenter();
        $user = $this->makeUser();
        BankDetail::create(['email' => $user->email, 'psb9' => '9988776655', 'account_name' => 'Test User']);
        config(['services.payvessel.webhook_ips' => '3.255.23.38']);
        $payload = [
            'event' => 'transfer.success',
            'transaction' => ['id' => 'PV-IP-TX', 'reference' => 'PV-IP-2', 'amount' => 5000],
            'order' => ['settlement_amount' => 5000, 'currency' => 'NGN', 'bank_account' => '9988776655'],
            'customer' => ['email' => $user->email, 'name' => 'Test User'],
        ];
        $signature = hash_hmac('sha512', json_encode($payload), 'pv_secret');

        $response = $this->call('POST', '/webhooks/payvessel', [], [], [], [
                'REMOTE_ADDR' => '3.255.23.38',
                'HTTP_PAYVESSEL_HTTP_SIGNATURE' => $signature,
                'CONTENT_TYPE' => 'application/json',
            ], json_encode($payload));

        $response->assertStatus(200);
        $response->assertJson(['message' => 'Accepted']);
    }

    public function test_default_webhook_whitelist_includes_approved_ip(): void
    {
        $this->assertContains('3.255.23.38', PayvesselVirtualAccountPayload::webhookIps());
    }
}

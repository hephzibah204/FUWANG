<?php

namespace Tests\Feature;

use App\Models\CustomApi;
use App\Models\NinAuthWebhookEvent;
use App\Models\SystemSetting;
use App\Services\NinAuth\NinAuthClient;
use App\Services\Verification\SmartSwitcherService;
use App\Support\NetworkBandResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * NINAuth (Band 1, replacing Vuvaa): plain client-id/client-secret headers, no RSA,
 * base_url defaults to the official host, ENT client ID doubles as enterprise ID, secret admin-entered only.
 * A success flag without biographic evidence is never a result.
 */
class NinAuthProviderTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://ninauth.example.test';
    private const ENTERPRISE = '11111111-2222-3333-4444-555555555555';
    private const NIN = '12345678901';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
        SystemSetting::set('ninauth_base_url', '', 'integrations');
    }

    private function provider(bool $status = true): CustomApi
    {
        return CustomApi::create([
            'name' => 'NINAuth',
            'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
            'endpoint' => self::BASE,
            'config' => [
                'base_url' => self::BASE,
                'client_id' => 'ENT-TEST',
                'client_secret' => 'test-secret',
                'enterprise_id' => self::ENTERPRISE,
                'request_reason' => 'identity_verification',
            ],
            'status' => $status,
            'priority' => 7,
            'timeout_seconds' => 10,
        ]);
    }

    private function biographic(array $overrides = []): array
    {
        return [
            'status' => 'success',
            'message' => 'Verification successful',
            'data' => [
                'verificationId' => 'ver-123',
                'biographicData' => array_merge([
                    'nin' => self::NIN,
                    'firstName' => 'Ada',
                    'lastName' => 'Bello',
                    'middleName' => 'Chiamaka',
                    'phoneNumber' => '08030000000',
                    'dateOfBirth' => '1990-01-02',
                    'gender' => 'female',
                    'address' => '1 Test Street',
                    'state' => 'Lagos',
                ], $overrides),
            ],
        ];
    }

    #[Test]
    public function unconfigured_provider_is_never_a_candidate(): void
    {
        $provider = CustomApi::create([
            'name' => 'NINAuth',
            'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
            'endpoint' => '',
            'config' => [],
            'status' => true,
            'priority' => 7,
        ]);

        $this->assertFalse(NinAuthClient::isConfigured($provider));

        $candidates = app(SmartSwitcherService::class)->getCandidateProviders('nin');
        $this->assertFalse($candidates->contains('id', $provider->id));

        // Explicit selection is refused too, before any HTTP call.
        Http::fake();
        $result = app(SmartSwitcherService::class)->verifyNin(
            Request::create('/', 'POST', ['number' => self::NIN, 'api_provider_id' => $provider->id]),
            'nin',
            $provider
        );
        $this->assertFalse($result['status']);
        Http::assertNothingSent();
    }

    #[Test]
    public function raw_nin_sends_plain_headers_and_maps_biographic_data(): void
    {
        Http::fake([
            self::BASE . '/api/v1/integration/enterprise/raw-nin/verify/' . self::ENTERPRISE => Http::response($this->biographic()),
        ]);

        $result = (new NinAuthClient($this->provider()))->verifyRawNin(self::NIN);

        $this->assertTrue($result['ok']);
        $this->assertSame('Ada', $result['data']['firstname']);
        $this->assertSame('Bello', $result['data']['surname']);
        $this->assertSame(self::NIN, $result['data']['nin']);
        $this->assertSame('08030000000', $result['data']['telephoneno']);
        $this->assertSame('1990-01-02', $result['data']['birthdate']);
        $this->assertSame('FEMALE', $result['data']['gender']);
        $this->assertSame('ver-123', $result['data']['reference_id']);
        $this->assertArrayNotHasKey('client_secret', $result['data']);

        Http::assertSent(function (HttpRequest $request) {
            return $request->header('client-id') === ['ENT-TEST']
                && $request->header('client-secret') === ['test-secret']
                && $request['nin'] === self::NIN
                && $request['requestReason'] === 'identity_verification';
        });
    }

    #[Test]
    public function phone_and_sharecode_endpoints_map_the_same_shape(): void
    {
        Http::fake([
            '*/api/v1/integration/enterprise/phonenumbers/verify/*' => Http::response($this->biographic()),
            '*/api/v1/integration/enterprise/sharecode/verify/*' => Http::response($this->biographic()),
        ]);

        $client = new NinAuthClient($this->provider());
        $phone = $client->verifyPhoneNumber('08030000000');
        $share = $client->verifyShareCode('share1', 'kyc');

        $this->assertTrue($phone['ok']);
        $this->assertTrue($share['ok']);
        $this->assertSame('Ada', $share['data']['firstname']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'phonenumbers') && $r['phoneNumber'] === '08030000000');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'sharecode') && $r['shareCode'] === 'SHARE1' && $r['requestReason'] === 'kyc');
    }

    #[Test]
    public function success_without_biographic_evidence_is_not_a_result(): void
    {
        Http::fake([
            '*/api/v1/integration/enterprise/raw-nin/verify/*' => Http::response(['status' => 'success', 'message' => 'Verified', 'data' => ['nin' => self::NIN]]),
        ]);

        $result = (new NinAuthClient($this->provider()))->verifyRawNin(self::NIN);

        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('Verified', $result['message']);
    }

    #[Test]
    public function another_persons_record_is_not_evidence_for_the_requested_nin(): void
    {
        Http::fake([
            '*/api/v1/integration/enterprise/raw-nin/verify/*' => Http::response($this->biographic(['nin' => '10987654321'])),
        ]);

        $result = (new NinAuthClient($this->provider()))->verifyRawNin(self::NIN);

        $this->assertFalse($result['ok']);
    }

    #[Test]
    public function in_person_create_acknowledgement_alone_is_not_success_report_decides(): void
    {
        Http::fake([
            '*/api/v1/integration/enterprise/in-person/session/verification-report' => Http::response($this->biographic()),
            '*/api/v1/integration/enterprise/in-person/create/*' => Http::response([
                'status' => 'pending',
                'message' => 'Verification created',
                'data' => ['verificationId' => 'ver-9'],
            ]),
        ]);

        $result = (new NinAuthClient($this->provider()))->verifyInPerson(self::NIN, base64_encode('selfie'));

        $this->assertTrue($result['ok']);
        $this->assertSame('Ada', $result['data']['firstname']);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->url(), 'in-person/session/verification-report') && $r['enterpriseId'] === self::ENTERPRISE && $r['sessionId'] === 'ver-9');
    }

    #[Test]
    public function in_person_pending_report_stays_a_failure_for_failover(): void
    {
        Http::fake([
            '*/api/v1/integration/enterprise/in-person/session/verification-report' => Http::response([
                'status' => 'pending', 'message' => 'Still processing', 'data' => [],
            ]),
            '*/api/v1/integration/enterprise/in-person/create/*' => Http::response([
                'status' => 'pending', 'data' => ['verificationId' => 'ver-9'],
            ]),
        ]);

        $result = (new NinAuthClient($this->provider()))->verifyInPerson(self::NIN, base64_encode('selfie'));

        $this->assertFalse($result['ok']);
    }

    #[Test]
    public function qr_reasons_pii_and_health_endpoints_are_called(): void
    {
        Http::fake([
            '*/api/v1/health' => Http::response(['status' => 'success', 'data' => ['up' => true]]),
            '*/api/v1/integration/enterprise/request-reasons' => Http::response(['status' => 'success', 'data' => [['code' => 'identity_verification']]]),
            '*/api/v1/integration/enterprise/pii-fields' => Http::response(['status' => 'success', 'data' => ['nin', 'firstName']]),
            '*/api/v1/integration/enterprise/online/session/regenerate/sess-1' => Http::response(['status' => 'success', 'data' => ['sessionId' => 'sess-2']]),
            '*/api/v1/integration/enterprise/online/session/verification-report' => Http::response($this->biographic()),
            '*/api/v1/integration/enterprise/online/session/create' => Http::response(['status' => 'success', 'data' => ['sessionId' => 'sess-1', 'qrCode' => 'qr-data']]),
            '*/api/v1/integration/enterprise/online/static-qr/generate' => Http::response(['status' => 'success', 'data' => ['qrCode' => 'static-qr-data']]),
        ]);

        $client = new NinAuthClient($this->provider());
        $this->assertTrue($client->health()['ok']);
        $this->assertTrue($client->requestReasons()['ok']);
        $this->assertTrue($client->piiFields()['ok']);
        $this->assertTrue($client->createOnlineQrSession()['ok']);
        $this->assertTrue($client->regenerateOnlineQrSession('sess-1')['ok']);
        $this->assertTrue($client->onlineQrReport('sess-1')['ok']);
        $this->assertTrue($client->staticQr()['ok']);
        Http::assertSentCount(7);
    }

    #[Test]
    public function smart_switcher_serves_nin_phone_share_code_and_selfie_modes(): void
    {
        $provider = $this->provider();
        Http::fake([
            '*/api/v1/integration/enterprise/raw-nin/verify/*' => Http::response($this->biographic()),
            '*/api/v1/integration/enterprise/phonenumbers/verify/*' => Http::response($this->biographic()),
            '*/api/v1/integration/enterprise/sharecode/verify/*' => Http::response($this->biographic()),
            '*/api/v1/integration/enterprise/in-person/create/*' => Http::response($this->biographic()),
        ]);

        $switcher = app(SmartSwitcherService::class);

        $nin = $switcher->verifyNin(Request::create('/', 'POST', ['number' => self::NIN]), 'nin', $provider);
        $this->assertTrue($nin['status'], json_encode($nin));
        $this->assertSame('Ada', $nin['data']['firstname']);

        $phone = $switcher->verifyNin(Request::create('/', 'POST', ['number' => '08030000000']), 'phone', $provider);
        $this->assertTrue($phone['status'], json_encode($phone));

        $share = $switcher->verifyNin(Request::create('/', 'POST', ['share_code' => 'SHARE1']), 'share_code', $provider);
        $this->assertTrue($share['status'], json_encode($share));

        $selfie = $switcher->verifyNin(
            Request::create('/', 'POST', ['number' => self::NIN]),
            'selfie',
            $provider,
            ['stored_selfie_base64' => base64_encode('selfie')]
        );
        $this->assertTrue($selfie['status'], json_encode($selfie));
    }

    #[Test]
    public function terminal_not_found_halts_and_auth_failure_is_technical(): void
    {
        $provider = $this->provider();

        Http::fake([
            '*/api/v1/integration/enterprise/raw-nin/verify/*' => Http::response(
                ['status' => 'failed', 'message' => 'NIN not found'],
                404
            ),
        ]);
        $result = app(SmartSwitcherService::class)->verifyNin(
            Request::create('/', 'POST', ['number' => self::NIN, 'api_provider_id' => $provider->id]),
            'nin',
            $provider
        );
        $this->assertFalse($result['status']);
        $this->assertTrue($result['terminal'] ?? false);
        $this->assertSame('NIN not found', $result['message']);

        $class = SmartSwitcherService::classifyProviderError('Unauthorized', 401);
        $this->assertTrue($class['technical']);
        $this->assertFalse($class['terminal']);
    }

    #[Test]
    public function band_label_is_band_1_and_supplier_name_is_masked(): void
    {
        $provider = $this->provider();
        $provider->priority = 1;
        $this->assertSame('Band 1', NetworkBandResolver::resolve($provider));
        $this->assertSame('Band 1', NetworkBandResolver::resolve('NINAuth'));
        $this->assertSame('Band 1', NetworkBandResolver::resolve('VUVAA')); // old records keep their label

        $safe = app(SmartSwitcherService::class)->customerSafeMessage('NINAuth client-secret rejected');
        $this->assertStringNotContainsStringIgnoringCase('ninauth', $safe);
    }

    #[Test]
    public function admin_settings_save_enables_row_and_blank_secret_keeps_existing(): void
    {
        $provider = CustomApi::create([
            'name' => 'NINAuth',
            'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
            'endpoint' => '',
            'config' => [],
            'status' => false,
            'priority' => 7,
        ]);

        $controller = app(\App\Http\Controllers\Admin\SettingsController::class);
        $controller->updateApiKeys(Request::create('/', 'POST', [
            'ninauth_base_url' => self::BASE,
            'ninauth_client_id' => 'ENT-TEST',
            'ninauth_client_secret' => 'test-secret',
            'ninauth_enterprise_id' => self::ENTERPRISE,
            'ninauth_request_reason' => 'identity_verification',
        ]));

        $provider->refresh();
        $this->assertTrue((bool) $provider->status);
        $this->assertSame(self::BASE, $provider->endpoint);
        $this->assertTrue(NinAuthClient::isConfigured($provider));

        // Saving again with a blank secret must not wipe it.
        $controller->updateApiKeys(Request::create('/', 'POST', [
            'ninauth_request_reason' => 'kyc_check',
        ]));
        SystemSetting::clearLocalCache();
        $this->assertSame('test-secret', SystemSetting::get('ninauth_client_secret'));
        $this->assertSame('kyc_check', SystemSetting::get('ninauth_request_reason'));
    }

    #[Test]
    public function webhook_is_stored_unverified_and_report_is_fetched(): void
    {
        $this->provider();
        Http::fake([
            '*/api/v1/integration/enterprise/in-person/session/verification-report' => Http::response($this->biographic()),
        ]);

        $response = $this->postJson('/api/webhooks/ninauth', [
            'event' => 'in_person.completed',
            'verificationId' => 'ver-9',
            'status' => 'success',
        ]);

        $response->assertOk();
        $event = NinAuthWebhookEvent::first();
        $this->assertNotNull($event);
        $this->assertSame('ver-9', $event->verification_id);
        $this->assertSame('report_fetched', $event->status);
        $this->assertNotNull($event->report_payload);
        // The webhook itself created no verification record.
        $this->assertDatabaseCount('verification_results', 0);
    }


    #[Test]
    public function defaults_official_base_url_and_ent_client_id_doubles_as_enterprise(): void
    {
        $provider = CustomApi::create([
            'name' => 'NINAuth',
            'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'supported_modes' => ['nin'],
            'endpoint' => '',
            'config' => ['client_id' => 'ENT-TEST', 'client_secret' => 'test-secret'],
            'status' => true,
            'priority' => 7,
        ]);

        $config = NinAuthClient::resolveConfig($provider);
        $this->assertSame('https://ninauth.nimc.gov.ng', $config['base_url']);
        $this->assertSame('ENT-TEST', $config['client_id']);
        $this->assertSame('ENT-TEST', $config['enterprise_id']);
        $this->assertTrue(NinAuthClient::isConfigured($provider));

        // Admin values still win over both defaults.
        SystemSetting::set('ninauth_base_url', self::BASE, 'integrations');
        SystemSetting::set('ninauth_enterprise_id', self::ENTERPRISE, 'integrations');
        SystemSetting::clearLocalCache();
        $config = NinAuthClient::resolveConfig($provider);
        $this->assertSame(self::BASE, $config['base_url']);
        $this->assertSame(self::ENTERPRISE, $config['enterprise_id']);
    }

    #[Test]
    public function admin_client_id_and_secret_alone_enable_with_defaults(): void
    {
        $provider = CustomApi::create([
            'name' => 'NINAuth',
            'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'supported_modes' => ['nin'],
            'endpoint' => '',
            'config' => [],
            'status' => false,
            'priority' => 7,
        ]);

        app(\App\Http\Controllers\Admin\SettingsController::class)->updateApiKeys(
            Request::create('/', 'POST', [
                'ninauth_client_id' => 'ENT-TEST',
                'ninauth_client_secret' => 'test-secret',
            ])
        );

        $provider->refresh();
        $this->assertTrue((bool) $provider->status);
        $this->assertSame('https://ninauth.nimc.gov.ng', $provider->endpoint);
        $this->assertTrue(NinAuthClient::isConfigured($provider));
    }

    #[Test]
    public function webhook_without_configuration_is_stored_but_never_trusted(): void
    {
        Http::fake();

        $this->postJson('/api/webhooks/ninauth', [
            'event' => 'in_person.completed',
            'verificationId' => 'ver-x',
            'status' => 'success',
            'data' => ['biographicData' => ['nin' => self::NIN, 'firstName' => 'Ada', 'lastName' => 'Bello']],
        ])->assertOk();

        $event = NinAuthWebhookEvent::first();
        $this->assertSame('received_unverified', $event->status);
        $this->assertNull($event->report_payload);
        $this->assertDatabaseCount('verification_results', 0);
        Http::assertNothingSent();
    }
}

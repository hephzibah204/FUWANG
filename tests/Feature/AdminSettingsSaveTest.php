<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SettingsController;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The API Keys form submits every field on the page, including
 * prefilled defaults for columns a legacy production api_centers
 * table may not have (clubkonnect has no column at all). Saving
 * must never 500 on an unknown column, and no entered value may
 * be silently dropped.
 */
class AdminSettingsSaveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SystemSetting::clearLocalCache();
    }

    private function fullBladePayload(array $overrides = []): array
    {
        // Every name= in the apiKeysForm, with the blade's own
        // prefilled defaults where it has them.
        return array_merge([
            'dataverify_api_key' => 'dv-test-key',
            'dataverify_endpoint_nin' => 'https://dataverify.org/api/developers/nin.php',
            'dataverify_endpoint_bvn' => 'https://dataverify.org/api/developers/bvn.php',
            'dataverify_endpoint_bvn_retrieval' => 'https://dataverify.org/api/developers/bvn_retrieval.php',
            'dataverify_endpoint_bvn_retrieval_status' => 'https://dataverify.org/api/developers/bvn_retrieval_status.php',
            'dataverify_endpoint_phone' => 'https://dataverify.org/api/developers/phone.php',
            'dataverify_endpoint_tid' => 'https://dataverify.org/api/developers/tid.php',
            'dataverify_endpoint_premium_slip' => 'https://dataverify.org/api/developers/premium.php',
            'dataverify_endpoint_premium_slip_phone' => '',
            'dataverify_endpoint_standard_slip' => '',
            'dataverify_endpoint_regular_slip' => '',
            'dataverify_endpoint_vnin_slip' => '',
            'dataverify_endpoint_validation' => '',
            'dataverify_endpoint_validation_status' => '',
            'dataverify_endpoint_ipe' => '',
            'dataverify_endpoint_ipe_status' => '',
            'payvessel_api_key' => '',
            'payvessel_secret_key' => '',
            'payvessel_businessid' => '',
            'payvessel_endpoint' => '',
            'monnify_api_key' => '',
            'monnify_secret_key' => '',
            'monnify_contract_code' => '',
            'monnify_endpoint_auth' => '',
            'monnify_endpoint_reserve' => '',
            'paystack_public_key' => 'pk_test_x',
            'paystack_secret_key' => '',
            'flutterwave_public_key' => '',
            'flutterwave_secret_key' => '',
            'flutterwave_encryption_key' => '',
            'ade_apikey' => '',
            'nexus_notary_key' => '',
            'nexus_logistics_key' => '',
            'nexus_api_secret' => '',
            'robosttech_api_key' => 'rb-test-key',
            'robosttech_endpoint_nin' => '',
            'robosttech_endpoint_validation' => '',
            'robosttech_endpoint_clearance' => '',
            'robosttech_endpoint_clearance_status' => '',
            'robosttech_endpoint_personalization' => '',
            'gemini_api_key' => '',
            'active_mailer' => 'resend',
            'resend_api_key' => '',
            'mailtrap_host' => 'sandbox.smtp.mailtrap.io',
            'mailtrap_port' => '2525',
            'mailtrap_username' => '',
            'mailtrap_password' => '',
            'clubkonnect_userid' => 'CK100000000',
            'clubkonnect_apikey' => 'ck-test-key',
            'sms_ai_key' => '',
            'sms_ai_endpoint' => '',
            'sms_ai_sender' => '',
            'vuvaa_endpoint' => '',
            'vuvaa_username' => 'fuwa_demo_test',
            'vuvaa_password' => '',
            'vuvaa_encryption_key' => '',
            'vuvaa_encryption_iv' => '',
            'ninauth_base_url' => '',
            'ninauth_client_id' => 'ENT-TEST',
            'ninauth_client_secret' => 'test-secret',
            'ninauth_enterprise_id' => '',
            'ninauth_request_reason' => '',
        ], $overrides);
    }

    private function ninauthRow(): CustomApi
    {
        return CustomApi::create([
            'name' => 'NINAuth',
            'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'supported_modes' => ['nin'],
            'endpoint' => '',
            'config' => [],
            'status' => false,
            'priority' => 7,
        ]);
    }

    #[Test]
    public function full_api_keys_form_save_succeeds_and_enables_ninauth(): void
    {
        $provider = $this->ninauthRow();

        $response = app(SettingsController::class)
            ->updateApiKeys(Request::create('/', 'POST', $this->fullBladePayload()));

        $this->assertSame(200, $response->getStatusCode());
        $provider->refresh();
        $this->assertTrue((bool) $provider->status);
        $this->assertSame('ENT-TEST', $provider->config['client_id'] ?? null);

        // Values with no api_centers column are kept, not dropped.
        SystemSetting::clearLocalCache();
        $this->assertSame('CK100000000', SystemSetting::get('clubkonnect_userid'));
        $this->assertSame('ck-test-key', SystemSetting::get('clubkonnect_apikey'));

        // Column-backed values still land on api_centers.
        $this->assertSame('dv-test-key', DB::table('api_centers')->value('dataverify_api_key'));
    }

    #[Test]
    public function save_survives_legacy_api_centers_missing_newer_columns(): void
    {
        $provider = $this->ninauthRow();

        // Simulate the legacy production table: newer columns absent,
        // but the blade still submits their prefilled defaults.
        Schema::table('api_centers', function ($table) {
            foreach (['resend_api_key', 'active_mailer', 'mailtrap_host', 'mailtrap_port', 'mailtrap_username', 'mailtrap_password', 'dataverify_endpoint_bvn_retrieval', 'dataverify_endpoint_bvn_retrieval_status'] as $col) {
                if (Schema::hasColumn('api_centers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        $response = app(SettingsController::class)
            ->updateApiKeys(Request::create('/', 'POST', $this->fullBladePayload()));

        $this->assertSame(200, $response->getStatusCode());
        $provider->refresh();
        $this->assertTrue((bool) $provider->status);

        SystemSetting::clearLocalCache();
        $this->assertSame('resend', SystemSetting::get('active_mailer'));
        $this->assertSame('sandbox.smtp.mailtrap.io', SystemSetting::get('mailtrap_host'));
    }

    #[Test]
    public function save_recreates_missing_ninauth_provider_row(): void
    {
        $response = app(SettingsController::class)->updateApiKeys(
            Request::create('/', 'POST', [
                'ninauth_client_id' => 'ENT-TEST',
                'ninauth_client_secret' => 'test-secret',
            ])
        );

        $this->assertSame(200, $response->getStatusCode());
        $provider = CustomApi::where('provider_identifier', 'ninauth')->first();
        $this->assertNotNull($provider);
        $this->assertTrue((bool) $provider->status);
    }
}

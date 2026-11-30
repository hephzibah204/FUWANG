<?php

namespace App\Services\DeveloperApi;

use App\Models\DeveloperApiEndpoint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DeveloperApiCatalog
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function defaults(): array
    {
        return [
            ['slug' => 'auth.me', 'group_name' => 'Auth', 'name' => 'Current API User', 'method' => 'GET', 'path_pattern' => 'api/v1/me', 'sort_order' => 10, 'docs_summary' => 'Returns the authenticated developer account profile.', 'docs_response_example' => '{"status":true,"data":{"id":1,"email":"developer@example.com","fullname":"Ada Developer","username":"adadev"}}'],
            ['slug' => 'auth.revoke_token', 'group_name' => 'Auth', 'name' => 'Revoke Current Token', 'method' => 'DELETE', 'path_pattern' => 'api/v1/auth/token', 'sort_order' => 20, 'docs_summary' => 'Revokes the currently authenticated API token.', 'docs_response_example' => '{"status":true,"message":"Token revoked."}'],
            ['slug' => 'verifications.nin', 'group_name' => 'Identity', 'name' => 'NIN Verification', 'method' => 'POST', 'path_pattern' => 'api/v1/verifications/nin', 'sort_order' => 30, 'docs_summary' => 'Verifies a NIN or phone lookup through the active verification provider stack.', 'docs_request_example' => '{"number":"12345678901","mode":"nin"}', 'docs_response_example' => '{"status":true,"message":"NIN verified","result_id":123,"reference_id":"VRF-9F81A2","data":{"nin":"12345678901","firstname":"Ada","middlename":"","lastname":"Developer","gender":"f","birthdate":"1992-08-14","phone":"08012345678"}}'],
            ['slug' => 'verifications.validation', 'group_name' => 'Identity', 'name' => 'NIN Validation', 'method' => 'POST', 'path_pattern' => 'api/v1/verifications/validation', 'sort_order' => 35, 'docs_summary' => 'Submits or checks an NIN validation request across validation engines.', 'docs_request_example' => '{"number":"12345678901","validation_reason":"Incorrect name spelling","mode":"submit"}', 'docs_response_example' => '{"status":true,"message":"Validation submitted.","result_id":124,"reference_id":"VAL-7C3D21","data":{"nin":"12345678901","status":"pending"}}'],
            ['slug' => 'verifications.clearance', 'group_name' => 'Identity', 'name' => 'IPE Clearance', 'method' => 'POST', 'path_pattern' => 'api/v1/verifications/clearance', 'sort_order' => 38, 'docs_summary' => 'Submits or checks an IPE clearance request for tracking IDs.', 'docs_request_example' => '{"tracking_id":"1234567890123456","mode":"submit"}', 'docs_response_example' => '{"status":true,"message":"IPE clearance submitted.","data":{"tracking_id":"1234567890123456","status":"submitted"}}'],
            ['slug' => 'verifications.bvn', 'group_name' => 'Identity', 'name' => 'BVN Verification', 'method' => 'POST', 'path_pattern' => 'api/v1/verifications/bvn', 'sort_order' => 40, 'docs_summary' => 'Verifies a BVN using the configured provider and requested service tier.', 'docs_request_example' => '{"number":"12345678901","type":"basic"}', 'docs_response_example' => '{"status":true,"message":"BVN verified","result_id":125,"reference_id":"VRF-4B77C0","data":{"bvn":"12345678901","firstname":"Ada","lastname":"Developer","date_of_birth":"1992-08-14","phone_number":"08012345678"}}'],
            ['slug' => 'verifications.result', 'group_name' => 'Identity', 'name' => 'Verification Result Fetch', 'method' => 'GET', 'path_pattern' => 'api/v1/verifications/*', 'sort_order' => 50, 'docs_summary' => 'Fetches a previously created verification result by internal result id.', 'docs_response_example' => '{"status":true,"data":{"id":123,"service_type":"nin_verification","identifier":"12345678901","status":"success"}}'],
            ['slug' => 'vuvaa.create_user', 'group_name' => 'VUVAA', 'name' => 'Create VUVAA User', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/create_user', 'sort_order' => 60, 'docs_summary' => 'Creates a VUVAA-linked user profile.'],
            ['slug' => 'vuvaa.login', 'group_name' => 'VUVAA', 'name' => 'VUVAA Login', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/login', 'sort_order' => 70, 'docs_summary' => 'Authenticates against VUVAA.'],
            ['slug' => 'vuvaa.verify_nin', 'group_name' => 'VUVAA', 'name' => 'VUVAA Verify NIN', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/verify_nin', 'sort_order' => 80, 'docs_summary' => 'Submits a VUVAA NIN verification request.'],
            ['slug' => 'vuvaa.in_person_verification', 'group_name' => 'VUVAA', 'name' => 'VUVAA In-Person Verification', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/in_person_verification', 'sort_order' => 90, 'docs_summary' => 'Starts an in-person verification request.'],
            ['slug' => 'vuvaa.share_code', 'group_name' => 'VUVAA', 'name' => 'VUVAA Share Code', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/share_code', 'sort_order' => 100, 'docs_summary' => 'Validates a VUVAA share code.'],
            ['slug' => 'vuvaa.requery', 'group_name' => 'VUVAA', 'name' => 'VUVAA Requery', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/requery', 'sort_order' => 110, 'docs_summary' => 'Fetches a prior VUVAA transaction again.'],
            ['slug' => 'vuvaa.wallet', 'group_name' => 'VUVAA', 'name' => 'VUVAA Wallet', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/wallet', 'sort_order' => 120, 'docs_summary' => 'Returns wallet information from VUVAA.'],
            ['slug' => 'vuvaa.transaction_history', 'group_name' => 'VUVAA', 'name' => 'VUVAA Transaction History', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/transaction_history', 'sort_order' => 130, 'docs_summary' => 'Returns transaction history from VUVAA.'],
            ['slug' => 'vuvaa.reasons', 'group_name' => 'VUVAA', 'name' => 'VUVAA Reasons', 'method' => 'POST', 'path_pattern' => 'api/v1/vuvaa/reasons', 'sort_order' => 140, 'docs_summary' => 'Returns available VUVAA reason codes.'],
            ['slug' => 'legal.catalog', 'group_name' => 'Legal', 'name' => 'Legal Catalog', 'method' => 'GET', 'path_pattern' => 'api/v1/legal/catalog', 'sort_order' => 150, 'docs_summary' => 'Lists legal documents available through the API.', 'docs_response_example' => '{"status":true,"success":true,"data":{"documents":[{"document_type":"affidavit_of_loss","category":"Court & Notary Affidavits","price":3000,"requires_court_stamp":true,"description":"Sworn affidavit declaring a lost document."}]}}'],
            ['slug' => 'legal.catalog.show', 'group_name' => 'Legal', 'name' => 'Legal Catalog Detail', 'method' => 'GET', 'path_pattern' => 'api/v1/legal/catalog/*', 'sort_order' => 160, 'docs_summary' => 'Returns a single legal document definition.', 'docs_response_example' => '{"status":true,"success":true,"data":{"document_type":"affidavit_of_loss","category":"Court & Notary Affidavits","price":3000,"requires_court_stamp":true,"description":"Sworn affidavit declaring a lost document."}}'],
            ['slug' => 'legal.pricing', 'group_name' => 'Legal', 'name' => 'Legal Pricing', 'method' => 'GET', 'path_pattern' => 'api/v1/legal/pricing/*', 'sort_order' => 170, 'docs_summary' => 'Returns current pricing for a legal document type.', 'docs_response_example' => '{"status":true,"success":true,"data":{"document_type":"affidavit_of_loss","price":3000}}'],
            ['slug' => 'vtu.airtime', 'group_name' => 'VTU', 'name' => 'VTU Airtime', 'method' => 'POST', 'path_pattern' => 'api/v1/vtu/airtime', 'sort_order' => 180, 'docs_summary' => 'Purchases airtime through the API wallet.', 'docs_request_example' => '{"network":"MTN","amount":100,"phone":"08012345678","request_id":"order-1001"}', 'docs_response_example' => '{"status":true,"message":"Airtime purchase successful","reference":"VTU-20261130-0001"}'],
            ['slug' => 'vtu.data', 'group_name' => 'VTU', 'name' => 'VTU Data', 'method' => 'POST', 'path_pattern' => 'api/v1/vtu/data', 'sort_order' => 190, 'docs_summary' => 'Purchases a data plan through the API wallet.', 'docs_request_example' => '{"network":"MTN","plan_id":"101","amount":500,"phone":"08012345678","request_id":"order-1002"}', 'docs_response_example' => '{"status":true,"message":"Data purchase successful","reference":"VTU-20261130-0002"}'],
            ['slug' => 'vtu.cable', 'group_name' => 'VTU', 'name' => 'VTU Cable', 'method' => 'POST', 'path_pattern' => 'api/v1/vtu/cable', 'sort_order' => 200, 'docs_summary' => 'Pays for cable TV service through the API wallet.', 'docs_request_example' => '{"serviceID":"dstv","variation_code":"padi","smart_card_number":"1212121212","amount":5100,"phone":"08012345678","validation_token":"9f81a2b3c4d5e6f708192a3b4c5d6e7f","request_id":"order-1003"}', 'docs_response_example' => '{"status":true,"message":"Cable subscription successful","reference":"VTU-20261130-0003"}'],
            ['slug' => 'vtu.electricity', 'group_name' => 'VTU', 'name' => 'VTU Electricity', 'method' => 'POST', 'path_pattern' => 'api/v1/vtu/electricity', 'sort_order' => 210, 'docs_summary' => 'Pays electricity bills through the API wallet.', 'docs_request_example' => '{"serviceID":"ikeja-electric","variation_code":"prepaid","meter_number":"04512345678","amount":2000,"phone":"08012345678","validation_token":"9f81a2b3c4d5e6f708192a3b4c5d6e7f","request_id":"order-1004"}', 'docs_response_example' => '{"status":true,"message":"Electricity purchase successful","reference":"VTU-20261130-0004"}'],
            ['slug' => 'verifications.ipe', 'group_name' => 'Identity', 'name' => 'IPE Clearance (Alias)', 'method' => 'POST', 'path_pattern' => 'api/v1/verifications/ipe', 'sort_order' => 39, 'docs_summary' => 'Alias of the IPE Clearance endpoint; accepts the same payload.', 'docs_request_example' => '{"tracking_id":"1234567890123456","mode":"submit"}', 'docs_response_example' => '{"status":true,"message":"IPE clearance submitted.","data":{"tracking_id":"1234567890123456","status":"submitted"}}'],
            ['slug' => 'verifications.slip', 'group_name' => 'Identity', 'name' => 'NIN Slip Download', 'method' => 'GET', 'path_pattern' => 'api/v1/verifications/nin/slip/*', 'sort_order' => 45, 'docs_summary' => 'Downloads the NIN slip PDF for one of your verification results. Returns a PDF file, not JSON.'],
            ['slug' => 'verifications.report', 'group_name' => 'Identity', 'name' => 'Verification Report Download', 'method' => 'GET', 'path_pattern' => 'api/v1/verifications/report/*', 'sort_order' => 46, 'docs_summary' => 'Downloads the verification report PDF for one of your results. Returns a PDF file, not JSON.'],
            ['slug' => 'vtu.catalog', 'group_name' => 'VTU', 'name' => 'VTU Product Catalogue', 'method' => 'GET', 'path_pattern' => 'api/v1/vtu/catalog/*', 'sort_order' => 175, 'docs_summary' => 'Lists purchasable products and codes for a service type (vtu_data, vtu_cable_tv, vtu_electricity, vtu_epin). Use the returned codes as plan_id or variation_code when buying.', 'docs_response_example' => '{"status":true,"products":[{"code":"101","network":"MTN","label":"1GB SME Data","validity":"30 days","amount":500}]}'],
            ['slug' => 'vtu.validate_cable', 'group_name' => 'VTU', 'name' => 'Validate Cable Customer', 'method' => 'POST', 'path_pattern' => 'api/v1/vtu/cable/validate', 'sort_order' => 195, 'docs_summary' => 'Verifies a smart card before payment and returns a validation_token (valid 15 minutes) that the cable purchase call must include.', 'docs_request_example' => '{"serviceID":"dstv","smart_card_number":"1212121212"}', 'docs_response_example' => '{"status":true,"message":"Customer verified.","validation_token":"9f81a2b3c4d5e6f708192a3b4c5d6e7f","customer":{"name":"Ada Developer"}}'],
            ['slug' => 'vtu.validate_electricity', 'group_name' => 'VTU', 'name' => 'Validate Electricity Customer', 'method' => 'POST', 'path_pattern' => 'api/v1/vtu/electricity/validate', 'sort_order' => 205, 'docs_summary' => 'Verifies a meter before payment and returns a validation_token (valid 15 minutes) that the electricity purchase call must include.', 'docs_request_example' => '{"serviceID":"ikeja-electric","variation_code":"prepaid","meter_number":"04512345678"}', 'docs_response_example' => '{"status":true,"message":"Customer verified.","validation_token":"9f81a2b3c4d5e6f708192a3b4c5d6e7f","customer":{"name":"Ada Developer"}}'],
        ];
    }

    public function ensureDefaults(): void
    {
        if (Schema::hasTable('users')) {
            try {
                if (! Schema::hasColumn('users', 'api_access_status') || ! Schema::hasColumn('users', 'api_application_details') || ! Schema::hasColumn('users', 'api_custom_pricing')) {
                    Schema::table('users', function (Blueprint $table) {
                        if (! Schema::hasColumn('users', 'api_access_status')) {
                            $table->string('api_access_status')->default('none')->index();
                        }
                        if (! Schema::hasColumn('users', 'api_application_details')) {
                            $table->json('api_application_details')->nullable();
                        }
                        if (! Schema::hasColumn('users', 'api_custom_pricing')) {
                            $table->json('api_custom_pricing')->nullable();
                        }
                    });
                }
            } catch (\Throwable $e) {
                // Ignore if DB permissions or concurrent migration prevents table alteration
            }
        }

        if (! Schema::hasTable('developer_api_endpoints')) {
            return;
        }

        foreach (self::defaults() as $row) {
            $endpoint = DeveloperApiEndpoint::query()->firstOrNew(['slug' => $row['slug']]);
            $endpoint->group_name = $row['group_name'];
            $endpoint->name = $row['name'];
            $endpoint->method = strtoupper((string) $row['method']);
            $endpoint->path_pattern = $row['path_pattern'];
            $endpoint->sort_order = (int) $row['sort_order'];
            if (! $endpoint->exists) {
                $endpoint->is_enabled = true;
                $endpoint->docs_summary = $row['docs_summary'] ?? null;
                $endpoint->docs_request_example = $row['docs_request_example'] ?? null;
                $endpoint->docs_response_example = $row['docs_response_example'] ?? null;
            } else {
                if (empty($endpoint->docs_summary) && ! empty($row['docs_summary'])) {
                    $endpoint->docs_summary = $row['docs_summary'];
                }
                if (empty($endpoint->docs_request_example) && ! empty($row['docs_request_example'])) {
                    $endpoint->docs_request_example = $row['docs_request_example'];
                }
                if (empty($endpoint->docs_response_example) && ! empty($row['docs_response_example'])) {
                    $endpoint->docs_response_example = $row['docs_response_example'];
                }
            }
            $endpoint->save();
        }

        if (Schema::hasTable('system_settings')) {
            $defaultPricing = [
                'developer_api_nin_price' => ['100', 'Developer Api Nin Price'],
                'developer_api_nin_validation_price' => ['500', 'Developer Api Nin Validation Price'],
                'developer_api_ipe_clearance_price' => ['700', 'Developer Api Ipe Clearance Price'],
                'developer_api_bvn_basic_price' => ['100', 'Developer Api Bvn Basic Price'],
                'developer_api_bvn_premium_price' => ['500', 'Developer Api Bvn Premium Price'],
                'developer_api_cac_price' => ['300', 'Developer Api Cac Price'],
                'developer_api_drivers_license_price' => ['200', 'Developer Api Drivers License Price'],
                'developer_api_tin_price' => ['200', 'Developer Api Tin Price'],
                'developer_api_voters_card_price' => ['150', 'Developer Api Voters Card Price'],
                'developer_api_vtu_airtime_discount' => ['2.0', 'Developer Api VTU Airtime Discount Percent'],
                'developer_api_vtu_data_discount' => ['3.0', 'Developer Api VTU Data Discount Percent'],
                'developer_api_vtu_cable_fee' => ['0.0', 'Developer Api VTU Cable Fee'],
                'developer_api_vtu_electricity_fee' => ['0.0', 'Developer Api VTU Electricity Fee'],
            ];

            foreach ($defaultPricing as $key => [$defaultValue, $label]) {
                if (\App\Models\SystemSetting::get($key) === null) {
                    \App\Models\SystemSetting::set($key, $defaultValue, 'developer_api', 'number', $label);
                }
            }
        }
    }

    public function all(): Collection
    {
        $this->ensureDefaults();

        if (! Schema::hasTable('developer_api_endpoints')) {
            return collect();
        }

        return DeveloperApiEndpoint::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function enabled(): Collection
    {
        return $this->all()->where('is_enabled', true)->values();
    }

    public function match(Request $request): ?DeveloperApiEndpoint
    {
        $method = strtoupper($request->method());
        $path = trim($request->path(), '/');

        foreach ($this->all() as $endpoint) {
            if (strtoupper((string) $endpoint->method) !== $method) {
                continue;
            }

            if (Str::is(trim((string) $endpoint->path_pattern, '/'), $path)) {
                return $endpoint;
            }
        }

        return null;
    }
}


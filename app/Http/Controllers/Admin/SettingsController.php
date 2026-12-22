<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\PaymentGateway;
use App\Models\SystemSetting;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function index()
    {
        $apiSettings   = \Illuminate\Support\Facades\Schema::hasTable('api_settings') ? DB::table('api_settings')->first() : null;
        $apiCenter     = DB::table('api_centers')->first();
        $notification  = DB::table('notifying_centers')->first();
        $verifyPrices  = DB::table('verification_prices')->first();
        $manualFunding = DB::table('manual_funding')->first();
        $notaryDocs    = DB::table('notary_settings')->get();
        $gateways = PaymentGateway::orderBy('priority', 'asc')->get();
        $admin = Auth::guard('admin')->user();
        $canManageSecurity = false;
        if ($admin) {
            $canManageSecurity = (($admin->is_super_admin ?? false) || (($admin->role ?? null) === 'superadmin')) || Admin::count() <= 1;
        }

        $verifymeWebhookIps = (string) SystemSetting::get('verifyme_webhook_ips', '');
        $verifymeWebhookSecretSet = (bool) SystemSetting::get('verifyme_webhook_secret', '');
        $verifymeWebhookSecretUpdatedAt = SystemSetting::query()
            ->where('key', 'verifyme_webhook_secret')
            ->value('updated_at');

        $securityAuditLogs = AdminAuditLog::query()
            ->with(['admin'])
            ->where('action', 'like', 'security.%')
            ->latest()
            ->limit(30)
            ->get();

        $bvnRetrievalPrice = (float) SystemSetting::get('bvn_retrieval_price', 800);
        $ipeClearanceMode = (string) SystemSetting::get('ipe_clearance_mode', 'robosttech');
        $ninValidationMode = (string) SystemSetting::get('nin_validation_mode', 'auto');
        $agentLicensePromoPrice = \App\Models\EnrollmentAgent::configuredLicensePrice('agent_license_promo_price');
        $agentLicenseRegularPrice = \App\Models\EnrollmentAgent::configuredLicensePrice('agent_license_regular_price');
        $agentLicensePromoEndsAt = \App\Models\EnrollmentAgent::licensePromoEndsAt();

        $agentDiscountPercentage = (float) SystemSetting::get('agent_discount_percentage', \App\Services\Pricing\PriceResolverService::DEFAULT_AGENT_DISCOUNT_PERCENT);
        $agentNinModificationPrice = SystemSetting::get('agent_nin_modification_price');
        $agentNinFacePrice = SystemSetting::get('agent_nin_face_verification_price');
        $agentBvnRetrievalPrice = SystemSetting::get('agent_bvn_retrieval_price');

        return view('admin.settings.index', compact(
            'apiSettings', 'apiCenter', 'notification',
            'verifyPrices', 'manualFunding', 'notaryDocs',
            'gateways',
            'canManageSecurity',
            'verifymeWebhookIps',
            'verifymeWebhookSecretSet',
            'verifymeWebhookSecretUpdatedAt',
            'securityAuditLogs',
            'bvnRetrievalPrice',
            'ipeClearanceMode',
            'ninValidationMode',
            'agentLicensePromoPrice',
            'agentLicenseRegularPrice',
            'agentLicensePromoEndsAt',
            'agentDiscountPercentage',
            'agentNinModificationPrice',
            'agentNinFacePrice',
            'agentBvnRetrievalPrice'
        ));
    }

    public function updateNotification(Request $request)
    {
        $request->validate([
            'notification' => 'required|string|max:500',
            'low_balance_threshold' => 'nullable|numeric|min:0',
        ]);

        DB::table('notifying_centers')->updateOrInsert(
            ['id' => DB::table('notifying_centers')->min('id') ?? 1],
            ['notification' => $request->notification]
        );

        if ($request->has('low_balance_threshold')) {
            SystemSetting::set('low_balance_threshold', $request->low_balance_threshold, 'notifications');
        }

        return response()->json(['status' => true, 'message' => 'Notification settings updated successfully.']);
    }

    public function updatePricing(Request $request)
    {
        $request->validate([
            'nin_by_nin_price'          => 'required|numeric|min:0',
            'nin_by_number_price'       => 'required|numeric|min:0',
            'nin_by_demography_price'   => 'required|numeric|min:0',
            'bvn_by_bvn'                => 'required|numeric|min:0',
            'bvn_by_number'             => 'required|numeric|min:0',
            'verify_by_tracking_id'     => 'required|numeric|min:0',
            'validation_price'          => 'required|numeric|min:0',
            'ipe_clearance_price'       => 'required|numeric|min:0',
            'personalization_price'     => 'required|numeric|min:0',
            'bvn_retrieval_price'       => 'nullable|numeric|min:0',
            'agent_license_promo_price' => 'nullable|numeric|gt:0',
            'agent_license_regular_price' => 'nullable|numeric|gt:0',
            'agent_license_promo_ends_at' => 'nullable|string',
            'agent_discount_percentage' => 'nullable|numeric|min:0|max:100',
            'agent_nin_by_nin_price'          => 'nullable|numeric|min:0',
            'agent_nin_by_number_price'       => 'nullable|numeric|min:0',
            'agent_nin_by_demography_price'   => 'nullable|numeric|min:0',
            'agent_verify_by_tracking_id'     => 'nullable|numeric|min:0',
            'agent_validation_price'          => 'nullable|numeric|min:0',
            'agent_ipe_clearance_price'       => 'nullable|numeric|min:0',
            'agent_personalization_price'     => 'nullable|numeric|min:0',
            'agent_bvn_by_bvn'                => 'nullable|numeric|min:0',
            'agent_bvn_by_number'             => 'nullable|numeric|min:0',
            'agent_nin_modification_price'    => 'nullable|numeric|min:0',
            'agent_nin_face_price'            => 'nullable|numeric|min:0',
            'agent_bvn_retrieval_price'       => 'nullable|numeric|min:0',
        ]);

        $updateData = [
            'nin_by_nin_price'        => $request->nin_by_nin_price,
            'nin_by_number_price'     => $request->nin_by_number_price,
            'nin_by_demography_price' => $request->nin_by_demography_price,
            'bvn_by_bvn'              => $request->bvn_by_bvn,
            'bvn_by_number'           => $request->bvn_by_number,
            'verify_by_tracking_id'   => $request->verify_by_tracking_id,
            'validation_price'        => $request->validation_price,
            'ipe_clearance_price'     => $request->ipe_clearance_price,
            'personalization_price'   => $request->personalization_price,
        ];

        $agentCols = [
            'agent_nin_by_nin_price',
            'agent_nin_by_number_price',
            'agent_nin_by_demography_price',
            'agent_verify_by_tracking_id',
            'agent_validation_price',
            'agent_ipe_clearance_price',
            'agent_personalization_price',
            'agent_bvn_by_bvn',
            'agent_bvn_by_number',
        ];
        foreach ($agentCols as $col) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('verification_prices', $col)) {
                $updateData[$col] = $request->filled($col) ? (float) $request->input($col) : null;
            }
        }

        DB::table('verification_prices')->where('id', 1)->update($updateData);

        if ($request->has('agent_discount_percentage')) {
            SystemSetting::set('agent_discount_percentage', (float) $request->input('agent_discount_percentage', \App\Services\Pricing\PriceResolverService::DEFAULT_AGENT_DISCOUNT_PERCENT), 'pricing');
        }

        if ($request->filled('agent_nin_modification_price')) {
            SystemSetting::set('agent_nin_modification_price', (float) $request->agent_nin_modification_price, 'pricing');
        }

        if ($request->filled('agent_nin_face_price')) {
            SystemSetting::set('agent_nin_face_verification_price', (float) $request->agent_nin_face_price, 'pricing');
        }

        if ($request->filled('agent_bvn_retrieval_price')) {
            SystemSetting::set('agent_bvn_retrieval_price', (float) $request->agent_bvn_retrieval_price, 'pricing');
        }

        if ($request->filled('bvn_retrieval_price')) {
            SystemSetting::set('bvn_retrieval_price', (float) $request->bvn_retrieval_price, 'pricing');
        }

        if ($request->filled('agent_license_promo_price')) {
            SystemSetting::set('agent_license_promo_price', (float) $request->agent_license_promo_price, 'pricing');
        }

        if ($request->filled('agent_license_regular_price')) {
            SystemSetting::set('agent_license_regular_price', (float) $request->agent_license_regular_price, 'pricing');
        }

        if ($request->filled('agent_license_promo_ends_at')) {
            SystemSetting::set('agent_license_promo_ends_at', trim((string) $request->agent_license_promo_ends_at), 'pricing');
        }

        return response()->json(['status' => true, 'message' => 'Pricing updated successfully.']);
    }

    public function updateManualFunding(Request $request)
    {
        $request->validate([
            'bank_name'      => 'required|string|max:100',
            'account_number' => 'required|string|max:50',
            'account_name'   => 'required|string|max:100',
        ]);

        $existingId = DB::table('manual_funding')->min('id') ?? 1;
        DB::table('manual_funding')->updateOrInsert(
            ['id' => $existingId],
            [
                'bank_name'      => $request->bank_name,
                'account_number' => $request->account_number,
                'account_name'   => $request->account_name,
            ]
        );

        return response()->json(['status' => true, 'message' => 'Payment details updated successfully.']);
    }

    public function updateApiSettings(Request $request)
    {
        $request->validate([
            'nin_search_type'    => 'required|string|max:100',
            'bvn_search_type'    => 'required|string|max:100',
            'data_api_type'      => 'required|string|max:100',
            'airtime_api_type'    => 'nullable|string|max:100',
            'ipe_clearance_mode'  => 'nullable|string|in:manual,robosttech,dataverify,auto,api',
            'nin_validation_mode' => 'nullable|string|in:manual,robosttech,dataverify,auto,api',
        ]);

        if (\Illuminate\Support\Facades\Schema::hasTable('api_settings')) {
            DB::table('api_settings')->updateOrInsert(
                ['id' => DB::table('api_settings')->min('id') ?? 1],
                [
                    'nin_search_type'  => $request->nin_search_type,
                    'bvn_search_type'  => $request->bvn_search_type,
                    'data_api_type'    => $request->data_api_type,
                    'airtime_api_type' => $request->airtime_api_type,
                    'date'             => now()->toDateString(),
                ]
            );
        }

        if ($request->filled('ipe_clearance_mode')) {
            $ipeMode = $request->input('ipe_clearance_mode');
            if ($ipeMode === 'api') $ipeMode = 'robosttech';
            SystemSetting::set('ipe_clearance_mode', $ipeMode, 'services');
        }

        if ($request->filled('nin_validation_mode')) {
            $valMode = $request->input('nin_validation_mode');
            if ($valMode === 'api') $valMode = 'auto';
            SystemSetting::set('nin_validation_mode', $valMode, 'services');
        }

        return response()->json(['status' => true, 'message' => 'API settings updated successfully.']);
    }

    public function updateApiKeys(Request $request)
    {
        try {
            return $this->updateApiKeysInner($request);
        } catch (\Throwable $e) {
            // Honest surfacing: name the failure plainly instead of
            // Laravel's generic "Server Error", and claim admin
            // notification only when the mail actually queued.
            Log::error('Admin API keys save failed', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            $notified = app(\App\Services\AdminErrorNotifier::class)
                ->notify($e, $request, 'Admin settings API keys save');

            return response()->json([
                'status' => false,
                'message' => 'Settings could not be saved. The save stopped partway, so check the values and try again.'
                    . ($notified !== \App\Services\AdminErrorNotifier::UNAVAILABLE
                        ? ' The admin has been notified by email.'
                        : ''),
            ], 500);
        }
    }

    private function updateApiKeysInner(Request $request)
    {
        $allowed = [
            'dataverify_api_key',
            'dataverify_endpoint_nin',
            'dataverify_endpoint_bvn',
            'dataverify_endpoint_bvn_retrieval',
            'dataverify_endpoint_bvn_retrieval_status',
            'dataverify_endpoint_phone',
            'dataverify_endpoint_tid',
            'dataverify_endpoint_premium_slip',
            'dataverify_endpoint_premium_slip_phone',
            'dataverify_endpoint_standard_slip',
            'dataverify_endpoint_regular_slip',
            'dataverify_endpoint_vnin_slip',
            'payvessel_api_key', 'payvessel_secret_key', 'payvessel_businessid', 'payvessel_endpoint',
            'monnify_api_key', 'monnify_secret_key', 'monnify_contract_code', 'monnify_endpoint_auth', 'monnify_endpoint_reserve',
            'paystack_public_key', 'paystack_secret_key',
            'flutterwave_public_key', 'flutterwave_secret_key', 'flutterwave_encryption_key',
            'ade_apikey',
            'nexus_notary_key', 'nexus_logistics_key', 'nexus_api_secret',
            'robosttech_api_key',
            'robosttech_endpoint_nin',
            'robosttech_endpoint_validation',
            'robosttech_endpoint_clearance',
            'robosttech_endpoint_clearance_status',
            'robosttech_endpoint_personalization',
            'gemini_api_key',
            'resend_api_key',
            'active_mailer',
            'mailtrap_host',
            'mailtrap_port',
            'mailtrap_username',
            'mailtrap_password',
            'clubkonnect_userid',
            'clubkonnect_apikey',
            'sms_ai_key',
            'sms_ai_endpoint',
            'sms_ai_sender',
        ];

        $speedmapKeys = array_merge(['speedmap_base_url', 'speedmap_api_key', 'speedmap_reason'],
            collect(\App\Services\Speedmap\SpeedmapCatalog::all())->keys()->map(fn($slug)=>'speedmap_price_'.str_replace('-','_',$slug))->all(),
            ['stackapi_secret_key','stackapi_public_key','stackapi_price_tin','stackapi_price_plate','stackapi_price_address']);
        $ninauthKeys = [
            'ninauth_base_url',
            'ninauth_client_id',
            'ninauth_client_secret',
            'ninauth_enterprise_id',
            'ninauth_request_reason',
        ];

        $vuvaaKeys = [
            'vuvaa_endpoint',
            'vuvaa_username',
            'vuvaa_password',
            'vuvaa_encryption_key',
            'vuvaa_encryption_iv',
        ];

        $systemSettingEndpoints = [
            'dataverify_endpoint_validation',
            'dataverify_endpoint_validation_status',
            'dataverify_endpoint_ipe',
            'dataverify_endpoint_ipe_status',
        ];

        foreach ($systemSettingEndpoints as $ssKey) {
            if ($request->has($ssKey)) {
                $val = trim((string) $request->input($ssKey));
                if ($val !== '') {
                    $val = DataVerifyClient::normalizeDomain($val);
                    SystemSetting::set($ssKey, $val, 'integrations');
                }
            }
        }

        $data = array_filter(
            $request->only($allowed),
            fn ($value) => $value !== null && $value !== ''
        );

        foreach ($data as $key => $val) {
            if (str_starts_with($key, 'dataverify_endpoint_') && is_string($val)) {
                $data[$key] = DataVerifyClient::normalizeDomain($val);
            }
        }

        // Vuvaa is retired (replaced by NINAuth): legacy vuvaa_*
        // inputs are ignored and its rows are disabled below.
        $vuvaaData = [];

        // Blank client_secret keeps the stored one, like every
        // other masked secret field on this form.
        $ninauthData = array_filter(
            array_map(fn ($value) => is_string($value) ? trim($value) : $value, $request->only($ninauthKeys)),
            fn ($value) => $value !== null && $value !== ''
        );

        $speedmapData = array_filter(
            array_map(fn ($value) => is_string($value) ? trim($value) : $value, $request->only($speedmapKeys)),
            fn ($value) => $value !== null && $value !== ''
        );
        foreach ($speedmapData as $k => $v) { SystemSetting::set($k, $v, 'integrations'); }
        if (!empty($speedmapData['stackapi_secret_key'])) {
            \Illuminate\Support\Facades\DB::table('custom_apis')->where('provider_identifier','stackapi')->update(['status'=>1,'updated_at'=>now()]);
        }
        if (!empty($speedmapData['speedmap_api_key'])) {
            \Illuminate\Support\Facades\DB::table('custom_apis')->where('provider_identifier','speedmap')->update(['status'=>1,'updated_at'=>now()]);
        }

        if (empty($data) && empty($vuvaaData) && empty($ninauthData) && empty($speedmapData) && !$request->has('dataverify_use_phone_slip_for_phone_mode')) {
            return response()->json(['status' => true, 'message' => 'No API keys were updated.']);
        }

        if (!empty($data)) {
            // The form submits every field, including prefilled
            // defaults for columns a legacy api_centers table may
            // not have (clubkonnect has no column at all). Writing
            // an unknown column 500s the whole save before the
            // NINAuth section runs. Column-backed values go
            // to api_centers; the rest are kept in system_settings
            // so nothing entered is silently dropped.
            $columns = \Illuminate\Support\Facades\Schema::hasTable('api_centers')
                ? \Illuminate\Support\Facades\Schema::getColumnListing('api_centers')
                : [];
            $columnData = array_intersect_key($data, array_flip($columns));
            foreach (array_diff_key($data, $columnData) as $key => $val) {
                SystemSetting::set($key, (string) $val, 'integrations');
            }
            if (!empty($columnData)) {
                DB::table('api_centers')->updateOrInsert(
                    ['id' => DB::table('api_centers')->min('id') ?? 1],
                    $columnData
                );
            }
        }

        \App\Models\CustomApi::where('provider_identifier', 'vuvaa')->update(['status' => false]);

        if (!empty($ninauthData)) {
            foreach ($ninauthData as $k => $v) {
                SystemSetting::set($k, (string) $v, 'integrations');
            }
            SystemSetting::clearLocalCache();

            // Mirror onto the provider row and enable it only once
            // base_url + credentials + enterprise_id are all set.
            // Recreate the row if it is missing so a settings save
            // can never silently enable nothing.
            $config = \App\Services\NinAuth\NinAuthClient::resolveConfig();
            $ninauthApis = \App\Models\CustomApi::where('provider_identifier', 'ninauth')->get();
            if ($ninauthApis->isEmpty()
                && \Illuminate\Support\Facades\Schema::hasTable('custom_apis')) {
                $ninauthApis = collect([\App\Models\CustomApi::create($this->onlyExistingColumns('custom_apis', [
                    'name' => 'NINAuth',
                    'provider_identifier' => 'ninauth',
                    'service_type' => 'nin_verification',
                    'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
                    'endpoint' => $config['base_url'],
                    'config' => [],
                    'status' => false,
                    'priority' => 1,
                ]))]);
            }
            foreach ($ninauthApis as $ninauthApi) {
                $cfg = is_array($ninauthApi->config) ? $ninauthApi->config : [];
                foreach (['base_url', 'client_id', 'client_secret', 'enterprise_id', 'request_reason'] as $field) {
                    if ($config[$field] !== '') {
                        $cfg[$field] = $config[$field];
                    }
                }
                $ninauthApi->update($this->onlyExistingColumns('custom_apis', [
                    'endpoint' => $config['base_url'],
                    'config' => $cfg,
                    'priority' => 1,
                    'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
                    'status' => \App\Services\NinAuth\NinAuthClient::isConfigured($ninauthApi),
                ]));
            }
        }

        // Optional toggle: use phone slip endpoint for phone verifications
        if ($request->has('dataverify_use_phone_slip_for_phone_mode')) {
            SystemSetting::set(
                'dataverify_use_phone_slip_for_phone_mode',
                $request->boolean('dataverify_use_phone_slip_for_phone_mode') ? 'true' : 'false',
                'integrations'
            );
        }

        return response()->json(['status' => true, 'message' => 'API keys updated successfully.']);
    }

    /** Drop keys the (possibly legacy) table does not have. */
    private function onlyExistingColumns(string $table, array $values): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
            return [];
        }

        return array_intersect_key(
            $values,
            array_flip(\Illuminate\Support\Facades\Schema::getColumnListing($table))
        );
    }

    public function updateNotaryDocs(Request $request)
    {
        $request->validate([
            'document_type' => 'required|string|max:100',
            'price'         => 'required|numeric|min:0',
            'description'   => 'nullable|string|max:255',
            'requires_court_stamp' => 'nullable|boolean',
        ]);

        DB::table('notary_settings')->updateOrInsert(
            ['document_type' => $request->document_type],
            [
                'price' => $request->price,
                'description' => $request->description,
                'requires_court_stamp' => $request->has('requires_court_stamp'),
                'updated_at' => now(),
            ]
        );

        return response()->json(['status' => true, 'message' => 'Notary document updated successfully.']);
    }

    public function toggleGateway(Request $request)
    {
        $request->validate([
            'id' => ['required', 'integer', Rule::exists(PaymentGateway::class, 'id')],
            // jQuery form POST sends 0/1 strings; Laravel's boolean rule can reject some clients.
            'is_active' => ['required', Rule::in([0, 1, '0', '1', true, false, 'true', 'false'])],
        ]);

        $gateway = \App\Models\PaymentGateway::findOrFail($request->integer('id'));
        $isActive = $request->boolean('is_active');
        $gateway->update(['is_active' => $isActive]);
        $gateway->refresh();

        $status = $isActive ? 'activated' : 'deactivated';
        Log::info('Payment gateway ' . $gateway->name . ' was ' . $status . ' by admin ID: ' . (Auth::guard('admin')->id() ?? 'unknown'));

        return response()->json([
            'status' => true,
            'message' => $gateway->display_name . ' has been successfully ' . $status . '.',
            'is_active' => (bool) $gateway->is_active,
        ]);
    }

    public function updateBranding(Request $request)
    {
        $request->validate([
            'site_name' => 'nullable|string|max:100',
            'contact_email' => 'nullable|email|max:100',
            'contact_phone' => 'nullable|string|max:20',
            'contact_address' => 'nullable|string|max:255',
            'site_logo' => 'nullable|image|max:2048',
            'site_favicon' => 'nullable|image|max:1024',
            'seo_title' => 'nullable|string|max:150',
            'seo_description' => 'nullable|string|max:500',
            'seo_keywords' => 'nullable|string|max:255',
            'stamp'     => 'nullable|image|max:2048',
            'signature' => 'nullable|string|max:100',
        ]);

        if ($request->has('site_name')) {
            \App\Models\SystemSetting::set('site_name', $request->site_name, 'branding');
        }
        if ($request->has('contact_email')) {
            \App\Models\SystemSetting::set('contact_email', $request->contact_email, 'branding');
        }
        if ($request->has('contact_phone')) {
            \App\Models\SystemSetting::set('contact_phone', $request->contact_phone, 'branding');
        }
        if ($request->has('contact_address')) {
            \App\Models\SystemSetting::set('contact_address', $request->contact_address, 'branding');
        }

        if ($request->has('seo_title')) {
            \App\Models\SystemSetting::set('seo_title', $request->seo_title, 'seo');
        }
        if ($request->has('seo_description')) {
            \App\Models\SystemSetting::set('seo_description', $request->seo_description, 'seo');
        }
        if ($request->has('seo_keywords')) {
            \App\Models\SystemSetting::set('seo_keywords', $request->seo_keywords, 'seo');
        }

        if ($request->hasFile('site_logo')) {
            $url = ImageOptimizer::storeOptimizedPng($request->file('site_logo'), 'public', 'branding', 512, 512);
            if (!$url) {
                $path = $request->file('site_logo')->store('branding', 'public');
                $url = \Illuminate\Support\Facades\Storage::url($path);
            }
            \App\Models\SystemSetting::set('site_logo_url', $url, 'assets');
        }

        if ($request->hasFile('site_favicon')) {
            $url = ImageOptimizer::storeOptimizedPng($request->file('site_favicon'), 'public', 'branding', 64, 64);
            if (!$url) {
                $path = $request->file('site_favicon')->store('branding', 'public');
                $url = \Illuminate\Support\Facades\Storage::url($path);
            }
            \App\Models\SystemSetting::set('site_favicon_url', $url, 'assets');
        }

        if ($request->hasFile('stamp')) {
            $path = $request->file('stamp')->store('stamps', 'public');
            \App\Models\SystemSetting::set('default_stamp_url', \Illuminate\Support\Facades\Storage::url($path), 'assets');
        }

        if ($request->has('signature')) {
            \App\Models\SystemSetting::set('default_signature_prefix', $request->signature, 'assets');
        }

        return response()->json(['status' => true, 'message' => 'Branding and SEO assets updated successfully.']);
    }

    public function updateSystemPricing(Request $request)
    {
        $request->validate([
            'pricing' => 'required|array',
        ]);

        foreach ($request->pricing as $key => $value) {
            \App\Models\SystemSetting::set($key, $value, 'pricing');
        }

        return response()->json(['status' => true, 'message' => 'System pricing updated successfully.']);
    }

    public function updateTheme(Request $request)
    {
        $request->validate([
            'theme_primary' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9a-fA-F]{6})$/'],
            'theme_primary_hover' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9a-fA-F]{6})$/'],
            'theme_accent_1' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9a-fA-F]{6})$/'],
            'theme_accent_2' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9a-fA-F]{6})$/'],
            'theme_accent_3' => ['nullable', 'string', 'max:20', 'regex:/^#([0-9a-fA-F]{6})$/'],
        ]);

        $fields = [
            'theme_primary',
            'theme_primary_hover',
            'theme_accent_1',
            'theme_accent_2',
            'theme_accent_3',
        ];

        foreach ($fields as $field) {
            $value = $request->input($field);
            if ($value !== null && $value !== '') {
                \App\Models\SystemSetting::set($field, $value, 'theme');
            }
        }

        return response()->json(['status' => true, 'message' => 'Theme updated successfully.']);
    }

    public function updateAdminSecurity(Request $request)
    {
        $request->validate([
            'self_funding_limit' => 'required|numeric|min:0',
        ]);

        SystemSetting::set('self_funding_limit', $request->self_funding_limit, 'security');

        $admin = Auth::guard('admin')->user();
        AdminAuditLog::create([
            'admin_id' => $admin?->id,
            'action' => 'security.admin.funding_limit.updated',
            'meta' => [
                'new_limit' => $request->self_funding_limit,
            ],
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
        ]);

        return response()->json(['status' => true, 'message' => 'Admin security settings updated successfully.']);
    }

    public function updateVerifymeWebhookIps(Request $request)
    {
        $raw = (string) $request->input('verifyme_webhook_ips', '');
        $tokens = preg_split('/[\s,]+/', $raw) ?: [];
        $ips = collect($tokens)
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid IP address: ' . $ip,
                ], 422);
            }
        }

        $old = (string) SystemSetting::get('verifyme_webhook_ips', '');
        $oldIps = collect(preg_split('/[\s,]+/', $old) ?: [])
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $newValue = implode(', ', $ips);
        SystemSetting::put('verifyme_webhook_ips', $newValue, 'security', 'string', 'VerifyMe webhook IP allowlist');

        $admin = Auth::guard('admin')->user();
        AdminAuditLog::create([
            'admin_id' => $admin?->id,
            'action' => 'security.verifyme.ips.updated',
            'meta' => [
                'old_count' => count($oldIps),
                'new_count' => count($ips),
                'added' => array_values(array_diff($ips, $oldIps)),
                'removed' => array_values(array_diff($oldIps, $ips)),
            ],
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
        ]);

        return response()->json(['status' => true, 'message' => 'VerifyMe IP allowlist updated.']);
    }

    public function generateVerifymeWebhookSecret(Request $request)
    {
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return response()->json(['status' => true, 'secret' => $secret]);
    }

    public function updateVerifymeWebhookSecret(Request $request)
    {
        $request->validate([
            'verifyme_webhook_secret' => ['required', 'string', 'min:16', 'max:200'],
        ]);

        $oldSet = (bool) SystemSetting::get('verifyme_webhook_secret', '');
        SystemSetting::put('verifyme_webhook_secret', $request->verifyme_webhook_secret, 'security', 'string', 'VerifyMe webhook signature secret');

        $admin = Auth::guard('admin')->user();
        AdminAuditLog::create([
            'admin_id' => $admin?->id,
            'action' => 'security.verifyme.secret.rotated',
            'meta' => [
                'old_set' => $oldSet,
                'new_set' => true,
            ],
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
        ]);

        return response()->json(['status' => true, 'message' => 'VerifyMe webhook secret updated.']);
    }

    public function updateFeatureToggles(Request $request)
    {
        $features = [
            'bvn_service_enabled',
            'nin_service_enabled',
            'legal_service_enabled',
            'auction_service_enabled',
            'logistics_service_enabled',
            'airtime_data_enabled',
            'education_service_enabled',
            'insurance_service_enabled',
            'maintenance_mode',
        ];

        foreach ($features as $feature) {
            $value = $request->has($feature) ? 'true' : 'false';
            SystemSetting::set($feature, $value, 'features');
        }

        return response()->json(['status' => true, 'message' => 'Feature toggles updated successfully.']);
    }

    public function updatePaymentGateways(Request $request)
    {
        $request->validate([
            'gateways' => 'required|array',
            'gateways.*.id' => 'required|exists:payment_gateways,id',
            'gateways.*.is_active' => 'boolean',
            'gateways.*.priority' => 'integer|min:0',
            'gateways.*.config' => 'nullable|array',
        ]);

        foreach ($request->gateways as $data) {
            $gateway = \App\Models\PaymentGateway::find($data['id']);
            $gateway->update([
                'is_active' => $data['is_active'] ?? false,
                'priority' => $data['priority'] ?? 0,
                'config' => isset($data['config']) ? array_merge($gateway->config ?? [], $data['config']) : $gateway->config,
            ]);
        }

        return response()->json(['status' => true, 'message' => 'Payment gateways updated successfully.']);
    }

    public function updateReferralSettings(Request $request)
    {
        $request->validate([
            'referral_reward_amount' => 'required|numeric|min:0',
        ]);

        \App\Models\SystemSetting::set(
            'referral_reward_enabled',
            $request->has('referral_reward_enabled') ? 'true' : 'false',
            'referrals'
        );

        \App\Models\SystemSetting::set(
            'referral_reward_amount',
            $request->referral_reward_amount,
            'referrals'
        );

        $matrixEnabled = $request->boolean('matrix_enabled');
        SystemSetting::set('matrix_enabled', $matrixEnabled ? 'true' : 'false', 'referrals');

        $depth = $matrixEnabled ? (int) $request->input('matrix_depth', 0) : 0;
        SystemSetting::set('matrix_depth', $depth, 'referrals');

        if ($matrixEnabled) {
            for ($i = 1; $i <= $depth; $i++) {
                $key = 'matrix_level_' . $i . '_percentage';
                if ($request->has($key)) {
                    SystemSetting::set($key, $request->input($key), 'referrals');
                }
            }
        }

        return response()->json(['status' => true, 'message' => 'Referral settings updated successfully.']);
    }

    public function updateKycSettings(Request $request)
    {
        $request->validate([
            'kyc_enabled' => 'required|boolean',
        ]);

        SystemSetting::set('kyc_enabled', $request->kyc_enabled ? 'true' : 'false', 'kyc');

        return response()->json(['status' => true, 'message' => 'KYC settings updated successfully.']);
    }

    public function updateAuctionSettings(Request $request)
    {
        $request->validate([
            'auction_commission_percentage' => 'required|numeric|min:0|max:100',
        ]);

        SystemSetting::set('auction_commission_percentage', $request->auction_commission_percentage, 'auction');

        return response()->json(['status' => true, 'message' => 'Auction settings updated successfully.']);
    }
}

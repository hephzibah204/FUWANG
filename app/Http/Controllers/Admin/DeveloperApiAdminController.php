<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\DeveloperApiRequestLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\DeveloperApi\DeveloperApiCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DeveloperApiAdminController extends Controller
{
    public function index(Request $request, DeveloperApiCatalog $catalog)
    {
        $catalog->ensureDefaults();

        $days = 30;
        $since = now()->subDays($days);

        $hasCustomPricing = Schema::hasColumn('users', 'api_custom_pricing');
        $hasAccessStatus = Schema::hasColumn('users', 'api_access_status');
        $hasAppDetails = Schema::hasColumn('users', 'api_application_details');
        $hasRequestLogs = Schema::hasTable('developer_api_request_logs');

        $baseFilter = function ($q) use ($hasCustomPricing, $hasAccessStatus, $hasAppDetails, $hasRequestLogs) {
            $hasClause = false;
            if ($hasAccessStatus) {
                $q->whereIn('api_access_status', ['pending', 'approved', 'rejected', 'suspended', 'revoked']);
                $hasClause = true;
            }
            if ($hasAppDetails) {
                if ($hasClause) {
                    $q->orWhereNotNull('api_application_details');
                } else {
                    $q->whereNotNull('api_application_details');
                    $hasClause = true;
                }
            }
            if ($hasCustomPricing) {
                if ($hasClause) {
                    $q->orWhereNotNull('api_custom_pricing');
                } else {
                    $q->whereNotNull('api_custom_pricing');
                    $hasClause = true;
                }
            }
            if ($hasClause) {
                $q->orHas('apiTokens');
            } else {
                $q->has('apiTokens');
                $hasClause = true;
            }
            if ($hasRequestLogs) {
                $q->orWhereHas('developerApiRequestLogs');
            }
        };

        $query = User::query()->where($baseFilter);

        // Filter tabs: all, pending, approved, with_tokens, custom_pricing
        $activeFilter = (string) $request->input('developer_filter', 'all');
        if ($activeFilter === 'pending' && $hasAccessStatus) {
            $query->where('api_access_status', 'pending');
        } elseif ($activeFilter === 'approved' && $hasAccessStatus) {
            $query->where('api_access_status', 'approved');
        } elseif ($activeFilter === 'with_tokens') {
            $query->whereHas('apiTokens');
        } elseif ($activeFilter === 'custom_pricing' && $hasCustomPricing) {
            $query->whereNotNull('api_custom_pricing');
        }

        // Search by developer name, email, phone, or website
        $search = trim((string) $request->input('developer_search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search, $hasAppDetails) {
                $q->where('fullname', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('number', 'like', "%{$search}%");
                if ($hasAppDetails) {
                    $q->orWhere('api_application_details->website', 'like', "%{$search}%")
                      ->orWhere('api_application_details->company_name', 'like', "%{$search}%");
                }
            });
        }

        $applications = $query
            ->with(['balance', 'apiTokens' => function ($q) {
                $q->latest();
            }])
            ->withCount([
                'apiTokens as total_api_tokens_count',
                'apiTokens as active_api_tokens_count' => function ($q) {
                    $q->whereNull('revoked_at');
                },
                'developerApiRequestLogs as total_api_requests_count',
            ])
            ->latest()
            ->paginate(20, ['*'], 'applications')
            ->appends($request->only(['developer_filter', 'developer_search']));

        $developerCounts = [
            'all' => User::query()->where($baseFilter)->count(),
            'pending' => $hasAccessStatus ? User::query()->where('api_access_status', 'pending')->count() : 0,
            'approved' => $hasAccessStatus ? User::query()->where('api_access_status', 'approved')->count() : 0,
            'with_tokens' => User::query()->whereHas('apiTokens')->count(),
            'custom_pricing' => $hasCustomPricing ? User::query()->whereNotNull('api_custom_pricing')->count() : 0,
        ];

        $recentUsage = DeveloperApiRequestLog::query()
            ->with(['user:id,fullname,email', 'token:id,name,last_four'])
            ->where('requested_at', '>=', $since)
            ->latest('requested_at')
            ->limit(25)
            ->get();

        $siteUsage = DeveloperApiRequestLog::query()
            ->selectRaw("
                COALESCE(NULLIF(origin_host, ''), NULLIF(referer_host, ''), NULLIF(declared_website, '')) as site,
                COUNT(*) as total_requests,
                COUNT(DISTINCT user_id) as total_users,
                MAX(requested_at) as last_seen
            ")
            ->where('requested_at', '>=', $since)
            ->where(function ($query) {
                $query->whereNotNull('origin_host')
                    ->orWhereNotNull('referer_host')
                    ->orWhereNotNull('declared_website');
            })
            ->groupBy('site')
            ->orderByDesc('total_requests')
            ->limit(15)
            ->get();

        $websiteCount = (int) $siteUsage->pluck('site')->filter()->unique()->count();
        $declaredWebsites = User::query()
            ->where('api_access_status', 'approved')
            ->get()
            ->pluck('api_application_details.website')
            ->filter()
            ->unique()
            ->values();

        $metrics = [
            'approvedDevelopers' => User::where('api_access_status', 'approved')->count(),
            'pendingApplications' => User::where('api_access_status', 'pending')->count(),
            'activeTokens' => ApiToken::query()->whereNull('revoked_at')->count(),
            'requests30d' => DeveloperApiRequestLog::query()->where('requested_at', '>=', $since)->count(),
            'uniqueUsers30d' => DeveloperApiRequestLog::query()->where('requested_at', '>=', $since)->distinct('user_id')->count('user_id'),
            'websiteCount30d' => max($websiteCount, $declaredWebsites->count()),
        ];

        $defaultPricing = [
            'developer_api_nin_price' => 80.0,
            'developer_api_nin_validation_price' => 500.0,
            'developer_api_ipe_clearance_price' => 700.0,
            'developer_api_bvn_basic_price' => 100.0,
            'developer_api_bvn_premium_price' => 500.0,
            'developer_api_cac_price' => 400.0,
            'developer_api_drivers_license_price' => 350.0,
            'developer_api_tin_price' => 200.0,
            'developer_api_voters_card_price' => 250.0,
            'developer_api_phone_price' => 100.0,
            'developer_api_share_code_price' => 80.0,
            'developer_api_selfie_price' => 150.0,
            'developer_api_vtu_airtime_discount' => 2.0,
            'developer_api_vtu_data_discount' => 3.0,
            'developer_api_vtu_cable_fee' => 0.0,
            'developer_api_vtu_electricity_fee' => 0.0,
        ];

        $pricing = [];
        foreach ($defaultPricing as $key => $defaultVal) {
            $val = SystemSetting::get($key, $defaultVal);
            $numeric = (is_numeric($val) && $val !== '') ? (float) $val : $defaultVal;
            if (!str_contains($key, 'fee') && $numeric <= 0 && $defaultVal > 0) {
                $numeric = $defaultVal;
            }
            $pricing[$key] = $numeric;
        }

        $docs = [
            'title' => (string) SystemSetting::get('developer_api_docs_title', 'Developer API Documentation'),
            'intro' => (string) SystemSetting::get('developer_api_docs_intro', 'Integrate your applications with our API using token-based authentication and wallet billing.'),
            'auth' => (string) SystemSetting::get('developer_api_docs_auth', 'Create a token from the developer portal, send it as a Bearer token, and keep sufficient wallet balance for billable endpoints.'),
            'best_practices' => (string) SystemSetting::get('developer_api_docs_best_practices', 'Use server-side requests, rotate tokens periodically, handle 402 and 429 responses, and store your own request references.'),
            'support' => (string) SystemSetting::get('developer_api_docs_support', 'Contact support for approval issues, endpoint access, or commercial onboarding.'),
        ];

        $endpoints = $catalog->all()->groupBy(fn ($endpoint) => $endpoint->group_name ?: 'Other');
        $approveByDefault = filter_var(SystemSetting::get('api_approve_by_default', false), FILTER_VALIDATE_BOOL);

        return view('admin.developer_api.index', compact(
            'applications',
            'recentUsage',
            'siteUsage',
            'metrics',
            'pricing',
            'docs',
            'endpoints',
            'days',
            'approveByDefault',
            'developerCounts',
            'activeFilter',
            'search'
        ));
    }

    public function updateSettings(Request $request)
    {
        $request->validate([
            'api_approve_by_default' => ['nullable', 'boolean'],
            'revert_existing_auto_approved' => ['nullable', 'boolean'],
            'developer_api_daily_spend_cap' => ['nullable', 'numeric', 'min:0'],
        ]);
        if ($request->filled('developer_api_daily_spend_cap')) {
            SystemSetting::set('developer_api_daily_spend_cap_kobo',
                (string) \App\Support\Money::toKobo((float) $request->input('developer_api_daily_spend_cap')),
                'developer_api', 'integer', 'Developer API Default Daily Spend Cap (kobo)');
            Cache::forget('system_setting:developer_api_daily_spend_cap_kobo');
        }

        $val = $request->boolean('api_approve_by_default') ? '1' : '0';
        SystemSetting::set('api_approve_by_default', $val, 'developer_api', 'boolean', 'Approve API Access By Default');
        Cache::forget('system_setting:api_approve_by_default');
        Cache::forget('system_settings_all');
        SystemSetting::clearLocalCache();

        $message = 'Developer API settings updated successfully.';

        if ($val === '0' && $request->boolean('revert_existing_auto_approved')) {
            $updated = User::query()
                ->where('api_access_status', 'approved')
                ->where(function ($q) {
                    $q->whereNull('api_application_details->reviewed_by')
                      ->orWhereNull('api_application_details');
                })
                ->update(['api_access_status' => 'pending']);

            $message .= " Reverted {$updated} unreviewed auto-approved account(s) to Pending Review.";
        }

        return back()->with('success', $message);
    }

    public function updatePricing(Request $request)
    {
        $data = $request->validate([
            'developer_api_nin_price' => ['required', 'numeric', 'min:0'],
            'developer_api_nin_validation_price' => ['required', 'numeric', 'min:0'],
            'developer_api_ipe_clearance_price' => ['required', 'numeric', 'min:0'],
            'developer_api_bvn_basic_price' => ['required', 'numeric', 'min:0'],
            'developer_api_bvn_premium_price' => ['required', 'numeric', 'min:0'],
            'developer_api_cac_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_drivers_license_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_tin_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_voters_card_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_phone_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_share_code_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_selfie_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_vtu_airtime_discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'developer_api_vtu_data_discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'developer_api_vtu_cable_fee' => ['nullable', 'numeric', 'min:0'],
            'developer_api_vtu_electricity_fee' => ['nullable', 'numeric', 'min:0'],
        ]);

        foreach ($data as $key => $value) {
            if ($value !== null && $value !== '') {
                SystemSetting::set($key, (string) $value, 'developer_api', 'number', ucwords(str_replace('_', ' ', $key)));
            }
        }

        Cache::forget('system_settings_all');
        SystemSetting::clearLocalCache();

        return back()->with('success', 'Developer API pricing updated successfully.');
    }

    public function updateUserPricing(Request $request, User $user)
    {
        $data = $request->validate([
            'developer_api_nin_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_nin_validation_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_ipe_clearance_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_bvn_basic_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_bvn_premium_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_cac_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_drivers_license_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_tin_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_voters_card_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_phone_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_share_code_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_selfie_price' => ['nullable', 'numeric', 'min:0'],
            'developer_api_vtu_airtime_discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'developer_api_vtu_data_discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'developer_api_vtu_cable_fee' => ['nullable', 'numeric', 'min:0'],
            'developer_api_vtu_electricity_fee' => ['nullable', 'numeric', 'min:0'],
            'reset_to_default' => ['nullable'],
        ]);

        if ($request->filled('reset_to_default') && (string) $request->reset_to_default === '1') {
            $user->api_custom_pricing = null;
            $user->save();
            return back()->with('success', "Custom API pricing for {$user->email} has been reset to system defaults.");
        }

        $custom = is_array($user->api_custom_pricing) ? $user->api_custom_pricing : [];
        $fields = [
            'developer_api_nin_price',
            'developer_api_nin_validation_price',
            'developer_api_ipe_clearance_price',
            'developer_api_bvn_basic_price',
            'developer_api_bvn_premium_price',
            'developer_api_cac_price',
            'developer_api_drivers_license_price',
            'developer_api_tin_price',
            'developer_api_voters_card_price',
            'developer_api_phone_price',
            'developer_api_share_code_price',
            'developer_api_selfie_price',
            'developer_api_vtu_airtime_discount',
            'developer_api_vtu_data_discount',
            'developer_api_vtu_cable_fee',
            'developer_api_vtu_electricity_fee',
        ];

        foreach ($fields as $field) {
            if ($request->has($field)) {
                $val = $request->input($field);
                if ($val !== null && $val !== '' && is_numeric($val)) {
                    $custom[$field] = (float) $val;
                } else {
                    unset($custom[$field]);
                }
            }
        }

        $user->api_custom_pricing = empty($custom) ? null : $custom;
        $user->save();

        Cache::forget('system_settings_all');

        return back()->with('success', "Custom API pricing for {$user->email} updated successfully.");
    }

    public function updateDocs(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'intro' => ['nullable', 'string', 'max:5000'],
            'auth' => ['nullable', 'string', 'max:5000'],
            'best_practices' => ['nullable', 'string', 'max:5000'],
            'support' => ['nullable', 'string', 'max:5000'],
        ]);

        SystemSetting::set('developer_api_docs_title', $data['title'], 'developer_api', 'string', 'Developer Docs Title');
        SystemSetting::set('developer_api_docs_intro', $data['intro'] ?? '', 'developer_api', 'text', 'Developer Docs Intro');
        SystemSetting::set('developer_api_docs_auth', $data['auth'] ?? '', 'developer_api', 'text', 'Developer Docs Auth');
        SystemSetting::set('developer_api_docs_best_practices', $data['best_practices'] ?? '', 'developer_api', 'text', 'Developer Docs Best Practices');
        SystemSetting::set('developer_api_docs_support', $data['support'] ?? '', 'developer_api', 'text', 'Developer Docs Support');

        return back()->with('success', 'Developer API documentation updated successfully.');
    }

    public function updateEndpoints(Request $request, DeveloperApiCatalog $catalog)
    {
        $catalog->ensureDefaults();

        foreach ($catalog->all() as $endpoint) {
            $enabledKey = 'enabled_' . $endpoint->id;
            $summaryKey = 'summary_' . $endpoint->id;
            $requestKey = 'request_example_' . $endpoint->id;
            $responseKey = 'response_example_' . $endpoint->id;

            $endpoint->is_enabled = $request->boolean($enabledKey);
            $endpoint->docs_summary = $request->input($summaryKey);
            $endpoint->docs_request_example = $request->input($requestKey);
            $endpoint->docs_response_example = $request->input($responseKey);
            $endpoint->save();
        }

        DeveloperApiCatalog::forgetCache();

        return back()->with('success', 'Developer API endpoints updated successfully.');
    }
}


<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ApiCenter;
use App\Models\BvnRetrievalRequest;
use App\Models\CustomApi;
use App\Models\VerificationPrice;
use App\Models\VerificationResult;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\Verification\SmartSwitcherService;
use App\Services\PaidActionService;
use App\Services\VerificationResultService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;

class BVNController extends Controller
{
    /**
     * Display the Consolidated BVN Verification Index Page
     */
    public function index()
    {
        // 1. Load CustomApi Providers for the 3 BVN Modes
        $bvnProviders = CustomApi::where('service_type', 'bvn_verification')->where('status', true)->get();
        $matchProviders = CustomApi::where('service_type', 'bvn_matching')->where('status', true)->get();
        $combinedProviders = CustomApi::where('service_type', 'bvn_nin_phone_verification')->where('status', true)->get();

        // 2. Load legacy fallback ApiCenter credentials (if needed by views)
        $apiCenter = ApiCenter::first();

        // 3. Load Verification History (Vault) for all BVN mode types
        $myResults = VerificationResult::where('user_id', Auth::id())
            ->whereIn('service_type', ['bvn_verification', 'bvn_matching', 'bvn_nin_phone_verification', 'bvn_retrieval'])
            ->latest()
            ->get();

        // 4. Load BVN Retrieval Requests safely
        $retrievalRequests = collect();
        try {
            if (!Schema::hasTable('bvn_retrieval_requests')) {
                Artisan::call('migrate', [
                    '--path' => 'database/migrations/2026_09_29_100000_create_bvn_retrieval_requests_table.php',
                    '--force' => true,
                ]);
            }

            if (Schema::hasTable('bvn_retrieval_requests')) {
                $retrievalRequests = BvnRetrievalRequest::where('user_id', Auth::id())
                    ->latest()
                    ->get();
            }
        } catch (\Throwable $e) {
            Log::warning('BVN retrieval requests table check/migration fallback: ' . $e->getMessage());
            $retrievalRequests = collect();
        }

        // 5. Load Pricing Setup
        $legacyPrice = VerificationPrice::first();
        $prices = [
            'bvn_by_bvn' => $bvnProviders->first()->price ?? ($legacyPrice->bvn_by_bvn ?? 100),
            'basic' => \App\Models\SystemSetting::get('bvn_basic_price', 100),
            'premium' => \App\Models\SystemSetting::get('bvn_premium_price', 500),
            'match' => \App\Models\SystemSetting::get('bvn_match_price', 150),
            'combined' => \App\Models\SystemSetting::get('bvn_nin_phone_price', 250),
            'retrieval' => \App\Models\SystemSetting::get('bvn_retrieval_price', 800),
        ];

        return view('services.identity.bvn', compact(
            'bvnProviders', 'matchProviders', 'combinedProviders', 
            'apiCenter', 'myResults', 'retrievalRequests', 'prices'
        ));
    }

    /**
     * Handle Consolidated BVN Verification (Legacy-First Workflow)
     */
    public function verify(Request $request)
    {
        $expectsJson = $request->expectsJson() || $request->ajax() || $request->wantsJson();

        // Normalise the verification level before validating it, so a value
        // like "Premium" is priced and served as premium, never priced as
        // basic while being served premium data.
        if (is_string($request->input('verification_type'))) {
            $request->merge([
                'verification_type' => strtolower(trim($request->input('verification_type'))),
            ]);
        }

        // Require mode: standard, match, combi
        $request->validate([
            'mode' => ['required', 'string', 'in:standard,match,combi'],
            'number' => ['required', 'string'], // BVN or Phone
            'verification_type' => ['nullable', 'string', 'in:basic,premium'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ], [
            'verification_type.in' => 'Choose a valid verification level.',
        ]);

        $cleanedNumber = preg_replace('/\D/', '', (string) $request->input('number'));
        $request->merge(['number' => $cleanedNumber]);

        $mode = $request->input('mode');
        $user = Auth::user();
        $providerContext = [
            'mode' => $mode,
            'provider_source' => 'unresolved',
            'provider_id' => null,
            'provider_name' => null,
            'provider_identifier' => null,
            'provider_endpoint' => null,
        ];

        // 1. Determine Identity & Price
        list($price, $orderType, $serviceType, $txReference) = $this->determinePricing($request, $mode);

        // A disabled provider must never be selectable, even by a direct
        // request that bypasses the page. Refuse plainly before any debit.
        if ($request->filled('api_provider_id')) {
            $selectedProvider = CustomApi::find($request->api_provider_id);
            $refusal = null;
            if (!$selectedProvider || !$selectedProvider->status) {
                $refusal = 'That verification option is not available right now. Please choose another option or try again shortly.';
            } elseif ($selectedProvider->service_type !== $serviceType) {
                $refusal = 'Selected provider does not support this BVN verification mode.';
            }

            if ($refusal !== null) {
                if ($expectsJson) {
                    return response()->json(['status' => false, 'message' => $refusal], 503);
                }
                return back()->withErrors(['bvn' => $refusal])->withInput();
            }
        }

        // Concurrency lock: prevent rapid double-clicks or duplicate debits
        $bvnNumber = (string) $request->input('number');
        // Canonical identifier, hashed key, TTL beyond the worst
        // provider chain (P2-03).
        $canonicalBvn = \App\Services\IdempotencyService::canonicalIdentifier($bvnNumber);
        $lockKey = "bvn_verify_lock_{$user->id}_{$mode}_" . hash('sha256', $canonicalBvn);
        $lock = Cache::lock($lockKey, 180);

        if (!$lock->get()) {
            $msg = 'A verification request for this BVN is already in progress. Please wait a moment.';
            if ($expectsJson) {
                return response()->json(['status' => false, 'message' => $msg], 429);
            }
            return back()->withErrors(['bvn' => $msg])->withInput();
        }

        try {
            $idemKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
            $paid = app(PaidActionService::class)->run($user, (float) $price, (string) $orderType, (string) $txReference, function () use ($request, $mode, $serviceType, $user, &$providerContext) {
                $provider = null;
                if ($request->filled('api_provider_id')) {
                    $provider = CustomApi::find($request->api_provider_id);
                    if (!$provider || !$provider->status) {
                        throw new \RuntimeException('That verification option is not available right now. Please choose another option or try again shortly.');
                    }
                    if ($provider->service_type !== $serviceType) {
                        throw new \RuntimeException('Selected provider does not support this BVN verification mode.');
                    }
                } else {
                    $provider = CustomApi::where('service_type', $serviceType)->where('status', true)->first();
                }

                if ($provider) {
                    $providerContext = [
                        'mode' => $mode,
                        'provider_source' => 'custom_api',
                        'provider_id' => $provider->id,
                        'provider_name' => $provider->name,
                        'provider_identifier' => $provider->provider_identifier,
                        'provider_endpoint' => $provider->endpoint,
                    ];
                } else {
                    $apiCenter = ApiCenter::first();
                    $activeProvidersCount = CustomApi::where('service_type', $serviceType)->where('status', true)->count();
                    $providerContext = [
                        'mode' => $mode,
                        'provider_source' => 'legacy_api_center',
                        'provider_id' => null,
                        'provider_name' => 'Legacy API',
                        'provider_identifier' => 'legacy',
                        'provider_endpoint' => $apiCenter->dataverify_endpoint_bvn ?? null,
                    ];

                    Log::warning('BVN verification fell back to legacy provider', [
                        'user' => $user->id,
                        'service_type' => $serviceType,
                        'mode' => $mode,
                        'active_custom_providers' => $activeProvidersCount,
                        'requested_api_provider_id' => $request->input('api_provider_id'),
                    ]);
                }

                Log::info('BVN verification provider resolved', array_merge([
                    'user' => $user->id,
                    'service_type' => $serviceType,
                ], $providerContext));

                $response = null;
                if ($provider) {
                    // Call Modern Custom Provider
                    $response = $this->callCustomProvider($provider, $request, $mode);
                    if (!$response['status']) {
                        $classification = SmartSwitcherService::classifyProviderError(
                            $response['message'] ?? '',
                            isset($response['http_status']) ? (int) $response['http_status'] : null,
                            $response['response_code'] ?? null,
                            !empty($response['terminal'])
                        );
                        $isTerminal = $classification['terminal'];
                        $isDataVerifyAlready = DataVerifyClient::isDataVerifyProvider($provider);

                        if (!$isTerminal && !$isDataVerifyAlready) {
                            Log::warning("Custom BVN provider {$provider->name} technical error, attempting legacy fallback: " . ($response['message'] ?? ''));
                            $legacyResponse = $this->callLegacyApi($request, $mode);
                            if ($legacyResponse['status']) {
                                $response = $legacyResponse;
                            }
                        } else {
                            Log::info("Custom BVN provider {$provider->name} returned definitive failure: '" . ($response['message'] ?? '') . "'. Skipping legacy call to prevent API overcharge.");
                        }
                    }
                } else {
                    // Call Legacy Fallback (cURL mirror to BVN script)
                    $response = $this->callLegacyApi($request, $mode);
                }

                // 4. Check Response and Apply Results
                if ($response && $response['status']
                    && \App\Services\Verification\EvidenceGate::bvnEvidence(
                        is_array($response['data'] ?? null) ? $response['data'] : [],
                        (string) $request->number,
                        in_array($mode, ['match', 'combi'], true)
                    )) {
                    $data = $response['data'];
                    
                    // For BVN, try to extract photo and construct safe names
                    $image = $data['photoId'] ?? $data['image'] ?? $data['photo'] ?? null;
                    $bvnData = $data['response'] ?? $data;

                    // 5. Store Verification Result for Vault
                    $result = app(VerificationResultService::class)->create(
                        $user,
                        (string) $serviceType,
                        (string) $request->number,
                        (string) ($provider ? $provider->name : 'NIBSS/Gateway'),
                        array_merge($bvnData, ['photo' => $image]),
                        'success',
                        'BVN'
                    );

                    return [
                        'status' => true,
                        'image' => $image,
                        'bvn' => $bvnData['bvn'] ?? $request->number,
                        'data' => $bvnData,
                        'result_id' => $result->id,
                        'message' => 'BVN verified successfully'
                    ];
                }

                $switcher = app(SmartSwitcherService::class);
                $rawMsg = $switcher->extractProviderMessage($response['message'] ?? null, 'Identity record not found.');
                // One shared gate: technical faults, supplier names
                // and internals never reach the customer; a plain
                // result about their own record still does.
                throw new \Exception($switcher->customerSafeMessage($rawMsg));
            }, $idemKey !== '' ? $idemKey : null, ['mode' => $mode, 'identifier' => $canonicalBvn]);

            if (!$paid['ok']) {
                Log::error('BVN Verification Failed: ' . $paid['message'], array_merge([
                    'user' => $user->id,
                    'service_type' => $serviceType,
                    'number' => (string) $request->input('number'),
                ], $providerContext));

                if ($expectsJson) {
                    return response()->json(['status' => false, 'message' => $paid['message']]);
                }

                return back()
                    ->withErrors(['bvn' => $paid['message']])
                    ->withInput();
            }

            if ($expectsJson) {
                return response()->json($paid['result']);
            }

            return redirect()
                ->route('services.bvn')
                ->with('status', $paid['result']['message'] ?? 'BVN verified successfully.')
                ->with('bvn_active_panel', 'vault');
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Determine Pricing based on Mode and System Settings
     */
    private function determinePricing(Request $request, $mode)
    {
        $price = 100; // Default fallback
        $orderType = 'BVN Verification';
        $serviceType = 'bvn_verification';
        $txReference = 'BVN';

        if ($mode === 'standard') {
            // The level is validated in verify(); anything that is not an
            // explicit premium request is priced and served as basic. The
            // normalised value is merged back so every later step uses the
            // exact level that was priced.
            $type = strtolower(trim((string) $request->input('verification_type', 'basic')));
            if (!in_array($type, ['basic', 'premium'], true)) {
                $type = 'basic';
            }
            $request->merge(['verification_type' => $type]);

            $price = $type === 'premium'
                ? \App\Models\SystemSetting::get('bvn_premium_price', 500)
                : \App\Models\SystemSetting::get('bvn_basic_price', 100);
            
            $orderType = 'BVN Lookup (' . ucfirst($type) . ')';
            $serviceType = 'bvn_verification';
        } 
        elseif ($mode === 'match') {
            $price = \App\Models\SystemSetting::get('bvn_match_price', 150);
            $orderType = 'BVN Identity Match';
            $serviceType = 'bvn_matching';
            $txReference = 'BVNMATCH';
            
            // Validate match specific fields
            $request->validate([
                'firstname' => 'required|string',
                'lastname' => 'required|string'
            ]);
        } 
        elseif ($mode === 'combi') {
            $price = \App\Models\SystemSetting::get('bvn_nin_phone_price', 250);
            $orderType = 'Combined BVN/NIN/Phone Lookup';
            $serviceType = 'bvn_nin_phone_verification';
            $txReference = 'COMBINED';
            
            // Validate combi specific fields
            $request->validate([
                'id_type' => 'required|in:nin,bvn,frsc'
            ]);
        }

        return [$price, $orderType, $serviceType, $txReference];
    }

    /**
     * Call Laravel CustomApi Provider using HTTP client
     */
    private function callCustomProvider($provider, Request $request, $mode)
    {
        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            if ($mode !== 'standard') {
                return [
                    'status' => false,
                    'message' => 'Selected mode is not supported for BVN.',
                ];
            }

            $type = $request->input('verification_type', 'basic');
            if (!in_array($type, ['basic', 'premium'], true)) {
                $type = 'basic';
            }

            $client = new DataVerifyClient($provider);
            $result = $client->verifyBvn((string) $request->number, $type);

            return [
                'status' => $result['ok'],
                'data' => $result['data'],
                'message' => $result['message'],
                'terminal' => !empty($result['terminal']),
                'http_status' => $result['http_status'] ?? null,
                'response_code' => $result['response_code'] ?? null,
            ];
        }

        $payload = [];
        $url = rtrim($provider->endpoint, '/') . '/' . urlencode($request->number);
        $headers = is_array($provider->headers) ? $provider->headers : [];

        // Build Payload depending on Mode
        if ($mode === 'standard') {
            $typeKey = $request->input('verification_type', 'basic');
            if (!in_array($typeKey, ['basic', 'premium'], true)) {
                $typeKey = 'basic';
            }
            $typeConfig = $provider->verificationTypes()->where('status', true)->where('type_key', $typeKey)->first();
            
            $payload = [
                'firstname' => $request->firstname ?? '',
                'lastname' => $request->lastname ?? '',
                'dob' => $request->dob ?? '',
            ];

            if ($typeConfig && is_array($typeConfig->meta)) {
                $payload = array_merge($payload, (array) ($typeConfig->meta['payload'] ?? []));
                $extraHeaders = (array) ($typeConfig->meta['headers'] ?? []);
                if (!empty($extraHeaders)) {
                    $headers = array_merge($headers, $extraHeaders);
                }
                $query = (array) ($typeConfig->meta['query'] ?? []);
                if (!empty($query)) {
                    $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
                }
            } else {
                if (in_array($typeKey, ['basic', 'premium'])) {
                    $url .= '?type=' . $typeKey;
                }
            }
        } 
        elseif ($mode === 'match') {
            $payload = [
                'firstname' => $request->firstname,
                'lastname' => $request->lastname,
            ];
            if ($request->filled('dob')) {
                $payload['dob'] = $request->dob;
            }
        } 
        elseif ($mode === 'combi') {
            $payload = [
                'id_type' => $request->id_type,
            ];
        }

        // Retry config
        $timeout = (int) ($provider->timeout_seconds ?? 60);
        $retryCount = (int) ($provider->retry_count ?? 1);
        $retryDelayMs = (int) ($provider->retry_delay_ms ?? 100);

        $http = Http::timeout($timeout)->withHeaders($headers);
        $response = null;

        for ($attempt = 0; $attempt <= $retryCount; $attempt++) {
            try {
                if ($mode === 'combi' || !empty($payload)) {
                    $response = $http->post($url, $payload);
                } else {
                    $response = $http->get($url);
                }

                if ($response->successful()) {
                    break;
                }
            } catch (\Exception $e) {
                // If this is the last attempt, just let it fail naturally
                Log::warning("BVN Provider Attempt {$attempt} failed: " . $e->getMessage());
            }

            if ($attempt < $retryCount && $retryDelayMs > 0) {
                usleep($retryDelayMs * 1000);
            }
        }

        $json = $response ? $response->json() : null;
        $statusWord = is_array($json) ? strtolower(trim((string) ($json['status'] ?? ''))) : '';
        $explicitSuccess = is_array($json)
            && (($json['status'] ?? null) === true || ($json['success'] ?? null) === true
                || in_array($statusWord, ['success', 'successful', 'completed'], true))
            && ($json['success'] ?? null) !== false;
        if ($response && $response->successful() && $explicitSuccess
            && \App\Services\Verification\EvidenceGate::bvnEvidence($json, (string) $request->number, in_array($mode, ['match', 'combi'], true))) {
            return [
                'status' => true,
                'data' => $json['data'] ?? $json
            ];
        }

        return [
            'status' => false,
            'message' => app(SmartSwitcherService::class)->extractProviderMessage(
                is_array($json) ? ($json['message'] ?? $json['error'] ?? $json['detail'] ?? null) : null,
                'Verification failed'
            ),
            'http_status' => $response ? $response->status() : null,
            'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null,
        ];
    }

    /**
     * Fallback to Legacy API logic (mirroring bvn_api.php)
     */
    private function callLegacyApi(Request $request, $mode)
    {
        $apiCenter = ApiCenter::first();
        if (!$apiCenter) {
            return ['status' => false, 'message' => 'Legacy API Center not configured.'];
        }

        $apiKey = $apiCenter->dataverify_api_key;
        $endpoint = DataVerifyClient::normalizeDomain((string) $apiCenter->dataverify_endpoint_bvn);

        if (!$endpoint || !$apiKey) {
            return ['status' => false, 'message' => 'Legacy BVN endpoint not configured.'];
        }

        // The legacy endpoint is a single configured URL. For a standard
        // check, point it at the level that was paid for, so a basic
        // payment is never served from the premium endpoint.
        if ($mode === 'standard') {
            $type = $request->input('verification_type', 'basic');
            $target = $type === 'premium' ? 'bvn_premium.php' : 'bvn_standard.php';
            $endpoint = preg_replace('#/bvn_(premium|standard)(\.php)?$#i', '/' . $target, rtrim($endpoint, '/')) ?? $endpoint;
        }

        if (str_contains(strtolower((string) $endpoint), '/bvn_slip/')) {
            Log::warning('Legacy BVN endpoint appears to be a slip endpoint', [
                'endpoint' => $endpoint,
                'expected' => 'A BVN verification endpoint, not a slip/pdf endpoint.',
            ]);
        }

        $payload = [
            'api_key' => $apiKey,
            'bvn' => $request->number,
        ];

        if ($mode === 'match') {
            $payload['firstname'] = $request->firstname;
            $payload['lastname'] = $request->lastname;
            if ($request->filled('dob')) {
                $payload['dob'] = $request->dob;
            }
        } elseif ($mode === 'combi') {
            $payload['id_type'] = $request->id_type;
        }

        Log::info('Legacy BVN outbound request', [
            'mode' => $mode,
            'endpoint' => $endpoint,
            'payload' => array_merge($payload, [
                'api_key' => $this->maskApiKey((string) $apiKey),
            ]),
        ]);

        try {
            $http = Http::timeout(45)->asJson()->post($endpoint, $payload);
        } catch (\Throwable $e) {
            Log::warning('Legacy BVN API call failed', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return ['status' => false, 'message' => 'Legacy verification provider unavailable.'];
        }

        Log::info('Legacy BVN upstream response', [
            'mode' => $mode,
            'endpoint' => $endpoint,
            'http_status' => $http->status(),
            'response_body' => $http->body(),
        ]);

        if ($http->successful()) {
            $resData = $http->json();
            $status = $resData['status'] ?? null;
            $responseCode = (string) ($resData['response_code'] ?? '');
            $isSuccessStatus = $status === true || strtolower((string) $status) === 'success' || $responseCode === '00' || $responseCode === '0';

            if ($isSuccessStatus && isset($resData['data']) && is_array($resData['data'])) {
                return [
                    'status' => true,
                    'data' => $resData['data'],
                ];
            }

            // Some providers wrap the actual payload under user_data.data.
            if ($isSuccessStatus && isset($resData['user_data']['data']) && is_array($resData['user_data']['data'])) {
                return [
                    'status' => true,
                    'data' => $resData['user_data']['data'],
                ];
            }

            if ($isSuccessStatus && isset($resData['user_data']) && is_array($resData['user_data'])) {
                return [
                    'status' => true,
                    'data' => $resData['user_data'],
                ];
            }

            return [
                'status' => false,
                'message' => app(SmartSwitcherService::class)->extractProviderMessage(
                    is_array($resData) ? ($resData['message'] ?? $resData['error'] ?? null) : null,
                    'BVN record not found for the details provided.'
                ),
                'http_status' => $http->status(),
                'response_code' => is_array($resData) ? ($resData['response_code'] ?? $resData['code'] ?? null) : null,
            ];
        }

        $resData = $http->json();
        return [
            'status' => false,
            'message' => app(SmartSwitcherService::class)->extractProviderMessage(
                is_array($resData) ? ($resData['message'] ?? $resData['error'] ?? null) : null,
                'Verification failed. HTTP ' . $http->status()
            ),
            'http_status' => $http->status(),
            'response_code' => is_array($resData) ? ($resData['response_code'] ?? $resData['code'] ?? null) : null,
        ];
    }

    private function maskApiKey(string $value): string
    {
        $value = trim($value);
        $len = strlen($value);
        if ($len <= 6) {
            return str_repeat('*', max($len, 1));
        }

        return substr($value, 0, 3) . str_repeat('*', $len - 6) . substr($value, -3);
    }

    /**
     * Submit BVN Retrieval Request (Async 24h SLA)
     */
    public function submitRetrieval(Request $request)
    {
        $expectsJson = $request->expectsJson() || $request->ajax() || $request->wantsJson();

        $request->validate([
            'phone' => ['required', 'string', 'min:10', 'max:20'],
            'full_name' => ['required', 'string', 'min:3', 'max:190'],
            'dob' => ['nullable', 'string', 'max:30'],
        ]);

        $user = Auth::user();
        $phone = trim((string) $request->input('phone'));
        $fullName = trim((string) $request->input('full_name'));
        $dob = $request->filled('dob') ? trim((string) $request->input('dob')) : null;

        $price = (float) \App\Models\SystemSetting::get('bvn_retrieval_price', 800);
        $orderType = 'BVN Retrieval Request';
        $txReference = 'BVNRET';

        if (!Schema::hasTable('bvn_retrieval_requests')) {
            try {
                Artisan::call('migrate', [
                    '--path' => 'database/migrations/2026_09_29_100000_create_bvn_retrieval_requests_table.php',
                    '--force' => true,
                ]);
            } catch (\Throwable $e) {
                Log::error('Auto-migration for bvn_retrieval_requests failed: ' . $e->getMessage());
            }

            if (!Schema::hasTable('bvn_retrieval_requests')) {
                $errMsg = 'BVN retrieval service is temporarily unavailable. Please try again shortly.';
                return $expectsJson
                    ? response()->json(['status' => false, 'message' => $errMsg])
                    : back()->withErrors(['bvn_retrieval' => $errMsg])->withInput();
            }
        }

        $paid = app(PaidActionService::class)->run(
            $user,
            $price,
            $orderType,
            $txReference,
            function ($txId) use ($phone, $fullName, $dob, $user, $price) {
                // Find custom provider if any, else default DataVerifyClient
                $provider = CustomApi::where('service_type', 'bvn_retrieval')->where('status', true)->first()
                    ?? CustomApi::where('provider_identifier', 'like', '%dataverify%')->where('status', true)->first();

                $client = new DataVerifyClient($provider);
                $submitRes = $client->submitBvnRetrieval($phone, $fullName, $dob);

                if (!$submitRes['ok']) {
                    $switcher = app(SmartSwitcherService::class);
                    throw new \Exception($switcher->customerSafeMessage(
                        $switcher->extractProviderMessage($submitRes['message'] ?? null, 'BVN retrieval submission failed.')
                    ));
                }

                $retrieval = BvnRetrievalRequest::create([
                    'user_id' => $user->id,
                    'phone_number' => $phone,
                    'full_name' => $fullName,
                    'dob' => $dob,
                    'transaction_id' => $txId,
                    'provider_transaction_id' => $submitRes['provider_transaction_id'] ?? null,
                    'provider' => 'dataverify',
                    'amount' => $price,
                    'status' => 'pending',
                    'provider_response' => $submitRes['data'] ?? [],
                ]);

                return [
                    'retrieval_id' => $retrieval->id,
                    'transaction_id' => $txId,
                    'provider_transaction_id' => $retrieval->provider_transaction_id,
                    'phone_number' => $phone,
                    'full_name' => $fullName,
                    'message' => 'BVN Retrieval request submitted successfully! Most requests are completed within 24 hours. Check back anytime to view your result.',
                ];
            }
        );

        if (!$paid['ok']) {
            Log::error('BVN Retrieval Submission Failed: ' . $paid['message'], [
                'user' => $user->id,
                'phone' => $phone,
                'full_name' => $fullName,
            ]);

            if ($expectsJson) {
                return response()->json(['status' => false, 'message' => $paid['message']]);
            }

            return back()
                ->withErrors(['bvn_retrieval' => $paid['message']])
                ->withInput();
        }

        if ($expectsJson) {
            return response()->json([
                'status' => true,
                'message' => $paid['result']['message'],
                'data' => $paid['result'],
            ]);
        }

        return redirect()
            ->route('services.bvn')
            ->with('status', $paid['result']['message'])
            ->with('bvn_active_panel', 'retrieve');
    }

    /**
     * Check Status of a BVN Retrieval Request
     */
    public function checkRetrievalStatus(Request $request, $id)
    {
        $expectsJson = $request->expectsJson() || $request->ajax() || $request->wantsJson();
        $user = Auth::user();

        if (!Schema::hasTable('bvn_retrieval_requests')) {
            $errMsg = 'BVN retrieval records are temporarily unavailable.';
            return $expectsJson
                ? response()->json(['status' => false, 'message' => $errMsg])
                : back()->with('error', $errMsg);
        }

        $retrieval = BvnRetrievalRequest::where('user_id', $user->id)->findOrFail($id);

        if ($retrieval->isCompleted()) {
            $msg = 'BVN Retrieval already completed: ' . $retrieval->retrieved_bvn;
            if ($expectsJson) {
                return response()->json(['status' => true, 'state' => 'completed', 'bvn' => $retrieval->retrieved_bvn, 'message' => $msg]);
            }
            return back()->with('status', $msg)->with('bvn_active_panel', 'retrieve');
        }

        if ($retrieval->isRefunded()) {
            $msg = 'This request was resolved as not found and your wallet has been refunded.';
            if ($expectsJson) {
                return response()->json(['status' => false, 'state' => 'refunded', 'message' => $msg]);
            }
            return back()->with('status', $msg)->with('bvn_active_panel', 'retrieve');
        }

        // Only the reference the provider issued can be checked
        // with the provider. Probing it with our local wallet
        // reference burns quota and can never match (P2-38).
        $providerTxId = trim((string) ($retrieval->provider_transaction_id ?? ''));
        if ($providerTxId === '') {
            $msg = 'Your BVN retrieval request is still being processed. Please check back soon.';
            if ($expectsJson) {
                return response()->json(['status' => true, 'state' => 'pending', 'message' => $msg]);
            }
            return back()->with('status', $msg)->with('bvn_active_panel', 'retrieve');
        }

        $provider = CustomApi::where('service_type', 'bvn_retrieval')->where('status', true)->first()
            ?? CustomApi::where('provider_identifier', 'like', '%dataverify%')->where('status', true)->first();

        $client = new DataVerifyClient($provider);
        $statusRes = $client->checkBvnRetrievalStatus($providerTxId);

        if ($statusRes['status'] === 'completed' && !empty($statusRes['bvn'])) {
            $bvn = $statusRes['bvn'];
            $retrieval->update([
                'status' => 'completed',
                'retrieved_bvn' => $bvn,
                'completed_at' => now(),
                'provider_response' => $statusRes['data'] ?? [],
            ]);

            // Save to Vault. Only claim it in the reply if it saved.
            $savedToVault = false;
            try {
                app(VerificationResultService::class)->create(
                    $user,
                    'bvn_retrieval',
                    $bvn,
                    'DataVerify BVN Retrieval',
                    array_merge((array) ($statusRes['data'] ?? []), [
                        'phone_number' => $retrieval->phone_number,
                        'full_name' => $retrieval->full_name,
                        'dob' => $retrieval->dob,
                        'bvn' => $bvn,
                    ]),
                    'success',
                    'BVNRET'
                );
                $savedToVault = true;
            } catch (\Throwable $e) {
                Log::warning('Failed creating vault record for BVN retrieval: ' . $e->getMessage());
            }

            $successMsg = "BVN successfully retrieved: {$bvn}!" . ($savedToVault ? " It has also been saved to your vault." : " It could not be saved to your vault, so keep a copy of it.");
            if ($expectsJson) {
                return response()->json([
                    'status' => true,
                    'state' => 'completed',
                    'bvn' => $bvn,
                    'message' => $successMsg,
                ]);
            }

            return redirect()
                ->route('services.bvn')
                ->with('status', $successMsg)
                ->with('bvn_active_panel', 'retrieve');
        }

        if ($statusRes['status'] === 'not_found' || !empty($statusRes['refund'])) {
            // Refund through the one refund path and only claim it
            // when the credit verifiably posted. On failure the
            // request stays pending so a later check retries, and
            // admins are alerted by the wallet service (P1-14).
            $refund = app(\App\Services\WalletService::class)->failAndRefundDetailed(
                $user,
                (float) $retrieval->amount,
                'BVN Retrieval Not Found',
                (string) $retrieval->transaction_id
            );

            if (!$refund['ok']) {
                $retrieval->update([
                    'failure_reason' => $statusRes['message'] ?? 'BVN record not found for this phone and name.',
                    'provider_response' => $statusRes['data'] ?? [],
                ]);
                $msg = 'BVN record was not found for this phone and name. Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.';
                if ($expectsJson) {
                    return response()->json(['status' => false, 'state' => 'pending', 'message' => $msg]);
                }
                return redirect()->route('services.bvn')->with('error', $msg)->with('bvn_active_panel', 'retrieve');
            }

            $retrieval->update([
                'status' => 'refunded',
                'failure_reason' => $statusRes['message'] ?? 'BVN record not found for this phone and name.',
                'refunded_at' => now(),
                'provider_response' => $statusRes['data'] ?? [],
            ]);

            $refundMsg = "BVN record was not found for this phone and name. ₦" . number_format($retrieval->amount, 2) . " has been automatically refunded to your wallet.";
            if ($expectsJson) {
                return response()->json([
                    'status' => false,
                    'state' => 'refunded',
                    'message' => $refundMsg,
                ]);
            }

            return redirect()
                ->route('services.bvn')
                ->with('status', $refundMsg)
                ->with('bvn_active_panel', 'retrieve');
        }

        // Still pending
        $pendingMsg = 'Your BVN retrieval request is still being processed by the provider (usually completed within 24 hours). Please check back soon.';
        if ($expectsJson) {
            return response()->json([
                'status' => true,
                'state' => 'pending',
                'message' => $pendingMsg,
            ]);
        }

        return redirect()
            ->route('services.bvn')
            ->with('status', $pendingMsg)
            ->with('bvn_active_panel', 'retrieve');
    }

    public function isTerminalIdentityError(string $message): bool
    {
        // One shared classifier (P2-21); no local phrase list.
        return SmartSwitcherService::classifyProviderError($message)['terminal'];
    }
}

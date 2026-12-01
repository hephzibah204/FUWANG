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

        $retrievalMode = strtolower((string) \App\Models\SystemSetting::get('bvn_retrieval_mode', 'instant')) === 'async'
            ? 'async'
            : 'instant';

        return view('services.identity.bvn', compact(
            'bvnProviders', 'matchProviders', 'combinedProviders',
            'apiCenter', 'myResults', 'retrievalRequests', 'prices', 'retrievalMode'
        ));
    }

    /**
     * Handle Consolidated BVN Verification (Legacy-First Workflow)
     */
    public function verify(Request $request)
    {
        $expectsJson = $request->expectsJson() || $request->ajax() || $request->wantsJson();

        // Require mode: standard, match, combi
        $request->validate([
            'mode' => ['required', 'string', 'in:standard,match,combi'],
            'number' => ['required', 'string'], // BVN or Phone
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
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

        // Concurrency lock: prevent rapid double-clicks or duplicate debits
        $bvnNumber = (string) $request->input('number');
        $lockKey = "bvn_verify_lock_{$user->id}_{$mode}_" . md5(trim($bvnNumber));
        $lock = Cache::lock($lockKey, 20);

        if (!$lock->get()) {
            $msg = 'A verification request for this BVN is already in progress. Please wait a moment.';
            if ($expectsJson) {
                return response()->json(['status' => false, 'message' => $msg], 429);
            }
            return back()->withErrors(['bvn' => $msg])->withInput();
        }

        try {
            $paid = app(PaidActionService::class)->run($user, (float) $price, (string) $orderType, (string) $txReference, function () use ($request, $mode, $serviceType, $user, &$providerContext) {
                $provider = null;
                if ($request->filled('api_provider_id')) {
                    $provider = CustomApi::find($request->api_provider_id);
                    if ($provider && $provider->service_type !== $serviceType) {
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
                        $isTerminal = $this->isTerminalIdentityError((string) ($response['message'] ?? ''));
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
                if ($response && $response['status']) {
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

                $rawMsg = (string) ($response['message'] ?? 'Identity record not found.');
                $lower = strtolower($rawMsg);
                if (str_contains($lower, 'curl error') || str_contains($lower, 'could not resolve host') || str_contains($lower, 'connection timed out') || str_contains($lower, 'failed to connect') || str_contains($lower, 'sqlstate')) {
                    $rawMsg = 'Verification service is temporarily unavailable. Please try again shortly.';
                }
                throw new \Exception($rawMsg);
            });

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
            $type = $request->input('verification_type', 'basic'); // basic or premium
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
                    'message' => 'Selected mode is not supported by DataVerify for BVN.',
                ];
            }

            $client = new DataVerifyClient($provider);
            $result = $client->verifyBvn((string) $request->number, (string) $request->input('verification_type', ''));

            return [
                'status' => $result['ok'],
                'data' => $result['data'],
                'message' => $result['message'],
            ];
        }

        $payload = [];
        $url = rtrim($provider->endpoint, '/') . '/' . urlencode($request->number);
        $headers = is_array($provider->headers) ? $provider->headers : [];

        // Build Payload depending on Mode
        if ($mode === 'standard') {
            $typeKey = $request->input('verification_type', 'basic');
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

        if ($response && $response->successful() && (isset($response['status']) && $response['status'] === 'success' || isset($response['data']))) {
            return [
                'status' => true,
                'data' => $response->json()['data'] ?? $response->json()
            ];
        }

        return [
            'status' => false,
            'message' => $response['message'] ?? 'Provider Error'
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

            if (isset($resData['data']) && is_array($resData['data'])) {
                return [
                    'status' => true,
                    'data' => $resData['data'],
                ];
            }

            return [
                'status' => false,
                'message' => $resData['message'] ?? 'Legacy BVN API returned an unrecognized response.',
            ];
        }

        return [
            'status' => false,
            'message' => 'Legacy BVN API returned an error: ' . $http->status(),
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
     * Submit BVN Retrieval Request.
     *
     * Default mode is "instant" (SystemSetting bvn_retrieval_mode):
     * one synchronous DataVerify call returns the BVN in seconds.
     * Setting the mode to "async" restores the original queued flow
     * (submit now, poll for up to 24 hours).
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

                // Instant mode (default): the BVN comes back in the
                // same call. The queued flow below stays available by
                // setting bvn_retrieval_mode to "async".
                if (strtolower((string) \App\Models\SystemSetting::get('bvn_retrieval_mode', 'instant')) !== 'async') {
                    return $this->submitRetrievalInstant($client, $txId, $phone, $fullName, $dob, $user, $price);
                }

                $submitRes = $client->submitBvnRetrieval($phone, $fullName, $dob);

                if (!$submitRes['ok']) {
                    throw new \Exception($submitRes['message'] ?? 'BVN Retrieval submission failed.');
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
     * Instant-mode BVN retrieval, run inside the PaidActionService
     * debit. Returning normally keeps the payment; throwing refunds
     * the wallet automatically, so the "not found" branch records
     * the refunded request first and then throws, exactly mirroring
     * how the poller settles a not-found queued request.
     */
    private function submitRetrievalInstant(DataVerifyClient $client, string $txId, string $phone, string $fullName, ?string $dob, $user, float $price): array
    {
        $res = $client->retrieveBvnInstant($phone, $fullName);
        $providerTxId = $res['provider_transaction_id'] ?? null;

        if (($res['status'] ?? null) === 'completed' && !empty($res['bvn'])) {
            $bvn = (string) $res['bvn'];

            $retrieval = BvnRetrievalRequest::create([
                'user_id' => $user->id,
                'phone_number' => $phone,
                'full_name' => $fullName,
                'dob' => $dob,
                'transaction_id' => $txId,
                'provider_transaction_id' => $providerTxId,
                'provider' => 'dataverify',
                'amount' => $price,
                'status' => 'completed',
                'retrieved_bvn' => $bvn,
                'completed_at' => now(),
                'provider_response' => $res['data'] ?? [],
            ]);

            try {
                app(VerificationResultService::class)->create(
                    $user,
                    'bvn_retrieval',
                    $bvn,
                    'DataVerify BVN Retrieval',
                    array_merge((array) ($res['data'] ?? []), [
                        'phone_number' => $phone,
                        'full_name' => $fullName,
                        'dob' => $dob,
                        'bvn' => $bvn,
                    ]),
                    'success',
                    'BVNRET'
                );
            } catch (\Throwable $e) {
                Log::warning('Failed creating vault record for instant BVN retrieval: ' . $e->getMessage());
            }

            return [
                'retrieval_id' => $retrieval->id,
                'transaction_id' => $txId,
                'provider_transaction_id' => $providerTxId,
                'phone_number' => $phone,
                'full_name' => $fullName,
                'bvn' => $bvn,
                'state' => 'completed',
                'message' => "BVN successfully retrieved: {$bvn}! It has also been saved to your vault.",
            ];
        }

        if (($res['status'] ?? null) === 'not_found') {
            BvnRetrievalRequest::create([
                'user_id' => $user->id,
                'phone_number' => $phone,
                'full_name' => $fullName,
                'dob' => $dob,
                'transaction_id' => $txId,
                'provider_transaction_id' => $providerTxId,
                'provider' => 'dataverify',
                'amount' => $price,
                'status' => 'refunded',
                'failure_reason' => $res['message'] ?? 'BVN record not found for this phone and name.',
                'refunded_at' => now(),
                'provider_response' => $res['data'] ?? [],
            ]);

            throw new \Exception('No BVN was found for this phone number and name. The payment has been refunded to your wallet.');
        }

        if (($res['status'] ?? null) === 'pending' && $providerTxId) {
            $retrieval = BvnRetrievalRequest::create([
                'user_id' => $user->id,
                'phone_number' => $phone,
                'full_name' => $fullName,
                'dob' => $dob,
                'transaction_id' => $txId,
                'provider_transaction_id' => $providerTxId,
                'provider' => 'dataverify',
                'amount' => $price,
                'status' => 'pending',
                'provider_response' => $res['data'] ?? [],
            ]);

            return [
                'retrieval_id' => $retrieval->id,
                'transaction_id' => $txId,
                'provider_transaction_id' => $providerTxId,
                'phone_number' => $phone,
                'full_name' => $fullName,
                'state' => 'pending',
                'message' => 'Your BVN search is still finishing at the provider. It completes automatically, usually within a few minutes. Check back shortly to view your result.',
            ];
        }

        // Provider error (unavailable, insufficient provider balance,
        // bad key) or a pending answer with nothing to poll: refund
        // via the PaidActionService exception path, leaving no
        // dangling request behind.
        throw new \Exception($res['message'] ?? 'BVN Retrieval submission failed.');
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

        $providerTxId = $retrieval->provider_transaction_id ?: $retrieval->transaction_id;
        $provider = CustomApi::where('service_type', 'bvn_retrieval')->where('status', true)->first()
            ?? CustomApi::where('provider_identifier', 'like', '%dataverify%')->where('status', true)->first();

        $client = new DataVerifyClient($provider);
        $statusRes = DataVerifyClient::isInstantBvnTransactionId($providerTxId)
            ? $client->checkBvnRetrievalInstantStatus($providerTxId)
            : $client->checkBvnRetrievalStatus($providerTxId);

        if ($statusRes['status'] === 'completed' && !empty($statusRes['bvn'])) {
            $bvn = $statusRes['bvn'];
            $retrieval->update([
                'status' => 'completed',
                'retrieved_bvn' => $bvn,
                'completed_at' => now(),
                'provider_response' => $statusRes['data'] ?? [],
            ]);

            // Save to Vault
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
            } catch (\Throwable $e) {
                Log::warning('Failed creating vault record for BVN retrieval: ' . $e->getMessage());
            }

            $successMsg = "BVN successfully retrieved: {$bvn}! It has also been saved to your vault.";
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
            // Auto refund
            $refundTxId = 'RF-' . $retrieval->transaction_id;
            try {
                app(\App\Services\WalletService::class)->credit(
                    $user,
                    (float) $retrieval->amount,
                    'Refund – BVN Retrieval Not Found (' . $retrieval->phone_number . ')',
                    $refundTxId
                );
            } catch (\Throwable $e) {
                Log::error('Auto-refund failed for BVN retrieval #' . $retrieval->id . ': ' . $e->getMessage());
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
        $pendingMsg = 'Your BVN retrieval request is still being processed by the provider. Please check back soon.';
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
        $lower = strtolower($message);
        $patterns = [
            'invalid bvn', 'bvn not found', 'no record found', 'record not found',
            'record does not exist', 'identity not found', 'data not found',
            'user not found', 'not found in database', 'does not match'
        ];
        foreach ($patterns as $p) {
            if (str_contains($lower, $p)) {
                return true;
            }
        }
        return false;
    }
}

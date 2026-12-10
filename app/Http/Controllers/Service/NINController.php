<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use App\Services\PhotoComplianceFilter;
use App\Services\VuvaaStatusMapper;
use Illuminate\Http\Request;
use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\VerificationPrice;
use App\Models\VerificationResult;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\PaidActionService;
use App\Services\Vuvaa\VuvaaClient;
use App\Services\VerificationResultService;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class NINController extends Controller
{
    private const VUVAA_MODES = ['nin', 'selfie', 'share_code', 'requery'];

    public function suiteIndex()
    {
        $user = Auth::user();
        $suitePrices = \App\Services\Pricing\PriceResolverService::getNinSuitePrices($user);
        $isAgent = \App\Services\Pricing\PriceResolverService::isEligibleAgent($user);

        return view('services.identity.nin_suite', compact('suitePrices', 'isAgent'));
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $isAgent = \App\Services\Pricing\PriceResolverService::isEligibleAgent($user);
        $legacyPricing = VerificationPrice::first();

        try {
            $this->ensureDefaultNinProviders();
            SmartSwitcherService::revertVuvaaToDemo();

            $ninProviders = CustomApi::whereIn('service_type', ['nin', 'nin_verification', 'nin_face_verification', 'nin_validation', 'validation', 'identity'])
                                ->where('status', true)
                                ->orderBy('priority', 'asc')
                                ->get();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('NINController: failed initializing providers: ' . $e->getMessage());
            $ninProviders = CustomApi::whereIn('service_type', ['nin', 'nin_verification', 'nin_face_verification', 'nin_validation', 'validation', 'identity'])
                                ->where('status', true)
                                ->orderBy('priority', 'asc')
                                ->get();
        }

        $providerModes = $ninProviders->mapWithKeys(function ($provider) {
            $modes = is_array($provider->supported_modes) ? $provider->supported_modes : [];
            if (VuvaaClient::isVuvaaProvider($provider)) {
                $modes = self::VUVAA_MODES;
            } elseif (empty($modes)) {
                $modes = $provider->service_type === 'nin_face_verification'
                    ? ['selfie']
                    : ['nin', 'phone', 'demographic', 'tracking', 'vnin'];
            }
            if ((string) $provider->provider_identifier === 'robosttech') {
                $modes = array_values(array_unique(array_merge($modes, ['validation', 'validation_status'])));
            }
            return [$provider->id => $modes];
        });

        $prices = [
            'nin' => \App\Services\Pricing\PriceResolverService::resolve($user, 'nin', 200),
            'phone' => \App\Services\Pricing\PriceResolverService::resolve($user, 'phone', 200),
            'tracking' => \App\Services\Pricing\PriceResolverService::resolve($user, 'tracking', 300),
            'validation' => \App\Services\Pricing\PriceResolverService::resolve($user, 'validation', 200),
            'validation_status' => 0.0,
            'selfie' => \App\Services\Pricing\PriceResolverService::resolve($user, 'selfie', 500),
            'share_code' => \App\Services\Pricing\PriceResolverService::resolve($user, 'share_code', 200),
            'requery' => 0.0,
        ];

        $myResults = VerificationResult::where('user_id', Auth::id())
                        ->whereIn('service_type', ['nin_verification', 'nin_face_verification', 'nin_validation'])
                        ->latest()
                        ->get();

        $apiCenter = ApiCenter::first();

        $allowedModes = ['nin', 'selfie', 'phone', 'tracking', 'validation', 'validation_status', 'demographic', 'share_code', 'requery'];
        $initialMode = (string) $request->query('mode', 'nin');
        if (!in_array($initialMode, $allowedModes, true)) {
            $initialMode = 'nin';
        }

        return view('services.identity.nin', compact('prices', 'ninProviders', 'providerModes', 'myResults', 'apiCenter', 'initialMode', 'isAgent'));
    }

    public function verify(Request $request)
    {
        if ($request->input('mode') === 'demographic' && !$request->filled('dob') && $request->filled('dateOfBirth')) {
            $request->merge(['dob' => $request->input('dateOfBirth')]);
        }

        $request->validate([
            'mode' => ['required', 'in:nin,phone,tracking,demographic,selfie,share_code,requery,validation,validation_status'],
            'number' => ['required_if:mode,nin,phone,tracking,selfie,validation,validation_status', 'nullable', 'string'],
            'share_code' => ['required_if:mode,share_code', 'nullable', 'string', 'max:64'],
            'share_reason' => ['required_if:mode,share_code', 'nullable', 'string', 'max:120'],
            'share_reason_other' => ['nullable', 'string', 'max:120'],
            'firstname' => ['required_if:mode,demographic', 'nullable', 'string'],
            'lastname' => ['required_if:mode,demographic', 'nullable', 'string'],
            'middlename' => ['nullable', 'string'],
            'dob' => ['required_if:mode,demographic', 'nullable', 'string'],
            'dateOfBirth' => ['nullable', 'string'],
            'gender' => ['required_if:mode,demographic', 'nullable', 'string'],
            'selfie' => ['required_if:mode,selfie', 'nullable', 'file', 'mimes:jpg,jpeg,png', 'max:4096'],
            'validation_reason' => ['required_if:mode,validation', 'nullable', 'string', 'max:120'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
            'output_type' => ['nullable', 'string', 'in:info_page,standard_slip,regular_slip,premium_slip,vnin_slip'],
        ]);

        $user = Auth::user();
        $mode = $request->input('mode', 'nin');

        // Sanitize input number: strip non-digits for nin, phone, and selfie modes
        if ($request->filled('number')) {
            if (in_array($mode, ['nin', 'phone', 'selfie'], true)) {
                $cleanedNumber = preg_replace('/\D/', '', (string) $request->input('number'));
                $request->merge(['number' => $cleanedNumber]);
            } else {
                $request->merge(['number' => trim((string) $request->input('number'))]);
            }
        }

        try {
            $this->ensureDefaultNinProviders();
        } catch (\Throwable $e) {
            Log::warning('NINController verify: failed ensuring providers: ' . $e->getMessage());
        }

        // Do not treat `_nin_verify_json` alone as "wants JSON": a normal form POST includes
        // that hidden field and would otherwise render the JSON body as a full HTML page.
        $xhr = strtolower((string) $request->header('X-Requested-With', '')) === 'xmlhttprequest';
        $wantsJsonResponse = $request->expectsJson()
            || $request->ajax()
            || $request->wantsJson()
            || ($request->boolean('_nin_verify_json') && $xhr);

        try {
            $provider = $this->pickProviderForMode($mode, (int) $request->input('api_provider_id'));
        } catch (\Throwable $e) {
            Log::warning('NIN provider selection failed', ['error' => $e->getMessage()]);
            $msg = 'The selected route is not available for this verification type. Please choose another route.';
            if ($wantsJsonResponse) {
                return response()->json([
                    'status' => false,
                    'message' => $msg,
                ], 200);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        if ($provider && VuvaaClient::isVuvaaProvider($provider)) {
            try {
                $client = new VuvaaClient($provider);
                $walletResp = $client->getWalletDetails();
                
                $unitsAvailable = (int) (
                    $walletResp['data']['wallet_units']
                    ?? $walletResp['data']['data'][0]['validation_units']
                    ?? $walletResp['data']['data']['validation_units']
                    ?? 0
                );

                if (!$walletResp['ok'] || $unitsAvailable < 1) {
                    $walletMsg = !$walletResp['ok']
                        ? ('Wallet check failed: ' . ($walletResp['message'] ?? 'Unknown error'))
                        : 'Insufficient units — please top up wallet';
                    Log::warning("Provider wallet unavailable: {$walletMsg}");

                    if ($request->filled('api_provider_id')) {
                        if ($wantsJsonResponse) {
                            return response()->json([
                                'status' => false,
                                'message' => 'Verification is temporarily unavailable. Please try again shortly.',
                            ], 402);
                        }
                        return back()->withErrors(['nin' => 'Verification is temporarily unavailable. Please try again shortly.'])->withInput();
                    }

                    // Auto-select mode: bypass Vuvaa and failover to next provider
                    Log::warning("Vuvaa bypassed due to wallet status: {$walletMsg}");
                    $provider = null;
                }
            } catch (\Throwable $e) {
                Log::warning('Vuvaa wallet check failed: ' . $e->getMessage());
                if ($request->filled('api_provider_id')) {
                    $msg = 'Verification is temporarily unavailable. Please try again shortly.';
                    if ($wantsJsonResponse) {
                        return response()->json([
                            'status' => false,
                            'message' => $msg,
                        ], 503);
                    }
                    return back()->withErrors(['nin' => $msg])->withInput();
                }
                // Auto-select mode: proceed with failover
                $provider = null;
            }
        }

        if ($mode === 'selfie' && (!$provider || !$this->providerSupportsMode($provider, 'selfie'))) {
            $msg = 'A provider supporting selfie verification is required.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 422);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        if ($provider && !$this->providerSupportsMode($provider, $mode)) {
            $msg = 'The selected route does not support this verification type. Please choose another route.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 422);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        $candidates = app(SmartSwitcherService::class)->getCandidateProviders($mode, $provider?->id);
        $hasLegacy = !in_array($mode, ['validation', 'validation_status', 'selfie', 'share_code', 'requery'], true)
            && (ApiCenter::first()?->dataverify_api_key || env('DATAVERIFY_API_KEY') || \App\Models\SystemSetting::get('dataverify_api_key'));

        if ($candidates->isEmpty() && !$hasLegacy) {
             $msg = 'No active verification provider configured for this mode. Contact admin.';
             if ($wantsJsonResponse) {
                 return response()->json(['status' => false, 'message' => $msg], 503);
             }
             return back()->withErrors(['nin' => $msg])->withInput();
        }

        $price = $this->determinePrice($mode, $provider, $request->input('verification_type'));
        if ($mode === 'validation_status') {
            $price = 0.0;
        }

        $orderType = 'NIN Verification';
        if ($mode === 'validation') {
            $orderType = 'NIN Validation';
        } elseif ($mode === 'validation_status') {
            $orderType = 'NIN Validation Status';
        } elseif ($mode !== 'nin') {
            $orderType = 'NIN ' . ucfirst($mode) . ' Verification';
        }

        // Concurrency lock: prevent rapid double-clicks or concurrent duplicate debits for the same query
        $idNumber = (string) (
            $request->input('number')
            ?: $request->input('share_code')
            ?: $request->input('reference_id')
            ?: ($request->input('firstname') . '_' . $request->input('lastname') . '_' . ($request->input('dob') ?: $request->input('dateOfBirth')))
        );
        $lockKey = "nin_verify_lock_{$user->id}_{$mode}_" . md5(trim($idNumber));
        $lock = Cache::lock($lockKey, 20);

        if (!$lock->get()) {
            $msg = 'A verification request for this query is already currently processing. Please wait a moment.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 429);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        try {
            $paid = app(PaidActionService::class)->run($user, $price, $orderType, 'NIN', function () use ($mode, $provider, $request, $user) {
                $selfieMeta = null;
                if ($mode === 'selfie') {
                    $selfieMeta = $this->processSelfie($request, $user->id);
                }

                // Execute verification via SmartSwitcherService with intelligent multi-API failover
                $response = app(SmartSwitcherService::class)->verifyNin($request, $mode, $provider, $selfieMeta);

                if (!empty($response['status'])) {
                    $data = $response['data'];
                    $photoBase64 = null;
                    if ($mode === 'selfie') {
                        $photoBase64 = $data['photo'] ?? null;
                        $data = PhotoComplianceFilter::sanitize($data);
                    }

                    if (is_array($data)) {
                        $data['_verification_mode'] = $mode;
                        $data['_requested_output_type'] = (string) $request->input('output_type', 'info_page');
                        if ($mode === 'validation') {
                            $data['_validation_reason'] = (string) $request->input('validation_reason', '');
                        }
                    }

                    $identifier = (string) (
                        $request->number
                        ?: $request->share_code
                        ?: $request->reference_id
                        ?: ($data['nin'] ?? null)
                        ?: trim(($request->firstname ?? '') . ' ' . ($request->lastname ?? ''))
                    );

                    $result = app(VerificationResultService::class)->create(
                        $user,
                        $mode === 'selfie'
                            ? 'nin_face_verification'
                            : ($mode === 'validation' || $mode === 'validation_status' ? 'nin_validation' : 'nin_verification'),
                        $identifier,
                        (string) ($response['provider'] ?? 'Unknown Provider'),
                        $data,
                        ($mode === 'validation' || $mode === 'validation_status') ? 'pending' : 'success',
                        'NIN'
                    );

                    $outputType = (string) $request->input('output_type', 'info_page');
                    $slipTypes = ['standard_slip', 'regular_slip', 'premium_slip', 'vnin_slip'];
                    $wantsSlip = in_array($outputType, $slipTypes, true);

                    $payload = [
                        'status' => true,
                        'message' => ($mode === 'validation' || $mode === 'validation_status')
                            ? ($response['message'] ?? 'Validation submitted.')
                            : 'Verification Successful',
                        'output_type' => $outputType,
                        'data' => $data,
                        'photo' => $photoBase64,
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                    ];

                    if (!in_array($mode, ['validation', 'validation_status'], true)) {
                        $selectedSlip = $wantsSlip ? $outputType : 'premium_slip';
                        $payload['slip_url'] = route('services.nin.slip', ['id' => $result->id, 'type' => $selectedSlip]);
                        $payload['premium_slip_url'] = route('services.nin.slip', ['id' => $result->id, 'type' => 'premium_slip']);
                        $payload['standard_slip_url'] = route('services.nin.slip', ['id' => $result->id, 'type' => 'standard_slip']);
                        if ($wantsSlip) {
                            // Full record stays in DB; omit huge base64 from JSON so responses stay parseable.
                            $payload['data'] = $this->stripLargeMediaFromNinPayload($data);
                            $payload['photo'] = null;
                        }
                    }

                    if ($mode === 'validation') {
                        $payload['ui_state'] = 'validation_submitted';
                        $payload['status_url'] = route('services.nin.validation.status');
                    }

                    return $payload;
                }

                $errors = $response['errors'] ?? [];
                if (!empty($errors)) {
                    Log::warning('NIN verification providers failed', [
                        'user_id' => $user->id,
                        'mode' => $mode,
                        'errors' => $errors,
                    ]);
                }

                $finalMessage = (string) ($response['message'] ?? 'Verification failed across available providers.');
                throw new \Exception($finalMessage);
            });

            if (!$paid['ok']) {
                if ($wantsJsonResponse) {
                    return response()->json(['status' => false, 'message' => $paid['message']]);
                }

                return back()->withErrors(['nin' => $paid['message']])->withInput();
            }

            $result = $paid['result'];
            $outputType = (string) $request->input('output_type', 'info_page');
            $slipTypes = ['standard_slip', 'regular_slip', 'premium_slip', 'vnin_slip'];

            if (!$wantsJsonResponse) {
                if (in_array($outputType, $slipTypes, true) && !empty($result['result_id'])) {
                    return redirect()
                        ->route('services.nin')
                        ->with('status', $result['message'] ?? 'Verification successful.')
                        ->with('nin_slip_download_url', URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $result['result_id'], 'type' => $outputType]))
                        ->with('nin_result', $result['data'] ?? null)
                        ->with('nin_result_id', $result['result_id'] ?? null)
                        ->with('nin_reference_id', $result['reference_id'] ?? null);
                }

                return redirect()
                    ->route('services.nin')
                    ->with('status', $result['message'] ?? 'Verification Successful')
                    ->with('nin_result', $result['data'] ?? null)
                    ->with('nin_result_id', $result['result_id'] ?? null)
                    ->with('nin_reference_id', $result['reference_id'] ?? null);
            }

            return response()->json($result);
        } finally {
            optional($lock)->release();
        }
    }

    public function requery(Request $request)
    {
        $validated = $request->validate([
            'reference_id' => 'required|string',
        ]);
        
        $provider = $this->pickProviderForMode('nin');
        if (!$provider) {
            return response()->json(['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'], 400);
        }
        
        $client = new VuvaaClient($provider);
        $response = $client->requery($validated['reference_id']);
        
        $statusCode = (string) ($response['data']['statusCode'] ?? $response['data']['status'] ?? '99');
        $mapped = VuvaaStatusMapper::map($statusCode);
        
        return response()->json([
            'status' => $mapped['status'] === 'success',
            'message' => $mapped['message'],
            'ui_state' => $mapped['uiState'],
            'data' => $response['data'] ?? []
        ]);
    }

    private function pickProviderForMode(string $mode, ?int $providerId = null): ?CustomApi
    {
        if ($providerId) {
            $provider = CustomApi::find($providerId);

            if ($provider && (
                !$provider->status
                || !in_array($provider->service_type, ['nin', 'nin_verification', 'nin_face_verification', 'nin_validation', 'validation', 'identity'], true)
                || !$this->providerSupportsMode($provider, $mode)
            )) {
                throw new \RuntimeException(
                    "Provider {$providerId} does not support the '{$mode}' verification mode."
                );
            }
            
            return $provider;
        }

        if (in_array($mode, ['phone', 'validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance'], true)) {
            $svcCtrl = app(VerificationController::class);
            $robost = CustomApi::whereIn('service_type', ['nin_verification', 'nin', 'nin_validation', 'validation', 'identity', 'clearance', 'ipe_clearance'])
                ->where('status', true)
                ->where('provider_identifier', 'robosttech')
                ->first();

            if ($robost && $svcCtrl->hasRobosttechCredentials($robost) && $this->providerSupportsMode($robost, $mode)) {
                return $robost;
            }

            $apiCenter = ApiCenter::first();
            $hasDv = !empty(env('DATAVERIFY_API_KEY')) || !empty($apiCenter?->dataverify_api_key) || !empty(\App\Models\SystemSetting::get('dataverify_api_key'));
            $hasRobost = !empty(env('ROBOSTTECH_API_KEY')) || !empty($apiCenter?->robosttech_api_key) || !empty(\App\Models\SystemSetting::get('robosttech_api_key')) || !empty(\App\Models\SystemSetting::get('robost_api_key'));

            $providers = CustomApi::whereIn('service_type', ['nin_verification', 'nin', 'nin_validation', 'validation', 'identity', 'clearance', 'ipe_clearance'])
                ->where('status', true)
                ->whereIn('provider_identifier', ['robosttech', 'dataverify'])
                ->orderBy('priority', 'asc')
                ->get();

            $matched = $providers->sortBy(function (CustomApi $p) use ($hasDv, $hasRobost) {
                $isDv = strtolower((string) $p->provider_identifier) === 'dataverify';
                $isRobost = strtolower((string) $p->provider_identifier) === 'robosttech';
                // Prioritize Robosttech first
                if ($isRobost && $hasRobost) {
                    return 0;
                }
                if ($isDv && $hasDv) {
                    return 1;
                }
                return !empty($p->api_key) ? 2 : 3;
            })->first();

            return $matched ?? CustomApi::whereIn('service_type', ['nin_verification', 'nin', 'nin_validation', 'validation', 'identity', 'clearance', 'ipe_clearance'])
                ->where('status', true)
                ->orderBy('priority', 'asc')
                ->first();
        }

        return CustomApi::whereIn('service_type', ['nin', 'nin_verification', 'nin_face_verification', 'nin_validation', 'validation', 'identity'])
            ->where('status', true)
            ->orderBy('priority', 'asc')
            ->get()
            ->first(fn (CustomApi $candidate) => $this->providerSupportsMode($candidate, $mode));
    }

    private function providerSupportsMode(CustomApi $provider, string $mode): bool
    {
        if (VuvaaClient::isVuvaaProvider($provider)) {
            return in_array($mode, self::VUVAA_MODES, true);
        }

        $ident = strtolower((string) ($provider->provider_identifier ?: ''));
        if ($ident === 'robosttech') {
            return in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'vnin', 'validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'personalization', 'personalization_status'], true);
        }
        if ($ident === 'dataverify') {
            return in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'vnin', 'validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'personalization', 'personalization_status'], true);
        }

        $modes = is_array($provider->supported_modes) ? $provider->supported_modes : [];
        if (!empty($modes)) {
            return in_array($mode, $modes, true);
        }

        return $provider->service_type === 'nin_face_verification'
            ? $mode === 'selfie'
            : in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'vnin', 'validation', 'validation_status'], true);
    }

    private function callCustomProvider(CustomApi $provider, Request $request, string $mode, ?array $selfieMeta): array
    {
        if (VuvaaClient::isVuvaaProvider($provider)) {
            $client = new VuvaaClient($provider);
            if ($mode === 'selfie') {
                $result = $client->verifyInPerson((string) $request->number, base64_encode(Storage::disk('local')->get($selfieMeta['path'])));
            } elseif ($mode === 'share_code') {
                $shareCode = (string) ($request->input('share_code') ?: $request->input('number'));
                $reason = trim((string) $request->input('share_reason'));
                if ($reason === 'other') {
                    $reason = trim((string) $request->input('share_reason_other'));
                }
                $result = $client->verifyShareCode($shareCode, null, $reason !== '' ? $reason : null);
            } elseif ($mode === 'requery') {
                $referenceId = (string) ($request->input('reference_id') ?: $request->input('number'));
                $result = $client->requery($referenceId);
            } else {
                $value = (string) $request->input('number');
                if ($mode === 'nin') {
                    $result = $client->verifyNin($value);
                } else {
                    return ['status' => false, 'message' => 'This verification type is not available right now.'];
                }
            }
            $vuvaaData = $result['data'];
            if (is_array($vuvaaData) && isset($vuvaaData['data']) && is_array($vuvaaData['data'])) {
                $vuvaaData = array_merge($vuvaaData, $vuvaaData['data']);
            }
            if (is_array($vuvaaData)) {
                // Normalize field keys so they align with the frontend and slip generator
                $vuvaaData['firstname'] = $vuvaaData['firstname'] ?? $vuvaaData['firstName'] ?? null;
                $vuvaaData['surname'] = $vuvaaData['surname'] ?? $vuvaaData['lastName'] ?? null;
                $vuvaaData['middlename'] = $vuvaaData['middlename'] ?? $vuvaaData['middleName'] ?? null;
                $vuvaaData['telephoneno'] = $vuvaaData['telephoneno'] ?? $vuvaaData['phone1'] ?? $vuvaaData['phone'] ?? null;
                $vuvaaData['birthdate'] = $vuvaaData['birthdate'] ?? $vuvaaData['dateOfBirth'] ?? null;
                $vuvaaData['residence_address'] = $vuvaaData['residence_address'] ?? $vuvaaData['residence_AdressLine1'] ?? $vuvaaData['residenceAddressLine1'] ?? null;
                $vuvaaData['residence_state'] = $vuvaaData['residence_state'] ?? $vuvaaData['residenceTown'] ?? null;
                $vuvaaData['gender'] = !empty($vuvaaData['gender']) ? strtoupper((string) $vuvaaData['gender']) : null;
                if (empty($vuvaaData['nin']) && in_array($mode, ['nin', 'selfie'], true) && $request->filled('number')) {
                    $vuvaaData['nin'] = (string) $request->input('number');
                }
            }
            $isTerminal = $this->isTerminalIdentityError((string) ($result['message'] ?? ''));
            return [
                'status' => $result['ok'],
                'message' => $result['message'],
                'data' => $vuvaaData,
                'provider' => $provider->name,
                'terminal' => $isTerminal,
            ];
        }
        if (strtolower((string) $provider->provider_identifier) === 'robosttech') {
            return $this->callRobostTechProvider($provider, $request, $mode);
        }
        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            $client = new DataVerifyClient($provider);

            if ($mode === 'validation') {
                $validationType = (string) ($request->input('validation_reason') ?: $request->input('validation_type') ?: 'no_record_found');
                $normalizedType = match(strtolower($validationType)) {
                    'sim_validation', 'sim', 'sim card', 'sim validation', 'sim card validation' => 'sim_validation',
                    'bank_validation', 'bank', 'bvn', 'bvn validation', 'bank validation' => 'bank_validation',
                    'modification_validation', 'modification', 'data modification', 'name modification' => 'modification_validation',
                    'photographic_error', 'photo', 'photo error', 'photographic error' => 'photographic_error',
                    default => 'no_record_found'
                };
                $result = $client->submitNinValidation((string) $request->input('number'), $normalizedType);
            } elseif ($mode === 'validation_status') {
                $txId = (string) ($request->input('transaction_id') ?: $request->input('reference_id') ?: '');
                $result = $client->checkNinValidationStatus((string) $request->input('number'), $txId ?: null);
            } elseif (in_array($mode, ['clearance', 'ipe', 'ipe_clearance'], true)) {
                $trackingId = (string) ($request->input('tracking_id') ?: $request->input('number'));
                $result = $client->submitIpeClearance($trackingId);
            } elseif (in_array($mode, ['clearance_status', 'ipe_status'], true)) {
                $trackingId = (string) ($request->input('tracking_id') ?: $request->input('number'));
                $txId = (string) ($request->input('transaction_id') ?: $request->input('reference_id') ?: '');
                $result = $client->checkIpeClearanceStatus($trackingId, $txId ?: null);
            } else {
                $result = $client->verify($mode, [
                    'number' => (string) $request->input('number'),
                    'firstname' => (string) $request->input('firstname'),
                    'lastname' => (string) $request->input('lastname'),
                    'dob' => (string) $request->input('dob'),
                    'gender' => (string) $request->input('gender'),
                ], (string) $request->input('verification_type', ''));
            }

            return [
                'status' => $result['ok'],
                'message' => $result['message'],
                'data' => $result['data'],
                'provider' => $provider->name,
                'terminal' => ($result['terminal'] ?? false) || $this->isTerminalIdentityError((string) ($result['message'] ?? '')),
            ];
        }
        if (!empty($provider->endpoint)) {
            try {
                $headers = is_array($provider->headers) ? $provider->headers : [];
                $response = Http::timeout((int)($provider->timeout_seconds ?: 30))
                    ->withHeaders($headers)
                    ->post($provider->endpoint, $request->all());

                $resData = $response->json();
                $msg = $resData['message'] ?? $resData['error'] ?? 'Verification Failed';
                if (!str_starts_with($msg, 'Verification Failed:')) {
                    $msg = 'Verification Failed: ' . $msg;
                }

                return [
                    'status' => $response->successful() && (($resData['status'] ?? false) === true || ($resData['status'] ?? '') === 'success'),
                    'message' => $msg,
                    'data' => $resData['data'] ?? null,
                    'provider' => $provider->name,
                ];
            } catch (\Throwable $e) {
                Log::warning('Generic provider call failed', ['error' => $e->getMessage()]);
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
        }

        return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
    }

    private function callRobostTechProvider(CustomApi $provider, Request $request, string $mode): array
    {
        $modePath = [
            'nin' => 'nin_verify',
            'phone' => 'nin_phone',
            'demographic' => 'nin_demo',
            'tracking' => 'validation_status',
            'validation' => 'validation',
            'validation_status' => 'validation_status',
            'clearance' => 'clearance',
            'clearance_status' => 'clearance_status',
        ];
        $path = $modePath[$mode] ?? 'nin_verify';
        $url = $this->resolveRobostEndpoint((string) $provider->endpoint, $path);

        $headers = is_array($provider->headers) ? $provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';
        $headers['Accept'] = 'application/json';
        if (empty($headers['api-key'])) {
            $key = (string) ($provider->api_key 
                ?: ApiCenter::first()?->robosttech_api_key 
                ?: env('ROBOSTTECH_API_KEY') 
                ?: \App\Models\SystemSetting::get('robosttech_api_key', '')
                ?: '563fbc04259c5457381be5eaa8aa7048f6b0d2b0a377d01885c117cd09ac0d94');
            $headers['api-key'] = $key;
        }

        $payload = [];
        if (in_array($mode, ['nin', 'tracking', 'validation', 'validation_status'], true)) {
            $payload = ['nin' => trim((string) $request->input('number'))];
            if ($mode === 'validation') {
                $reason = trim((string) $request->input('validation_reason'));
                if ($reason !== '') {
                    $payload['reason'] = $reason;
                    $payload['validation_reason'] = $reason;
                }
            }
        } elseif ($mode === 'phone') {
            $payload = ['phone' => trim((string) $request->input('number'))];
        } elseif ($mode === 'demographic') {
            $dob = trim((string) ($request->input('dateOfBirth') ?: $request->input('dob') ?: ''));
            $formattedDob = $dob;
            try {
                if ($dob !== '') {
                    $formattedDob = \Carbon\Carbon::parse($dob)->format('Y-m-d');
                }
            } catch (\Throwable $e) {}

            $genderRaw = strtolower(trim((string) $request->input('gender', '')));
            $gender = in_array($genderRaw, ['m', 'male'], true) 
                ? 'male' 
                : (in_array($genderRaw, ['f', 'female'], true) ? 'female' : $genderRaw);

            $payload = [
                'firstname' => strtoupper(trim((string) $request->input('firstname'))),
                'lastname' => strtoupper(trim((string) $request->input('lastname'))),
                'middlename' => strtoupper(trim((string) $request->input('middlename', ''))),
                'gender' => $gender,
                'dateOfBirth' => $formattedDob,
                'dob' => $formattedDob,
            ];
        } elseif ($mode === 'clearance' || $mode === 'clearance_status') {
            $payload = ['tracking_id' => trim((string) ($request->input('tracking_id') ?: $request->input('number')))];
        }

        $res = Http::timeout((int) ($provider->timeout_seconds ?: 60))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->post($url, $payload);
        $json = $res->json();

        if (! $res->successful()) {
            Log::warning('RobostTech NIN call failed', [
                'status' => $res->status(),
                'mode' => $mode,
                'url' => $url,
                'body' => $res->body(),
            ]);
            $msg = null;
            if (is_array($json)) {
                $m = $json['message'] ?? $json['detail'] ?? null;
                if (is_array($m)) {
                    $msg = $m['balance'] ?? (is_string(reset($m)) ? reset($m) : null);
                } elseif (is_string($m)) {
                    $msg = $m;
                }
            }
            $finalMsg = $msg ?: 'Verification request failed.';
            return [
                'status' => false,
                'message' => $finalMsg,
                'terminal' => $this->isTerminalIdentityError($finalMsg),
            ];
        }

        if (! is_array($json)) {
            return ['status' => false, 'message' => 'The verification service returned an invalid response.'];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $looksSuccessful = ($json['success'] ?? false) === true
            || ($json['approved'] ?? false) === true
            || ($json['cleared'] ?? false) === true
            || ($json['personalized'] ?? false) === true
            || $statusVal === 'success' || $statusVal === 'true' || $statusVal === 'ok' || $statusVal === 'completed';
        if (! $looksSuccessful && (isset($json['status']) || isset($json['success']))) {
            $failureMsg = is_string($json['message'] ?? null) ? (string) $json['message'] : 'Verification was not successful.';
            return [
                'status' => false,
                'message' => $failureMsg,
                'terminal' => $this->isTerminalIdentityError($failureMsg),
            ];
        }

        return [
            'status' => true,
            'message' => (string) ($json['message'] ?? 'Verification successful'),
            'data' => $json['data'] ?? $json,
            'provider' => $provider->name,
        ];
    }

    public function validationStatus(Request $request)
    {
        $validated = $request->validate([
            'nin' => ['required', 'string', 'max:32'],
            'result_id' => ['nullable', 'integer'],
        ]);

        $user = Auth::user();
        $validationMode = \App\Models\SystemSetting::get('nin_validation_mode', 'auto');
        if ($validationMode === 'manual') {
            $query = VerificationResult::where(function ($q) use ($validated) {
                $q->where('identifier', $validated['nin'])
                  ->orWhere('reference_id', $validated['nin'])
                  ->orWhere('response_data->nin', $validated['nin']);
            })->whereIn('service_type', ['validation', 'nin_validation']);

            if (!empty($validated['result_id'])) {
                $query->where('id', (int) $validated['result_id']);
            }
            if ($user) {
                $query->where('user_id', $user->id);
            }
            $record = $query->latest()->first();

            if (!$record) {
                return response()->json(['status' => false, 'message' => 'No validation record found for review.'], 404);
            }

            $success = in_array($record->status, ['successful', 'success', 'approved'], true);
            $failed = in_array($record->status, ['failed', 'rejected'], true);
            $uiState = $success ? 'completed' : ($failed ? 'failed' : 'in_progress');

            return response()->json([
                'status' => true,
                'message' => $record->admin_note ?: ($success ? 'Validation approved by administrator.' : 'Validation is currently awaiting manual admin review.'),
                'ui_state' => $uiState,
                'data' => [
                    'success' => $success,
                    'in-progress' => !$success && !$failed,
                    'data' => $record->response_data,
                    'message' => $record->admin_note ?: ($success ? 'Validation approved.' : 'Awaiting manual admin review.'),
                ],
                'provider' => 'ADMIN_MANUAL',
            ]);
        }

        $provider = $this->pickProviderForMode('validation_status');
        if (!$provider) {
            return response()->json(['status' => false, 'message' => 'Validation status check is temporarily unavailable. Please try again shortly.'], 503);
        }

        $req = new Request(['number' => $validated['nin']]);
        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            $client = new DataVerifyClient($provider);
            $txId = null;
            if (!empty($validated['result_id'])) {
                $resRec = VerificationResult::find($validated['result_id']);
                $txId = $resRec?->response_data['transaction_id'] ?? null;
            }
            $dvRes = $client->checkNinValidationStatus($validated['nin'], $txId);
            $response = [
                'status' => $dvRes['ok'] || !empty($dvRes['data']),
                'message' => $dvRes['message'],
                'data' => [
                    'success' => $dvRes['status'] === 'successful',
                    'in-progress' => $dvRes['status'] === 'pending',
                    'data' => $dvRes['data'],
                    'message' => $dvRes['message'],
                ],
                'provider' => $provider->name,
            ];
        } else {
            $response = $this->callRobostTechProvider($provider, $req, 'validation_status');
        }

        if (!$response['status']) {
            return response()->json(['status' => false, 'message' => $response['message'] ?? 'Status check failed.'], 502);
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $success = (bool) ($data['success'] ?? false);
        $inProgress = (bool) ($data['in-progress'] ?? $data['in_progress'] ?? false);
        $uiState = $success ? 'completed' : ($inProgress ? 'in_progress' : 'pending');

        if (!empty($validated['result_id'])) {
            $result = VerificationResult::where('id', (int) $validated['result_id'])
                ->where('user_id', $user->id)
                ->first();
            if ($result) {
                $payload = is_array($result->response_data) ? $result->response_data : [];
                $payload['validation_status'] = $data;
                $result->response_data = $payload;
                $result->status = $success ? 'success' : ($inProgress ? 'pending' : 'failed');
                $result->save();
            }
        }

        return response()->json([
            'status' => true,
            'message' => $response['message'] ?? 'Status fetched.',
            'ui_state' => $uiState,
            'data' => $data,
        ]);
    }

    private function resolveRobostEndpoint(string $configured, string $path): string
    {
        $configured = trim($configured);
        if ($configured === '') {
            return 'https://robosttech.com/api/' . $path;
        }

        $trimmed = rtrim($configured, '/');
        foreach (['nin_verify', 'nin_phone', 'nin_demo', 'validation', 'validation_status', 'clearance', 'clearance_status', 'personalization', 'balance'] as $knownPath) {
            if (str_ends_with(strtolower($trimmed), '/' . $knownPath) || strtolower($trimmed) === 'https://robosttech.com/api/' . $knownPath) {
                return preg_replace('#/' . preg_quote($knownPath, '#') . '$#i', '/' . $path, $trimmed) ?? ('https://robosttech.com/api/' . $path);
            }
        }

        return $trimmed . '/' . $path;
    }


    // Legacy Dataverify NIN: JSON body + Content-Type: application/json (per provider docs).
    private function callLegacyApi(ApiCenter $apiCenter, Request $request, string $mode): array
    {
        $endpoint = DataVerifyClient::normalizeDomain((string) $apiCenter->dataverify_endpoint_nin);
        if (! $endpoint) {
            $endpoint = 'https://dataverify.org/developers/nin_api/';
        }
        $apiKey = $apiCenter->dataverify_api_key ?: env('DATAVERIFY_API_KEY') ?: \App\Models\SystemSetting::get('dataverify_api_key');
        if (! $apiKey) {
            return ['status' => false, 'message' => 'Legacy NIN endpoint or API key not configured.'];
        }

        try {
            $response = Http::timeout(45)->asJson()->post($endpoint, [
                'api_key' => $apiKey,
                'nin' => $request->number,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Legacy NIN API call failed', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => false,
                'message' => 'Legacy verification provider unavailable.',
            ];
        }

        if (! $response->successful()) {
            return [
                'status' => false,
                'message' => 'Legacy NIN API returned an error: '.$response->status(),
            ];
        }

        $json = $response->json();
        if (! is_array($json)) {
            return ['status' => false, 'message' => 'Legacy NIN API returned an invalid response.'];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? '');
        $looksSuccessful = $statusVal === 'success' || $statusVal === 'true' || $responseCode === '00' || $responseCode === '0' || ($json['status'] ?? null) === true;

        if (! $looksSuccessful) {
            return ['status' => false, 'message' => $json['message'] ?? 'Legacy provider error'];
        }

        $data = null;
        if (isset($json['data']) && is_array($json['data'])) {
            $data = $json['data'];
        } elseif (isset($json['user_data']) && is_array($json['user_data'])) {
            $data = $json['user_data'];
        }

        return ['status' => true, 'data' => $data ?? $json, 'provider' => 'Legacy API'];
    }

    private function determinePrice(string $mode, ?CustomApi $provider, ?string $typeKey): float
    {
        // 1. Free status check & requery modes
        if (in_array($mode, ['validation_status', 'requery'], true)) {
            return 0.0;
        }

        $user = Auth::user();

        // 2. Explicit custom verification type price or provider price
        if ($provider) {
            $type = $provider->verificationTypes()
                ->where('type_key', $typeKey ?: $mode)
                ->where('status', true)
                ->first();
            if ($type && $type->price !== null) {
                $basePrice = (float) $type->price;
                return \App\Services\Pricing\PriceResolverService::isEligibleAgent($user)
                    ? \App\Services\Pricing\PriceResolverService::getAgentPrice($mode, $basePrice)
                    : $basePrice;
            }

            if ($provider->price !== null && (float) $provider->price > 0 && !in_array($mode, ['validation', 'selfie', 'tracking'], true)) {
                $basePrice = (float) $provider->price;
                return \App\Services\Pricing\PriceResolverService::isEligibleAgent($user)
                    ? \App\Services\Pricing\PriceResolverService::getAgentPrice($mode, $basePrice)
                    : $basePrice;
            }
        }

        // 3. Mode-specific prices matching dashboard/UI settings exactly (with 15% agent discount / override)
        return \App\Services\Pricing\PriceResolverService::resolve($user, $mode);
    }

    /**
     * Remove oversized base64 image fields for API responses (vault still has full payload).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function stripLargeMediaFromNinPayload(array $data): array
    {
        $copy = $data;
        foreach (['photo', 'image', 'photoId'] as $key) {
            if (!isset($copy[$key]) || !is_string($copy[$key])) {
                continue;
            }
            if (strlen($copy[$key]) > 500) {
                $copy[$key] = null;
            }
        }

        return $copy;
    }

    private function processSelfie(Request $request, int $userId): array
    {
        $file = $request->file('selfie');
        if (!$file) throw new \Exception('Selfie image is required.');

        $path = $file->store('private/selfies/' . $userId, 'local');

        return [
            'disk' => 'local',
            'path' => $path,
            'size' => $file->getSize(),
            'sha256' => hash_file('sha256', Storage::disk('local')->path($path)),
        ];
    }

    private function ensureDefaultNinProviders(): void
    {
        try {
            if (\Illuminate\Support\Facades\DB::getDriverName() === 'mysql') {
                \Illuminate\Support\Facades\DB::statement(
                    'ALTER TABLE `custom_apis` MODIFY `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT'
                );
            }
        } catch (\Throwable $e) {
            // Silently continue if permissions restrict ALTER TABLE or if it's already configured
        }

        $defaults = [
            [
                'name' => 'VUVAA Identity API',
                'service_type' => 'nin_verification',
                'provider_identifier' => 'vuvaa',
                'endpoint' => 'https://premiere.vuvaa.com/demo/NIN_Validation_LIVE',
                'config' => [
                    'username' => 'fuwa_demo_0417190741',
                    'password' => 'Password',
                    'encryption_key' => 'FD!-F=15B46BAD21',
                    'encryption_iv' => '0123456789012345',
                    'enterprise_id' => '',
                    'verify_nin_path' => 'verify_nin',
                    'in_person_path' => 'in_person_verification',
                    'share_code_path' => 'share_code',
                    'requery_path' => 'requery',
                    'reason' => 'nyscCheck',
                ],
                'status' => true,
                'priority' => 1,
                'supported_modes' => ['nin', 'selfie', 'share_code', 'requery'],
            ],
            [
                'name' => 'Dataverify API',
                'service_type' => 'nin_verification',
                'provider_identifier' => 'dataverify',
                'endpoint' => 'https://dataverify.org/developers/nin_slips/nin_premium',
                'api_key' => 'dataverify57b5ef07cb66caaadee990a6aa733ede',
                'status' => true,
                'priority' => 10,
                'supported_modes' => ['nin', 'phone', 'demographic', 'tracking', 'validation', 'validation_status'],
            ],
            [
                'name' => 'RobostTech API',
                'service_type' => 'nin_verification',
                'provider_identifier' => 'robosttech',
                'endpoint' => 'https://robosttech.com/api/nin_verify',
                'status' => true,
                'priority' => 5,
                'supported_modes' => ['nin', 'phone', 'demographic', 'validation', 'validation_status', 'clearance'],
            ],
            [
                'name' => 'VerifyMe NG',
                'service_type' => 'nin_verification',
                'provider_identifier' => 'verifyme',
                'endpoint' => 'https://v2.verifyme.ng/api/v1/verifications/identities/nin',
                'status' => true,
                'priority' => 30,
                'supported_modes' => ['nin', 'phone', 'demographic'],
            ],
        ];

        foreach ($defaults as $data) {
            try {
                $existing = CustomApi::where('provider_identifier', $data['provider_identifier'])->first();
                if (!$existing) {
                    $nextId = (int) (\Illuminate\Support\Facades\DB::table('custom_apis')->max('id') ?? 0) + 1;
                    $data['id'] = $nextId;
                    CustomApi::create($data);
                } elseif ($data['provider_identifier'] === 'vuvaa') {
                    $cfg = is_array($existing->config) ? $existing->config : [];
                    $needsUpdate = empty($existing->endpoint)
                        || str_contains((string) $existing->endpoint, 'verificationservice.vuvaa.com')
                        || ($cfg['username'] ?? '') === 'fuwalive'
                        || empty($existing->config)
                        || !$existing->status;
                    if ($needsUpdate) {
                        $existing->update([
                            'endpoint' => $data['endpoint'],
                            'config' => array_merge($cfg, $data['config'] ?? []),
                            'supported_modes' => $data['supported_modes'] ?? ['nin', 'selfie', 'share_code', 'requery'],
                            'status' => true,
                        ]);
                    }
                } elseif ($data['provider_identifier'] === 'robosttech') {
                    $existingModes = is_array($existing->supported_modes) ? $existing->supported_modes : [];
                    $mergedModes = array_values(array_unique(array_merge($existingModes, ['nin', 'phone', 'demographic', 'validation', 'validation_status', 'clearance'])));
                    $robostUpdates = [];
                    if ((int) $existing->priority !== 5) {
                        $robostUpdates['priority'] = 5;
                    }
                    if ($mergedModes !== $existingModes) {
                        $robostUpdates['supported_modes'] = $mergedModes;
                    }
                    if (!$existing->status) {
                        $robostUpdates['status'] = true;
                    }
                    if (!empty($robostUpdates)) {
                        $existing->update($robostUpdates);
                    }
                } elseif ($data['provider_identifier'] === 'dataverify') {
                    $normalized = DataVerifyClient::normalizeDomain((string) $existing->endpoint);
                    $dvKey = 'dataverify57b5ef07cb66caaadee990a6aa733ede';
                    $updates = [];
                    if ($normalized !== $existing->endpoint) {
                        $updates['endpoint'] = $normalized;
                    }
                    if (($existing->api_key ?? '') !== $dvKey) {
                        $updates['api_key'] = $dvKey;
                    }
                    if (!$existing->status) {
                        $updates['status'] = true;
                    }
                    if (!empty($updates)) {
                        $existing->update($updates);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('NINController: failed ensuring provider ' . ($data['provider_identifier'] ?? 'unknown') . ': ' . $e->getMessage());
            }
        }
    }

    private function isTerminalIdentityError(string $message): bool
    {
        $lower = strtolower($message);

        $terminalPhrases = [
            'invalid nin',
            'nin not found',
            'record not found',
            'no record found',
            'record does not exist',
            'identity not found',
            'invalid bvn',
            'bvn not found',
            'invalid vnin',
            'vnin not found',
            'invalid phone',
            'phone not found',
            'face mismatch',
            'selfie does not match',
            'photo mismatch',
            'facial match failed',
            'face verification failed',
            'demographic mismatch',
            'unmatched demographic',
            'tracking id not found',
            'invalid tracking id',
        ];

        foreach ($terminalPhrases as $phrase) {
            if (str_contains($lower, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private function isTechnicalError(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'curl error')
            || str_contains($lower, 'could not resolve host')
            || str_contains($lower, 'connection timed out')
            || str_contains($lower, 'failed to connect')
            || str_contains($lower, 'sqlstate')
            || str_contains($lower, 'exception');
    }

    private function formatVerificationError(array $errors, string $fallback = 'Verification failed.'): string
    {
        if (empty($errors)) {
            return $fallback;
        }

        // 1. Separate provider prefix and message
        $cleaned = [];
        foreach ($errors as $err) {
            $msg = $err;
            if (str_contains($err, ': ')) {
                $msg = explode(': ', $err, 2)[1];
            }
            $cleaned[] = trim($msg);
        }

        // 2. Prioritize explicit user/identity errors over technical/infrastructure messages
        foreach ($cleaned as $msg) {
            if ($this->isTerminalIdentityError($msg)) {
                return $msg;
            }
        }

        // 3. Filter out technical network/cURL/SQL errors from being displayed to users
        $cleanMessages = [];
        foreach ($cleaned as $msg) {
            if ($this->isTechnicalError($msg)) {
                continue;
            }
            $cleanMessages[] = $msg;
        }

        if (!empty($cleanMessages)) {
            $unique = array_unique($cleanMessages);
            return implode(' | ', $unique);
        }

        return 'Verification service is temporarily unavailable. Please try again shortly.';
    }
}

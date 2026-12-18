<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use App\Services\PhotoComplianceFilter;
use Illuminate\Http\Request;
use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\VerificationPrice;
use App\Models\VerificationResult;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\PaidActionService;
use App\Services\NinAuth\NinAuthClient;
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
    private const NINAUTH_MODES = NinAuthClient::SUPPORTED_MODES;

    private function customerSafeMessage(mixed $raw, string $fallback = 'Verification is temporarily unavailable. Please try again shortly.'): string
    {
        $switcher = app(SmartSwitcherService::class);
        return $switcher->customerSafeMessage($switcher->extractProviderMessage($raw, $fallback));
    }

    /** Strip supplier, balance and internal keys from a customer payload. */
    private function customerPayload(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        $blocked = ['admin_note','provider','provider_name','provider_id','_provider','network_band','band','service_mode','api_response','provider_last_status','robosttech_last_status','dataverify_last_status','_meta','wallet_transaction_id','_transaction_id','transaction_id','amount_paid','balance','provider_balance','wallet_balance','units','wallet_units','validation_units','validation_unit','remaining_units','remaining_balance','smart_failover','primary_attempted','failover_reason','failure_reason','primary_failure_reason','submit_failed','refunded_amount','user_email','user_phone'];
        $out = [];
        foreach ($data as $key => $value) {
            $k = strtolower((string) $key);
            if (in_array($k, $blocked, true) || str_starts_with($k, '_')) {
                continue;
            }
            if (is_string($value) && preg_match('/robosttech|dataverify|vuvaa|verifyme|prembly|qoreid|ninauth/i', $value)) {
                continue;
            }
            $out[$key] = $this->customerPayload($value);
        }
        return $out;
    }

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

        // Page loads never mutate provider rows or settings. Providers
        // come from admin config only, and a demo or unconfigured
        // provider is not offered as a route.
        $ninProviders = CustomApi::whereIn('service_type', ['nin', 'nin_verification', 'nin_face_verification', 'nin_validation', 'validation', 'identity'])
                            ->where('status', true)
                            ->orderBy('priority', 'asc')
                            ->get()
                            ->filter(fn (CustomApi $provider) => (!VuvaaClient::isVuvaaProvider($provider)
                                || VuvaaClient::isConfigured($provider))
                                && (!NinAuthClient::isNinAuthProvider($provider)
                                || NinAuthClient::isConfigured($provider)))
                            ->values();

        $providerModes = $ninProviders->mapWithKeys(function ($provider) {
            $modes = is_array($provider->supported_modes) ? $provider->supported_modes : [];
            if (VuvaaClient::isVuvaaProvider($provider)) {
                $modes = self::VUVAA_MODES;
            } elseif (NinAuthClient::isNinAuthProvider($provider)) {
                $modes = self::NINAUTH_MODES;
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

        $preferredProviderId = optional($ninProviders->first(fn (CustomApi $provider) => strtolower((string) $provider->provider_identifier) === 'robosttech'))->id;

        return view('services.identity.nin', compact('prices', 'ninProviders', 'providerModes', 'myResults', 'apiCenter', 'initialMode', 'isAgent', 'preferredProviderId'));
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
            'reference_id' => ['nullable', 'string', 'max:120'],
            'result_id' => ['nullable', 'integer'],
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

        // Do not treat `_nin_verify_json` alone as "wants JSON": a normal form POST includes
        // that hidden field and would otherwise render the JSON body as a full HTML page.
        $xhr = strtolower((string) $request->header('X-Requested-With', '')) === 'xmlhttprequest';
        $wantsJsonResponse = $request->expectsJson()
            || $request->ajax()
            || $request->wantsJson()
            || ($request->boolean('_nin_verify_json') && $xhr);

        // Requery and validation status are status checks on a record the
        // user already paid for. They never call a provider, never create
        // a record and never hand out a result or slip for a record that
        // belongs to someone else.
        if (in_array($mode, ['requery', 'validation_status'], true)) {
            return $this->ownedStatusResponse($request, $user, $mode, $wantsJsonResponse);
        }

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
                        : 'Provider wallet unavailable.';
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
            $msg = 'Selfie verification is temporarily unavailable. Please try again shortly.';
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
             $msg = 'Verification is temporarily unavailable. Please try again shortly.';
             if ($wantsJsonResponse) {
                 return response()->json(['status' => false, 'message' => $msg], 503);
             }
             return back()->withErrors(['nin' => $msg])->withInput();
        }

        // Price comes from the mode on the server. Anything the client
        // sends, including verification_type, cannot change it, and a
        // paid mode is never free.
        $price = $this->determinePrice($mode, $provider);
        if ($price <= 0.0) {
            $msg = 'This verification is temporarily unavailable. Please try again shortly.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 503);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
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
        $lockKey = "nin_verify_lock_{$user->id}_{$mode}_" . hash('sha256', \App\Services\IdempotencyService::canonicalIdentifier($idNumber));
        $lock = Cache::lock($lockKey, 180);

        if (!$lock->get()) {
            $msg = 'A verification request for this query is already currently processing. Please wait a moment.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 429);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        try {
            $idemKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
            $paid = app(PaidActionService::class)->run($user, $price, $orderType, 'NIN', function ($walletTxId) use ($mode, $provider, $request, $user, $price) {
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
                        $data['wallet_transaction_id'] = $walletTxId;
                        $data['amount_paid'] = (float) $price;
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
                        ($mode === 'validation' || $mode === 'validation_status') ? 'pending' : 'successful',
                        'NIN'
                    );

                    $outputType = (string) $request->input('output_type', 'info_page');
                    $slipTypes = ['standard_slip', 'regular_slip', 'premium_slip', 'vnin_slip'];
                    $wantsSlip = in_array($outputType, $slipTypes, true);

                    $payload = [
                        'status' => true,
                        'message' => ($mode === 'validation' || $mode === 'validation_status')
                            ? 'Validation submitted successfully. It is now being processed.'
                            : 'Verification successful.',
                        'output_type' => $outputType,
                        'data' => $this->customerPayload($data),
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
                            $payload['data'] = $this->customerPayload($this->stripLargeMediaFromNinPayload($data));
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

                throw new \Exception($this->customerSafeMessage($response['message'] ?? null, 'Verification could not be completed. Please check the details and try again.'));
            }, $idemKey !== '' ? $idemKey : null, ['mode' => $mode, 'identifier' => \App\Services\IdempotencyService::canonicalIdentifier($idNumber)]);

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
            'reference_id' => 'required|string|max:120',
            'result_id' => ['nullable', 'integer'],
        ]);

        // Status of the caller's own record only. No provider call, no
        // new record, no result payload and no slip links.
        $record = $this->findOwnedStatusRecord(Auth::user(), 'requery', $validated['reference_id'], $validated['result_id'] ?? null);
        if (!$record) {
            return response()->json([
                'status' => false,
                'message' => 'We could not find a record for this request on your account.',
            ], 403);
        }

        return response()->json($this->recordStatusPayload($record));
    }

    /**
     * Answer a requery or validation_status check from the caller's own
     * record. Creates nothing and returns the record status only.
     */
    private function ownedStatusResponse(Request $request, $user, string $mode, bool $wantsJsonResponse)
    {
        $lookup = $mode === 'requery'
            ? trim((string) ($request->input('reference_id') ?: $request->input('number')))
            : trim((string) $request->input('number'));

        if ($lookup === '') {
            $msg = $mode === 'requery'
                ? 'Enter the reference for your earlier request.'
                : 'Enter the NIN used for validation.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 422);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        $record = $this->findOwnedStatusRecord($user, $mode, $lookup, $request->input('result_id'));
        if (!$record) {
            $msg = 'We could not find a record for this request on your account.';
            if ($wantsJsonResponse) {
                return response()->json(['status' => false, 'message' => $msg], 403);
            }
            return back()->withErrors(['nin' => $msg])->withInput();
        }

        $payload = $this->recordStatusPayload($record);
        if (!$wantsJsonResponse) {
            return redirect()
                ->route('services.nin')
                ->with('status', $payload['message'])
                ->with('nin_result_id', $record->id)
                ->with('nin_reference_id', $record->reference_id);
        }

        return response()->json($payload);
    }

    /**
     * Find a status-check record that belongs to the user and matches the
     * supplied reference or NIN. A record owned by someone else, or one
     * whose identifier does not match, is treated as not found.
     */
    private function findOwnedStatusRecord($user, string $mode, string $lookup, $resultId): ?VerificationResult
    {
        if (!$user) {
            return null;
        }

        $serviceTypes = $mode === 'validation_status'
            ? ['nin_validation', 'validation']
            : ['nin_verification', 'nin_face_verification', 'nin_validation', 'validation'];

        if (!empty($resultId)) {
            $record = VerificationResult::where('id', (int) $resultId)
                ->where('user_id', $user->id)
                ->whereIn('service_type', $serviceTypes)
                ->first();

            if (!$record) {
                return null;
            }

            $matches = $mode === 'validation_status'
                ? $this->recordMatchesNin($record, $lookup)
                : $this->recordMatchesReference($record, $lookup);

            return $matches ? $record : null;
        }

        return VerificationResult::where('user_id', $user->id)
            ->whereIn('service_type', $serviceTypes)
            ->latest()
            ->get()
            ->first(fn (VerificationResult $record) => $mode === 'validation_status'
                ? $this->recordMatchesNin($record, $lookup)
                : $this->recordMatchesReference($record, $lookup));
    }

    private function recordMatchesNin(VerificationResult $record, string $nin): bool
    {
        $nin = trim($nin);
        $candidates = [
            (string) $record->identifier,
            (string) (is_array($record->response_data) ? ($record->response_data['nin'] ?? '') : ''),
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '' && ($candidate === $nin
                || preg_replace('/\D/', '', $candidate) === preg_replace('/\D/', '', $nin))) {
                return true;
            }
        }

        return false;
    }

    private function recordMatchesReference(VerificationResult $record, string $reference): bool
    {
        $reference = trim($reference);
        $data = is_array($record->response_data) ? $record->response_data : [];
        $candidates = [
            (string) $record->reference_id,
            (string) $record->identifier,
            (string) ($data['reference_id'] ?? ''),
            (string) ($data['transaction_id'] ?? ''),
            (string) ($data['reference'] ?? ''),
        ];

        foreach ($candidates as $candidate) {
            if (trim($candidate) !== '' && trim($candidate) === $reference) {
                return true;
            }
        }

        return false;
    }

    private function isTerminalRecordStatus(?string $status): bool
    {
        return in_array(VerificationResult::canonicalStatus($status), [VerificationResult::STATUS_SUCCESSFUL, VerificationResult::STATUS_FAILED], true);
    }

    /**
     * Status-only payload for an owned record. No identity data and no
     * slip links are included.
     */
    private function recordStatusPayload(VerificationResult $record): array
    {
        $success = $record->isSuccessful();
        $failed = $record->isFailed();

        return [
            'status' => true,
            'message' => $success
                ? 'Your earlier request was completed successfully.'
                : ($failed
                    ? 'Your earlier request was not successful.'
                    : 'Your earlier request is still being processed.'),
            'ui_state' => $success ? 'completed' : ($failed ? 'failed' : 'in_progress'),
            'record_status' => $record->canonical() ?? $record->status,
            'result_id' => $record->id,
            'reference_id' => $record->reference_id,
            'data' => [
                'success' => $success,
                'in-progress' => !$success && !$failed,
                'status' => $record->canonical() ?? $record->status,
            ],
        ];
    }

    private function pickProviderForMode(string $mode, ?int $providerId = null): ?CustomApi
    {
        if ($providerId) {
            $provider = CustomApi::find($providerId);

            if ($provider && ((VuvaaClient::isVuvaaProvider($provider) && !VuvaaClient::isConfigured($provider))
                || (NinAuthClient::isNinAuthProvider($provider) && !NinAuthClient::isConfigured($provider)))) {
                throw new \RuntimeException('Selected provider is not configured.');
            }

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
            ->first(fn (CustomApi $candidate) => $this->providerSupportsMode($candidate, $mode)
                && (!VuvaaClient::isVuvaaProvider($candidate) || VuvaaClient::isConfigured($candidate))
                && (!NinAuthClient::isNinAuthProvider($candidate) || NinAuthClient::isConfigured($candidate)));
    }

    private function providerSupportsMode(CustomApi $provider, string $mode): bool
    {
        if (VuvaaClient::isVuvaaProvider($provider)) {
            return in_array($mode, self::VUVAA_MODES, true);
        }

        if (NinAuthClient::isNinAuthProvider($provider)) {
            return in_array($mode, self::NINAUTH_MODES, true);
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
        if (NinAuthClient::isNinAuthProvider($provider)) {
            if (!NinAuthClient::isConfigured($provider)) {
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
            $client = new NinAuthClient($provider);
            $result = match ($mode) {
                'nin' => $client->verifyRawNin((string) $request->input('number')),
                'phone' => $client->verifyPhoneNumber((string) ($request->input('phone') ?: $request->input('number'))),
                'share_code' => $client->verifyShareCode(
                    (string) ($request->input('share_code') ?: $request->input('number')),
                    trim((string) $request->input('share_reason')) ?: null
                ),
                'selfie' => $client->verifyInPerson(
                    (string) $request->input('number'),
                    $selfieMeta['stored_selfie_base64'] ?? base64_encode(Storage::disk('local')->get($selfieMeta['path']))
                ),
                default => ['ok' => false, 'message' => 'This verification type is not available right now.', 'data' => []],
            };

            return [
                'status' => $result['ok'] ?? false,
                'message' => !empty($result['ok']) ? 'Verification successful.' : $this->customerSafeMessage($result['message'] ?? null),
                'data' => $this->customerPayload($result['data'] ?? []),
                'provider' => $provider->name,
                'terminal' => $this->isTerminalIdentityError((string) ($result['message'] ?? '')),
            ];
        }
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
                'message' => $result['ok'] ? 'Verification successful.' : $this->customerSafeMessage($result['message'] ?? null),
                'data' => $this->customerPayload($vuvaaData),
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
                ], $mode);
            }

            return [
                'status' => $result['ok'],
                'message' => $result['ok'] ? 'Verification successful.' : $this->customerSafeMessage($result['message'] ?? null),
                'data' => $this->customerPayload($result['data']),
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
                $msg = $this->customerSafeMessage(is_array($resData) ? ($resData['message'] ?? $resData['error'] ?? null) : null, 'Verification could not be completed. Please check the details and try again.');

                return [
                    'status' => $response->successful() && (($resData['status'] ?? false) === true || ($resData['status'] ?? '') === 'success'),
                    'message' => $msg,
                    'data' => $this->customerPayload($resData['data'] ?? null),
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
                ?: \App\Models\SystemSetting::get('robosttech_api_key', ''));
            if ($key === '') {
                Log::warning('Verification provider is not configured: missing API key in admin config.');
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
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
            $finalMsg = $this->customerSafeMessage(is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null, 'Verification could not be completed. Please check the details and try again.');
            return [
                'status' => false,
                'message' => $finalMsg,
                'terminal' => $this->isTerminalIdentityError($finalMsg),
            ];
        }

        if (! is_array($json)) {
            return ['status' => false, 'message' => 'The verification service returned an invalid response.'];
        }

        // Fail closed: no status fields, a '1', or a not-found
        // message is not a verification. Identity modes need
        // matching identity evidence; job modes need a job state
        // that is not an explicit failure.
        $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
        $jobModes = ['validation', 'validation_status', 'clearance', 'clearance_status', 'personalization', 'personalization_status'];
        if (in_array($mode, $jobModes, true)) {
            $looksSuccessful = \App\Services\Verification\EvidenceGate::classifyJob($json) !== 'failed'
                && ($json['success'] ?? null) !== false;
        } elseif ($mode === 'nin') {
            $looksSuccessful = \App\Services\Verification\EvidenceGate::identityEvidence($data, (string) $request->input('number'));
        } else {
            $looksSuccessful = \App\Services\Verification\EvidenceGate::identityEvidence($data);
        }
        if (! $looksSuccessful) {
            $failureMsg = $this->customerSafeMessage($json['message'] ?? null, 'Identity record not found for the details provided.');
            return [
                'status' => false,
                'message' => $failureMsg,
                'terminal' => $this->isTerminalIdentityError($failureMsg),
            ];
        }

        return [
            'status' => true,
            'message' => 'Verification successful.',
            'data' => $this->customerPayload($json['data'] ?? $json),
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
        $nin = trim($validated['nin']);

        // Bind the check to a validation record the caller owns whose
        // identifier is the supplied NIN. Without that match nothing is
        // queried, returned or changed.
        $record = $this->findOwnedStatusRecord($user, 'validation_status', $nin, $validated['result_id'] ?? null);
        if (!$record) {
            return response()->json([
                'status' => false,
                'message' => 'We could not find a validation record for this request on your account.',
            ], 403);
        }

        // A finished record keeps its outcome. Status sync never flips a
        // successful record to failed or a failed record to successful.
        if ($this->isTerminalRecordStatus($record->status)) {
            return response()->json($this->recordStatusPayload($record));
        }

        $validationMode = \App\Models\SystemSetting::get('nin_validation_mode', 'auto');
        if ($validationMode === 'manual') {
            $payload = $this->recordStatusPayload($record);

            return response()->json($payload);
        }

        $provider = $this->pickProviderForMode('validation_status');
        if (!$provider) {
            return response()->json(['status' => false, 'message' => 'Validation status check is temporarily unavailable. Please try again shortly.'], 503);
        }

        // Query with the NIN bound to the owned record, and take any
        // transaction reference from that record only.
        $recordData = is_array($record->response_data) ? $record->response_data : [];
        $txId = $recordData['transaction_id'] ?? $recordData['reference_id'] ?? null;

        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            $client = new DataVerifyClient($provider);
            $dvRes = $client->checkNinValidationStatus($nin, $txId ? (string) $txId : null);
            $response = [
                'status' => $dvRes['ok'] || !empty($dvRes['data']),
                'message' => $dvRes['message'],
                'data' => [
                    'success' => $dvRes['status'] === 'successful',
                    'in-progress' => $dvRes['status'] === 'pending',
                    'data' => $dvRes['data'],
                    'message' => $dvRes['message'],
                ],
            ];
        } else {
            $response = $this->callRobostTechProvider($provider, new Request(['number' => $nin]), 'validation_status');
        }

        if (!$response['status']) {
            return response()->json(['status' => false, 'message' => 'We could not check the status right now. Please try again shortly.'], 502);
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $classified = \App\Services\Verification\EvidenceGate::classifyJob(is_array($response['data'] ?? null) ? $response['data'] : $data);
        $apiStatus = strtolower((string) ($data['request_status'] ?? $data['status'] ?? ''));
        $success = $classified === 'successful';
        $inProgress = !$success && (($data['in-progress'] ?? $data['in_progress'] ?? false) === true
            || in_array($apiStatus, ['sent', 'uploaded', 'pending', 'processing', 'in_progress', 'in-progress'], true));
        // Only an explicit failure finishes the record as failed. An
        // unclear reply leaves it pending for a later check.
        $failed = !$success && !$inProgress && $classified === 'failed';
        $inProgress = $inProgress || (!$success && !$failed);
        $uiState = $success ? 'completed' : ($failed ? 'failed' : 'in_progress');

        // Re-check the record is still non-terminal before writing, so a
        // record finished elsewhere is not overwritten by this sync.
        $fresh = VerificationResult::where('id', $record->id)
            ->where('user_id', $user->id)
            ->first();
        if ($fresh && !$this->isTerminalRecordStatus($fresh->status) && $this->recordMatchesNin($fresh, $nin)) {
            $payload = is_array($fresh->response_data) ? $fresh->response_data : [];
            $payload['validation_status'] = $data;
            $fresh->response_data = $payload;
            $fresh->status = $success ? 'successful' : ($failed ? 'failed' : 'pending');
            $fresh->save();
            $record = $fresh;
        }

        return response()->json([
            'status' => true,
            'message' => $success
                ? 'Your validation was completed successfully.'
                : ($failed ? 'Your validation was not successful.' : 'Your validation is still being processed.'),
            'ui_state' => $uiState,
            'record_status' => $record->canonical() ?? $record->status,
            'result_id' => $record->id,
            'reference_id' => $record->reference_id,
            'data' => [
                'success' => $success,
                'in-progress' => $inProgress,
                'status' => $record->canonical() ?? $record->status,
            ],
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
            return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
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
                'message' => 'Verification is temporarily unavailable. Please try again shortly.',
            ];
        }

        if (! $response->successful()) {
            return [
                'status' => false,
                'message' => 'Verification is temporarily unavailable. Please try again shortly.',
            ];
        }

        $json = $response->json();
        if (! is_array($json)) {
            return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
        }

        $data = null;
        if (isset($json['data']) && is_array($json['data'])) {
            $data = $json['data'];
        } elseif (isset($json['user_data']) && is_array($json['user_data'])) {
            $data = $json['user_data'];
        }

        if (!\App\Services\Verification\EvidenceGate::identityEvidence($data ?? $json)) {
            return ['status' => false, 'message' => $this->customerSafeMessage($json['message'] ?? null, 'Identity record not found for the details provided.')];
        }

        return ['status' => true, 'data' => $this->customerPayload($data ?? $json), 'provider' => 'Legacy API'];
    }

    /**
     * Price for a paid mode, derived on the server from the mode alone.
     * Client input never selects the price. A configured price for this
     * exact mode may apply, but a zero or missing price falls back to
     * the mode price, so a paid mode is never free.
     */
    private function determinePrice(string $mode, ?CustomApi $provider): float
    {
        $fallbacks = [
            'nin' => 200.0,
            'phone' => 200.0,
            'demographic' => 200.0,
            'tracking' => 300.0,
            'validation' => 200.0,
            'selfie' => 500.0,
            'share_code' => 200.0,
        ];
        $fallback = $fallbacks[$mode] ?? 200.0;
        $user = Auth::user();

        if ($provider) {
            $type = $provider->verificationTypes()
                ->where('type_key', $mode)
                ->where('status', true)
                ->first();
            if ($type && $type->price !== null && (float) $type->price > 0) {
                $basePrice = (float) $type->price;
                $price = \App\Services\Pricing\PriceResolverService::isEligibleAgent($user)
                    ? \App\Services\Pricing\PriceResolverService::getAgentPrice($mode, $basePrice)
                    : $basePrice;

                return $price > 0 ? $price : $fallback;
            }
        }

        $price = \App\Services\Pricing\PriceResolverService::resolve($user, $mode, $fallback);

        return $price > 0 ? $price : $fallback;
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

    private function isTerminalIdentityError(string $message): bool
    {
        return \App\Services\Verification\SmartSwitcherService::classifyProviderError($message)['terminal'];
    }

    private function isTechnicalError(string $message): bool
    {
        return \App\Services\Verification\SmartSwitcherService::classifyProviderError($message)['technical'];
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

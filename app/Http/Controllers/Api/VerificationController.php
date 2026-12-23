<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\VerificationResult;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\NinAuth\NinAuthClient;
use App\Services\PaidActionService;
use App\Services\Speedmap\SpeedmapClient;
use App\Services\Vuvaa\VuvaaClient;
use App\Services\Verification\SmartSwitcherService;
use App\Services\VerificationResultService;
use App\Support\DeprecatedProviders;
use App\Support\NetworkBandResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class VerificationController extends Controller
{
    public function verifyNin(Request $request)
    {
        if ($request->input('mode') === 'demographic' && !$request->filled('dob') && $request->filled('dateOfBirth')) {
            $request->merge(['dob' => $request->input('dateOfBirth')]);
        }

        $request->validate([
            'number' => ['required_unless:mode,demographic', 'nullable', 'string'],
            'firstname' => ['required_if:mode,demographic', 'nullable', 'string'],
            'lastname' => ['required_if:mode,demographic', 'nullable', 'string'],
            'middlename' => ['nullable', 'string'],
            'dob' => ['required_if:mode,demographic', 'nullable', 'string'],
            'dateOfBirth' => ['nullable', 'string'],
            'gender' => ['required_if:mode,demographic', 'nullable', 'string'],
            'mode' => ['required', 'in:nin,phone,demographic'],
        ]);

        // Canonicalise identifiers before any debit (P2-24).
        if ($request->mode === 'nin') {
            $digits = preg_replace('/\D+/', '', (string) $request->number);
            if (!preg_match('/^\d{11}$/', $digits)) {
                return response()->json(['status' => false, 'message' => 'NIN must be exactly 11 digits.'], 422);
            }
            $request->merge(['number' => $digits]);
        } elseif ($request->mode === 'phone') {
            $digits = preg_replace('/\D+/', '', (string) $request->number);
            if (str_starts_with($digits, '234')) $digits = '0' . substr($digits, 3);
            if (!preg_match('/^0\d{10}$/', $digits)) {
                return response()->json(['status' => false, 'message' => 'Phone number must be a valid Nigerian number.'], 422);
            }
            $request->merge(['number' => $digits]);
        }

        $user = $request->user();

        // Developer NIN is Speedmap-only (ruled 2026-12-23): the
        // ₦80 developer price is backed by the negotiated Speedmap
        // cost, so there is NO fallback to DataVerify or any other
        // provider. On failure PaidActionService refunds in full.
        // Retail web routing is unchanged. Demographic mode cannot
        // be served (no reverse lookup) and is refused before debit.
        if ($request->mode === 'demographic') {
            return response()->json(['status' => false, 'message' => 'Demographic mode is not available on the developer API. Use mode nin or phone.'], 422);
        }

        $activeProviders = CustomApi::query()
            ->whereIn('service_type', ['nin', 'nin_verification'])
            ->where('status', true)
            ->orderBy('priority', 'asc')
            ->get()
            ->filter(fn (CustomApi $provider) => SpeedmapClient::isSpeedmapProvider($provider)
                && SpeedmapClient::isConfigured($provider))
            ->values();

        if (count($activeProviders) === 0) {
            return response()->json(['status' => false, 'message' => 'NIN verification is temporarily unavailable. Please try again shortly.'], 503);
        }

        // Use custom price for user if set, or global developer api nin price setting
        $firstProvider = $activeProviders[0];
        $price = (float) $user->getDeveloperApiPrice('developer_api_nin_price', 80.0);

        // Concurrency lock: prevent duplicate debits from rapid API client retries
        $lockTarget = $request->filled('number') 
            ? (string) $request->number 
            : ($request->input('firstname') . '_' . $request->input('lastname') . '_' . ($request->input('dob') ?: $request->input('dateOfBirth')));
        $lockKey = "api_nin_lock_{$user->id}_{$request->mode}_" . md5($lockTarget);
        $lock = Cache::lock($lockKey, 20);

        if (!$lock->get()) {
            return response()->json(['status' => false, 'message' => 'A verification request for this query is already in progress. Please wait.', 'error' => 'conflict'], 409);
        }

        try {
            $paid = app(PaidActionService::class)->run($user, $price, 'API: NIN Verification', 'NINAPI', function () use ($activeProviders, $request, $user) {
                $errors = [];
                foreach ($activeProviders as $provider) {
                    try {
                        $result = $this->tryProvider($provider, $request, $user);
                        if ($result['status']) {
                            return $result;
                        }
                        $errMsg = (string) ($result['message'] ?? 'Verification failed.');
                        $errors[] = $errMsg;
                        Log::warning('API NIN verification attempt failed.', ['provider' => $provider->name, 'error' => $errMsg]);

                        // Terminal identity error: halt failover to avoid API overcharge.
                        $isTerminal = $this->isTerminalIdentityError($errMsg);
                        if ($isTerminal) {
                            Log::info("API Provider {$provider->name} returned terminal result: '{$errMsg}'. Halting failover to prevent API overcharge.");
                            throw new \RuntimeException($this->safeMessage($errMsg));
                        }
                    } catch (\Throwable $e) {
                        $msg = $e->getMessage();
                        $lower = strtolower($msg);
                        if (str_contains($lower, 'curl error') || str_contains($lower, 'could not resolve host') || str_contains($lower, 'connection timed out') || str_contains($lower, 'failed to connect')) {
                            $msg = 'Provider service temporarily unavailable.';
                        }
                        $errors[] = $msg;
                        Log::warning("API Provider failover: {$provider->name} failed.", ['error' => $e->getMessage()]);

                        if ($this->isTerminalIdentityError($msg)) {
                            throw new \RuntimeException($this->safeMessage($msg));
                        }
                    }
                }

                // Prioritize user/data errors if present. Provider
                // names and raw errors stay in the log; the caller
                // only ever sees plain copy about their own record.
                Log::warning('API NIN verification failed on every route.', ['errors' => $errors]);
                $prioritized = null;
                foreach ($errors as $err) {
                    $lowerErr = strtolower($err);
                    if (str_contains($lowerErr, 'invalid nin') || str_contains($lowerErr, 'not found') || str_contains($lowerErr, 'no record')) {
                        $prioritized = $err;
                        break;
                    }
                }

                throw new \RuntimeException($this->safeMessage($prioritized ?: ($errors[0] ?? null), 'Verification is temporarily unavailable. Please try again shortly.'));
            });

            if (!$paid['ok']) {
                $code = !empty($paid['spend_cap']) ? 429 : ((!empty($paid['conflict']) || !empty($paid['pending'])) ? 409 : (isset($paid['txId']) ? 502 : 402));
                return response()->json(array_filter(['status' => false, 'message' => $paid['message'], 'error' => $paid['error'] ?? null, 'daily_spend_cap_kobo' => $paid['daily_spend_cap_kobo'] ?? null, 'spent_today_kobo' => $paid['spent_today_kobo'] ?? null], fn ($v) => $v !== null), $code);
            }

            return response()->json($paid['result']);
        } finally {
            optional($lock)->release();
        }
    }

    private function tryProvider(CustomApi $provider, Request $request, $user): array
    {
        $endpoint = (string) $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];

        if (DeprecatedProviders::isDeprecated($provider) || VuvaaClient::isVuvaaProvider($provider)) {
            return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
        }

        if (SpeedmapClient::isSpeedmapProvider($provider)) {
            if (! SpeedmapClient::isConfigured($provider)) {
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
            $client = new SpeedmapClient($provider);
            $attestation = \App\Services\DeveloperApi\DeveloperApiGuard::attestation($request);
            $result = match ((string) $request->mode) {
                'nin' => $client->verifyNin((string) $request->number, $attestation),
                'phone' => $client->verifyPhone((string) $request->number, $attestation),
                default => ['ok' => false, 'message' => 'This verification mode is not available. Please try another mode.', 'data' => []],
            };
            if (empty($result['ok'])) {
                Log::warning('API NIN verification attempt failed.', ['provider' => $provider->name, 'error' => $result['message'] ?? null]);
                return ['status' => false, 'message' => $this->safeMessage($result['message'] ?? null)];
            }
            $data = is_array($result['data'] ?? null) ? $result['data'] : [];
            $vr = app(VerificationResultService::class)->create($user, 'nin_verification', (string) $request->number, (string) $provider->name, $data, 'successful');
            return [
                'status' => true,
                'message' => 'NIN verified.',
                'id' => $vr->public_id, 'result_id' => $vr->id,
                'reference_id' => $vr->reference_id,
                'slip_url' => URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $vr->id, 'type' => 'premium_slip']),
                'data' => $this->sanitizeResultData($data),
            ];
        }

        if (NinAuthClient::isNinAuthProvider($provider)) {
            if (!NinAuthClient::isConfigured($provider)) {
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
            $client = new NinAuthClient($provider);
            $result = match ((string) $request->mode) {
                'nin' => $client->verifyRawNin((string) $request->number),
                'phone' => $client->verifyPhoneNumber((string) $request->number),
                'share_code' => $client->verifyShareCode((string) ($request->share_code ?: $request->number)),
                'selfie' => $client->verifyInPerson((string) $request->number, (string) $request->selfie),
                default => ['ok' => false, 'message' => 'This verification mode is not available. Please try another mode.', 'data' => []],
            };
            if (empty($result['ok'])) {
                Log::warning('API NIN verification attempt failed.', ['provider' => $provider->name, 'error' => $result['message'] ?? null]);
                return ['status' => false, 'message' => $this->safeMessage($result['message'] ?? null)];
            }
            $data = is_array($result['data'] ?? null) ? $result['data'] : [];
            $vr = app(VerificationResultService::class)->create($user, 'nin_verification', (string) $request->number, (string) $provider->name, $data, 'successful');
            return [
                'status' => true,
                'message' => 'NIN verified.',
                'id' => $vr->public_id, 'result_id' => $vr->id,
                'reference_id' => $vr->reference_id,
                'slip_url' => URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $vr->id, 'type' => 'premium_slip']),
                'data' => $this->sanitizeResultData($data),
            ];
        }

        if (strtolower((string) $provider->provider_identifier) === 'robosttech') {
            $robost = $this->callRobostTechNin($provider, (string) $request->mode, (string) $request->number);
            if ($robost['status']) {
                $data = $robost['data'] ?? [];
                $identifier = (string) (
                    $request->number 
                    ?: ($data['nin'] ?? null) 
                    ?: trim(($request->firstname ?? '') . ' ' . ($request->lastname ?? ''))
                );
                $vr = app(VerificationResultService::class)->create($user, 'nin_verification', $identifier, (string) $provider->name, $data, 'successful');

                return [
                    'status' => true,
                    'message' => 'NIN verified.',
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $vr->reference_id,
                    'slip_url' => URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $vr->id, 'type' => 'premium_slip']),
                    'data' => $this->sanitizeResultData($data),
                ];
            }
            Log::warning('API NIN verification attempt failed.', ['provider' => $provider->name, 'error' => $robost['message'] ?? null]);
            return ['status' => false, 'message' => $this->safeMessage($robost['message'] ?? null)];
        }

        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            $client = new DataVerifyClient($provider);
            $dataverify = $client->verify((string) $request->mode, [
                'number' => (string) $request->number,
                'firstname' => (string) $request->firstname,
                'lastname' => (string) $request->lastname,
                'dob' => (string) $request->dob,
                'gender' => (string) ($request->gender ?? ''),
            ]);
            if ($dataverify['ok']) {
                $data = $dataverify['data'] ?? [];
                $vr = app(VerificationResultService::class)->create($user, 'nin_verification', (string) $request->number, (string) $provider->name, $data, 'successful');

                return [
                    'status' => true,
                    'message' => 'NIN verified.',
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $vr->reference_id,
                    'slip_url' => URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $vr->id, 'type' => 'premium_slip']),
                    'data' => $this->sanitizeResultData($data),
                ];
            }
            Log::warning('API NIN verification attempt failed.', ['provider' => $provider->name, 'error' => $dataverify['message'] ?? null]);
            return ['status' => false, 'message' => $this->safeMessage($dataverify['message'] ?? null)];
        }

        // Generic Provider logic
        $slug = $request->mode === 'phone' ? 'nin_phone' : 'nin';
        $url = str_replace('/nin', '/' . $slug, rtrim($endpoint, '/')) . '/' . $request->number;
        $http = Http::timeout(60);
        if (!empty($headers)) {
            $http = $http->withHeaders($headers);
        }

        $response = $http->post($url, [
            'firstname' => $request->firstname,
            'lastname' => $request->lastname,
            'dob' => $request->dob,
        ]);

        $resJson = $response->json() ?? [];
        $resStatus = $resJson['status'] ?? null;
        if ($response->successful() && ($resStatus === 'success' || $resStatus === true) && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
            $data = $response->json()['data'] ?? $response->json();
            $vr = app(VerificationResultService::class)->create($user, 'nin_verification', (string) $request->number, (string) $provider->name, $data, 'successful');
            return [
                'status' => true,
                'message' => 'NIN verified.',
                'id' => $vr->public_id, 'result_id' => $vr->id,
                'reference_id' => $vr->reference_id,
                'slip_url' => URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $vr->id, 'type' => 'premium_slip']),
                'data' => $this->sanitizeResultData(is_array($data) ? $data : []),
            ];
        }

        Log::warning('API NIN verification attempt failed.', ['provider' => $provider->name, 'error' => $resJson['message'] ?? $resJson['detail'] ?? null]);
        return ['status' => false, 'message' => $this->safeMessage($resJson['message'] ?? $resJson['detail'] ?? null)];
    }

    private function pickProviderForMode(string $mode): ?CustomApi
    {
        $providers = CustomApi::query()
            ->where('service_type', 'nin_verification')
            ->where('status', true)
            ->orderBy('priority', 'asc')
            ->get();

        if ($providers->isEmpty()) {
            return null;
        }

        // For phone & demographic search: Robosttech is the first choice
        if ($mode === 'phone' || $mode === 'demographic') {
            $robost = $providers->first(fn (CustomApi $p) => strtolower((string)$p->provider_identifier) === 'robosttech');
            if ($robost) {
                return $robost;
            }
        }

        if (in_array($mode, NinAuthClient::SUPPORTED_MODES, true)) {
            $ninauth = $providers->first(fn (CustomApi $p) => NinAuthClient::isNinAuthProvider($p) && NinAuthClient::isConfigured($p));
            if ($ninauth) {
                return $ninauth;
            }
        }

        foreach ($providers as $p) {
            if (VuvaaClient::isVuvaaProvider($p)) {
                continue;
            }
            return $p;
        }

        return null;
    }

    /**
     * @return array{status:bool,message?:string,data?:array}
     */
    private function callRobostTechNin(CustomApi $provider, string $mode, string $number): array
    {
        $map = [
            'nin' => 'nin_verify',
            'phone' => 'nin_phone',
            'demographic' => 'nin_demo',
        ];
        $path = $map[$mode] ?? 'nin_verify';
        $url = $this->resolveRobostEndpoint((string) $provider->endpoint, $path);

        $headers = is_array($provider->headers) ? $provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';
        if (!empty($provider->api_key) && empty($headers['api-key'])) {
            $headers['api-key'] = (string) $provider->api_key;
        }

        if ($mode === 'demographic') {
            $dob = trim((string) (request()->input('dateOfBirth') ?: request()->input('dob')));
            $formattedDob = $dob;
            try {
                if ($dob !== '') {
                    $formattedDob = \Carbon\Carbon::parse($dob)->format('Y-m-d');
                }
            } catch (\Throwable $e) {}

            $genderRaw = strtolower(trim((string) request()->input('gender')));
            $gender = in_array($genderRaw, ['m', 'male'], true) 
                ? 'male' 
                : (in_array($genderRaw, ['f', 'female'], true) ? 'female' : $genderRaw);

            $payload = [
                'firstname' => strtoupper(trim((string) request()->input('firstname'))),
                'lastname' => strtoupper(trim((string) request()->input('lastname'))),
                'middlename' => strtoupper(trim((string) request()->input('middlename', ''))),
                'gender' => $gender,
                'dateOfBirth' => $formattedDob,
                'dob' => $formattedDob,
            ];
        } elseif ($mode === 'phone') {
            $payload = ['phone' => trim($number)];
        } else {
            $payload = ['nin' => trim($number)];
        }

        $res = Http::timeout((int) ($provider->timeout_seconds ?: 60))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->post($url, $payload);
        $json = $res->json();
        if (! $res->successful()) {
            return [
                'status' => false,
                'message' => (is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null) ?: 'Verification failed.',
            ];
        }
        if (! is_array($json)) {
            return ['status' => false, 'message' => 'The verification service returned an invalid response.'];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
        $looksSuccessful = \App\Services\Verification\EvidenceGate::identityEvidence($data);
        if (! $looksSuccessful) {
            return ['status' => false, 'message' => (string) ($json['message'] ?? 'Verification was not successful.')];
        }

        return [
            'status' => true,
            'message' => (string) ($json['message'] ?? 'Verification successful'),
            'data' => is_array($json['data'] ?? null) ? $json['data'] : $json,
        ];
    }

    private function resolveRobostEndpoint(string $configured, string $path): string
    {
        $configured = trim($configured);
        if ($configured === '') {
            return 'https://robosttech.com/api/' . $path;
        }

        $trimmed = rtrim($configured, '/');
        $knownPaths = [
            'nin_verify', 'nin_phone', 'nin_demo', 'validation', 
            'validation_status', 'clearance', 'clearance_status'
        ];
        foreach ($knownPaths as $knownPath) {
            if (str_ends_with(strtolower($trimmed), '/' . $knownPath) || strtolower($trimmed) === 'https://robosttech.com/api/' . $knownPath) {
                return preg_replace('#/' . preg_quote($knownPath, '#') . '$#i', '/' . $path, $trimmed) ?? ('https://robosttech.com/api/' . $path);
            }
        }

        return $trimmed . '/' . $path;
    }


    public function verifyBvn(Request $request)
    {
        $request->validate([
            'number' => ['required', 'string'],
            'firstname' => ['nullable', 'string'],
            'lastname' => ['nullable', 'string'],
            'dob' => ['nullable', 'string'],
            'type' => ['required', 'in:basic,premium'],
        ]);

        $bvnDigits = preg_replace('/\D+/', '', (string) $request->number);
        if (!preg_match('/^\d{11}$/', $bvnDigits)) {
            return response()->json(['status' => false, 'message' => 'BVN must be exactly 11 digits.'], 422);
        }
        $request->merge(['number' => $bvnDigits]);

        $user = $request->user();

        // Priority order with failover, same as NIN. Speedmap leads
        // when configured; an unconfigured row is never a candidate.
        $providers = CustomApi::query()
            ->where('service_type', 'bvn_verification')
            ->where('status', true)
            ->orderBy('priority', 'asc')
            ->get()
            ->reject(fn (CustomApi $provider) => DeprecatedProviders::isDeprecated($provider)
                || VuvaaClient::isVuvaaProvider($provider)
                || (SpeedmapClient::isSpeedmapProvider($provider) && ! SpeedmapClient::isConfigured($provider)))
            ->sortBy(fn (CustomApi $provider) => SpeedmapClient::isSpeedmapProvider($provider) ? -1 : (int) $provider->priority)
            ->values();

        if ($providers->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'BVN verification is temporarily unavailable. Please try again shortly.'], 503);
        }

        $mode = $request->type;
        $settingKey = $mode === 'premium' ? 'developer_api_bvn_premium_price' : 'developer_api_bvn_basic_price';
        $fallback = (float) ($mode === 'premium'
            ? \App\Models\SystemSetting::get('bvn_premium_price', 500.0)
            : \App\Models\SystemSetting::get('bvn_basic_price', 100.0));
        $price = (float) $user->getDeveloperApiPrice($settingKey, $fallback);

        $paid = app(PaidActionService::class)->run($user, $price, 'API: BVN Verification', 'BVNAPI',
            function () use ($providers, $request, $user) {
                $errors = [];
                foreach ($providers as $provider) {
                    try {
                        $result = $this->tryBvnProvider($provider, $request, $user);
                        if ($result['status']) {
                            return $result;
                        }
                        $errors[] = (string) ($result['message'] ?? 'Verification failed.');
                        Log::warning('API BVN verification attempt failed.', ['provider' => $provider->name, 'error' => $errors[array_key_last($errors)]]);
                        if ($this->isTerminalIdentityError($errors[array_key_last($errors)])) {
                            break;
                        }
                    } catch (\Throwable $e) {
                        $errors[] = $e->getMessage();
                        Log::warning('API BVN provider failover.', ['provider' => $provider->name, 'error' => $e->getMessage()]);
                        if ($this->isTerminalIdentityError($e->getMessage())) {
                            break;
                        }
                    }
                }

                $message = $this->safeMessage($errors[0] ?? null);
                app(VerificationResultService::class)->create(
                    $user, 'bvn_verification', (string) $request->number,
                    (string) $providers->first()->name, ['error' => $message], 'failed'
                );
                throw new \RuntimeException($message);
            });

        if (!$paid['ok']) {
            $code = !empty($paid['spend_cap']) ? 429 : ((!empty($paid['conflict']) || !empty($paid['pending'])) ? 409 : (isset($paid['txId']) ? 502 : 402));
            return response()->json(array_filter(['status' => false, 'message' => $paid['message'], 'error' => $paid['error'] ?? null, 'daily_spend_cap_kobo' => $paid['daily_spend_cap_kobo'] ?? null, 'spent_today_kobo' => $paid['spent_today_kobo'] ?? null], fn ($v) => $v !== null), $code);
        }

        return response()->json($paid['result']);
    }

    private function tryBvnProvider(CustomApi $provider, Request $request, $user): array
    {
        if (SpeedmapClient::isSpeedmapProvider($provider)) {
            $client = new SpeedmapClient($provider);
            $attestation = \App\Services\DeveloperApi\DeveloperApiGuard::attestation($request);
            $result = $request->type === 'premium'
                ? $client->verifyService('bvn-advanced', ['bvn' => (string) $request->number], $attestation)
                : $client->verifyBvn((string) $request->number, $attestation);
            if (empty($result['ok'])) {
                return ['status' => false, 'message' => $this->safeMessage($result['message'] ?? null)];
            }
            $data = is_array($result['data'] ?? null) ? $result['data'] : [];
            $stored = app(VerificationResultService::class)->create(
                $user, 'bvn_verification', (string) $request->number,
                (string) $provider->name, $data, 'successful'
            );

            return [
                'status' => true,
                'message' => 'BVN verified.',
                'id' => $stored->public_id, 'result_id' => $stored->id,
                'reference_id' => $stored->reference_id,
                'data' => $this->sanitizeResultData($data),
            ];
        }

        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            $client = new DataVerifyClient($provider);
            $result = $client->verifyBvn((string) $request->number, (string) $request->type);
            if (empty($result['ok'])) {
                return ['status' => false, 'message' => $this->safeMessage($result['message'] ?? null)];
            }
            $data = is_array($result['data'] ?? null) ? $result['data'] : [];
            $stored = app(VerificationResultService::class)->create(
                $user, 'bvn_verification', (string) $request->number,
                (string) $provider->name, $data, 'successful'
            );

            return [
                'status' => true,
                'message' => 'BVN verified.',
                'id' => $stored->public_id, 'result_id' => $stored->id,
                'reference_id' => $stored->reference_id,
                'data' => $this->sanitizeResultData($data),
            ];
        }

        // Generic provider logic
        $url = rtrim((string) $provider->endpoint, '/') . '/' . $request->number . '?type=' . $request->type;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $http = Http::timeout(60);
        if (!empty($headers)) {
            $http = $http->withHeaders($headers);
        }
        $response = $http->post($url, [
            'firstname' => $request->firstname,
            'lastname' => $request->lastname,
            'dob' => $request->dob,
        ]);

        if ($response->successful() && ($response['status'] ?? null) === 'success'
            && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
            $data = $response->json()['data'] ?? $response->json();
            $stored = app(VerificationResultService::class)->create(
                $user, 'bvn_verification', (string) $request->number,
                (string) $provider->name, is_array($data) ? $data : [], 'successful'
            );

            return [
                'status' => true,
                'message' => 'BVN verified.',
                'id' => $stored->public_id, 'result_id' => $stored->id,
                'reference_id' => $stored->reference_id,
                'data' => $this->sanitizeResultData(is_array($data) ? $data : []),
            ];
        }

        return ['status' => false, 'message' => $this->safeMessage($response['message'] ?? $response['detail'] ?? null)];
    }

    public function getResult(Request $request, string $id)
    {
        $user = $request->user();
        // Opaque vrf_ handle; legacy numeric accepted. Missing and
        // not-yours both 404: no existence oracle.
        $result = VerificationResult::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('public_id', $id)->when(is_numeric($id), fn ($w) => $w->orWhere('id', (int) $id)))
            ->first();
        if (! $result) {
            return response()->json(['status' => false, 'message' => 'Verification not found.'], 404);
        }

        // Log the access to the verification result
        activity()
            ->performedOn($result)
            ->causedBy($user)
            ->withProperty('ip', $request->ip())
            ->log('viewed_verification_result');

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $result->public_id, 'result_id' => $result->id,
                'service_type' => $result->service_type,
                'identifier' => $result->identifier,
                'provider_name' => $this->bandLabel($result->getRawOriginal('provider_name') ?? $result->provider_name),
                'status' => VerificationResult::canonicalStatus($result->status) ?? $result->status,
                'reference_id' => $result->reference_id,
                'resolved_new_tracking_id' => $result->resolved_new_tracking_id,
                'result' => $this->sanitizeResultData(is_array($result->response_data) ? $result->response_data : []),
                'created_at' => $result->created_at,
                'updated_at' => $result->updated_at,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Erasure (data-subject right, exercised by the developer who
     * owns the record): strips payload/photo/identifier, keeps
     * reference/status/charge. Not-yours and missing both 404.
     */
    public function eraseResult(Request $request, string $id)
    {
        $user = $request->user();
        $result = VerificationResult::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('public_id', $id)->when(is_numeric($id), fn ($w) => $w->orWhere('id', (int) $id)))
            ->first();
        if (! $result) {
            return response()->json(['status' => false, 'message' => 'Verification not found.'], 404);
        }
        $result->erasePersonalData();
        activity()->performedOn($result)->causedBy($user)
            ->withProperty('ip', $request->ip())->log('erased_verification_result');

        return response()->json([
            'status' => true,
            'message' => 'Verification personal data erased.',
            'id' => $result->public_id,
            'reference_id' => $result->reference_id,
            'result_status' => VerificationResult::canonicalStatus($result->status) ?? $result->status,
            'amount_charged_kobo' => $result->amount_charged_kobo,
            'data_erased_at' => $result->data_erased_at?->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function verifyClearance(Request $request)
    {
        $request->validate([
            'tracking_id' => ['nullable', 'string', 'max:120'],
            'number' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:255'],
            'mode' => ['nullable', 'in:submit,status'],
        ]);

        $trackingId = strtoupper(trim((string) ($request->tracking_id ?: $request->number)));
        if ($trackingId === '') {
            return response()->json(['status' => false, 'message' => 'The tracking_id or number field is required.'], 422);
        }

        $user = $request->user();
        $mode = $request->input('mode', 'submit');
        $category = trim((string) $request->input('category', 'Improcessing Error'));
        $ipeClearanceMode = \App\Models\SystemSetting::get('ipe_clearance_mode', 'robosttech');

        if ($mode === 'status') {
            $existing = VerificationResult::where(function ($query) use ($trackingId) {
                $query->where('identifier', $trackingId)
                      ->orWhere('reference_id', $trackingId);
            })
            ->where('service_type', 'ipe_clearance')
            // Owner only: records with no owner are never returned to an
            // API caller (P0-28).
            ->where('user_id', $user->id)
            ->latest()
            ->first();

            if (!$existing) {
                // response_data is encrypted at rest, so a lookup by the
                // NEW tracking ID inside the payload is a bounded scan
                // of the owner's recent clearance rows (decrypt in PHP).
                $existing = VerificationResult::where('user_id', $user->id)
                    ->where('service_type', 'ipe_clearance')
                    ->latest()->limit(200)->get()
                    ->first(fn ($r) => strtoupper((string) data_get($r->response_data, 'new_tracking_id')) === $trackingId
                        || strtoupper((string) data_get($r->response_data, 'tracking_id')) === $trackingId);
            }
            if (!$existing) {
                return response()->json([
                    'status' => false,
                    'message' => 'No clearance application found for this tracking ID.',
                ], 404);
            }

            // Status mode polls the provider, same as web (P2-15).
            // Success still requires a NEW tracking ID.
            if (!$existing->isTerminal()) {
                try {
                    $switcher = app(SmartSwitcherService::class);
                    foreach ($switcher->getCandidateProviders('clearance_status') as $candidate) {
                        $poll = $switcher->callProvider($candidate, $request, 'clearance_status');
                        $newTid = VerificationResult::extractNewTrackingId($poll['data'] ?? [], $trackingId);
                        if ($newTid) {
                            $data = is_array($existing->response_data) ? $existing->response_data : [];
                            $data['new_tracking_id'] = $newTid;
                            $existing->update(['status' => 'successful', 'response_data' => $data]);
                        }
                        break;
                    }
                } catch (\Throwable $e) {
                    Log::warning('API clearance status poll failed', ['result_id' => $existing->id]);
                }
                $existing->refresh();
            }

            return response()->json([
                'status' => true,
                'message' => 'Clearance record retrieved.',
                'id' => $existing->public_id, 'result_id' => $existing->id,
                'reference_id' => $existing->reference_id,
                'data' => [
                    'tracking_id' => $existing->identifier,
                    'new_tracking_id' => $existing->resolved_new_tracking_id,
                    'reference_id' => $existing->reference_id,
                    'status' => VerificationResult::canonicalStatus($existing->status) ?? $existing->status,
                    'category' => data_get($existing->response_data, 'category', 'Improcessing Error'),
                ],
            ]);
        }

        // Mode: submit
        $price = (float) $user->getDeveloperApiPrice('developer_api_ipe_clearance_price', 700.0);

        $lockKey = "api_ipe_lock_{$user->id}_" . md5($trackingId);
        $lock = Cache::lock($lockKey, 20);
        if (!$lock->get()) {
            return response()->json(['status' => false, 'message' => 'A clearance request for this tracking ID is already in progress. Please wait.', 'error' => 'conflict'], 409);
        }

        try {
            $paid = app(PaidActionService::class)->run($user, $price, 'API: IPE Clearance (' . $trackingId . ')', 'CLEARAPI', function ($walletTxId) use ($trackingId, $category, $user, $price, $ipeClearanceMode) {
                $referenceId = 'CLR-' . strtoupper(bin2hex(random_bytes(8)));

                if ($ipeClearanceMode !== 'manual') {
                    $dvProvider = CustomApi::query()->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])->where('status', true)->where(function ($q) {
                        $q->where('provider_identifier', 'dataverify')->orWhere('endpoint', 'like', '%dataverify%');
                    })->first();

                    $robostProvider = CustomApi::query()->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])->where('status', true)->where(function ($q) {
                        $q->where('provider_identifier', 'robosttech')->orWhere('endpoint', 'like', '%robosttech%');
                    })->first();

                    $svcController = app(\App\Http\Controllers\Service\VerificationController::class);
                    $robostKey = $svcController->getRobosttechApiKey($robostProvider);
                    $hasRobost = false; // deprecated provider: never a new submission

                    // If Robosttech is primary mode or preferred (first choice in auto/api)
                    if (in_array($ipeClearanceMode, ['robosttech', 'auto', 'api'], true) || ($hasRobost && empty($dvProvider?->api_key))) {
                        $apiCenter = ApiCenter::first();
                        $endpoint = $svcController->resolveRobostEndpoint(
                            (string) ($apiCenter?->robosttech_endpoint_clearance ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                            'clearance'
                        );
                        try {
                            $res = Http::timeout(30)->withHeaders([
                                'api-key' => $robostKey,
                                'Accept' => 'application/json',
                                'Content-Type' => 'application/json'
                            ])->post($endpoint, ['tracking_id' => $trackingId]);

                            $apiData = $res->json();
                            if ($res->successful() || (is_array($apiData) && stripos((string)($apiData['message'] ?? ''), 'already exist') !== false)) {
                                $newTid = VerificationResult::extractNewTrackingId($apiData, $trackingId);
                                $isSuccess = !empty($newTid);
                                $initialStatus = $isSuccess ? 'successful' : 'waiting_for_review';

                                $payload = [
                                    'tracking_id' => $trackingId,
                                    'category' => $category,
                                    'new_tracking_id' => $newTid,
                                    'amount_paid' => (float) $price,
                                    'wallet_transaction_id' => $walletTxId,
                                    'api_response' => $apiData ?: [],
                                ];

                                $vr = VerificationResult::create([
                                    'user_id' => $user->id,
                                    'service_type' => 'ipe_clearance',
                                    'identifier' => $trackingId,
                                    'provider_name' => 'Robosttech',
                                    'status' => $initialStatus,
                                    'reference_id' => $referenceId,
                                    'admin_note' => 'Submitted successfully.',
                                    'response_data' => $payload,
                                ]);

                                return [
                                    'status' => true,
                                    'message' => 'Clearance request submitted successfully.',
                                    'id' => $vr->public_id, 'result_id' => $vr->id,
                                    'reference_id' => $referenceId,
                                    'data' => [
                                        'tracking_id' => $trackingId,
                                        'new_tracking_id' => $newTid,
                                        'status' => $initialStatus,
                                        'category' => $category,
                                    ],
                                ];
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Robosttech API IPE Clearance error: ' . $e->getMessage());
                        }
                    }

                    // DataVerify client fallback
                    $dvClient = new DataVerifyClient($dvProvider);
                    $dvRes = $dvClient->submitIpeClearance($trackingId);

                    if ($dvRes['ok'] ?? false) {
                        $apiData = $dvRes['data'] ?? [];
                        $newTid = VerificationResult::extractNewTrackingId($apiData, $trackingId);
                        $isSuccess = !empty($newTid);
                        $initialStatus = $isSuccess ? 'successful' : 'waiting_for_review';

                        $payload = [
                            'tracking_id' => $trackingId,
                            'category' => $category,
                            'new_tracking_id' => $newTid,
                            'transaction_id' => $dvRes['transaction_id'] ?? null,
                            'amount_paid' => (float) $price,
                            'wallet_transaction_id' => $walletTxId,
                            'api_response' => $apiData,
                        ];

                        $vr = VerificationResult::create([
                            'user_id' => $user->id,
                            'service_type' => 'ipe_clearance',
                            'identifier' => $trackingId,
                            'provider_name' => 'DataVerify',
                            'status' => $initialStatus,
                            'reference_id' => $referenceId,
                            'admin_note' => 'Submitted successfully.',
                            'response_data' => $payload,
                        ]);

                        return [
                            'status' => true,
                            'message' => 'Clearance request submitted successfully.',
                            'id' => $vr->public_id, 'result_id' => $vr->id,
                            'reference_id' => $referenceId,
                            'data' => [
                                'tracking_id' => $trackingId,
                                'new_tracking_id' => $newTid,
                                'status' => $initialStatus,
                                'category' => $category,
                            ],
                        ];
                    }
                }

                if ($ipeClearanceMode !== 'manual') {
                    // Providers could not accept the job. Refund and
                    // say unavailable plainly instead of silently
                    // queueing a manual record (D4).
                    throw new \RuntimeException('Clearance service is currently unavailable. Please try again shortly.');
                }

                $payload = [
                    'tracking_id' => $trackingId,
                    'category' => $category,
                    'amount_paid' => (float) $price,
                    'wallet_transaction_id' => $walletTxId,
                ];

                $vr = VerificationResult::create([
                    'user_id' => $user->id,
                    'service_type' => 'ipe_clearance',
                    'identifier' => $trackingId,
                    'provider_name' => 'ADMIN_MANUAL',
                    'status' => 'waiting_for_review',
                    'reference_id' => $referenceId,
                    'admin_note' => 'Queued for review.',
                    'response_data' => $payload,
                ]);

                return [
                    'status' => true,
                    'message' => 'Clearance request submitted and queued for review.',
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $referenceId,
                    'data' => [
                        'tracking_id' => $trackingId,
                        'status' => 'waiting_for_review',
                        'category' => $category,
                    ],
                ];
            });

            if (!$paid['ok']) {
                $code = !empty($paid['spend_cap']) ? 429 : ((!empty($paid['conflict']) || !empty($paid['pending'])) ? 409 : (isset($paid['txId']) ? 502 : 402));
                return response()->json(array_filter(['status' => false, 'message' => $paid['message'], 'error' => $paid['error'] ?? null, 'daily_spend_cap_kobo' => $paid['daily_spend_cap_kobo'] ?? null, 'spent_today_kobo' => $paid['spent_today_kobo'] ?? null], fn ($v) => $v !== null), $code);
            }

            return response()->json($paid['result']);
        } finally {
            optional($lock)->release();
        }
    }

    public function verifyValidation(Request $request)
    {
        $request->validate([
            'number' => ['nullable', 'string', 'max:120'],
            'nin' => ['nullable', 'string', 'max:120'],
            'validation_reason' => ['nullable', 'string', 'max:255'],
            'mode' => ['nullable', 'in:submit,status'],
        ]);

        $ninNumber = trim((string) ($request->number ?: $request->nin));
        if ($ninNumber === '') {
            return response()->json(['status' => false, 'message' => 'The number or nin field is required.'], 422);
        }

        $user = $request->user();
        $mode = $request->input('mode', 'submit');
        $reason = trim((string) $request->input('validation_reason', 'NIN Validation'));
        $validationMode = \App\Models\SystemSetting::get('nin_validation_mode', 'auto');

        if ($mode === 'status') {
            $existing = VerificationResult::where(function ($query) use ($ninNumber) {
                $query->where('identifier', $ninNumber)
                      ->orWhere('reference_id', $ninNumber);
            })
            ->whereIn('service_type', ['validation', 'nin_validation'])
            // Owner only: records with no owner are never returned to an
            // API caller (P0-28).
            ->where('user_id', $user->id)
            ->latest()
            ->first();

            if (!$existing) {
                return response()->json([
                    'status' => false,
                    'message' => 'No validation application found for this NIN.',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Validation record retrieved.',
                'id' => $existing->public_id, 'result_id' => $existing->id,
                'reference_id' => $existing->reference_id,
                'data' => [
                    'nin' => $existing->identifier,
                    'reference_id' => $existing->reference_id,
                    'status' => VerificationResult::canonicalStatus($existing->status) ?? $existing->status,
                    'validation_reason' => data_get($existing->response_data, 'validation_reason'),
                ],
            ]);
        }

        // Mode: submit
        $price = (float) $user->getDeveloperApiPrice('developer_api_nin_validation_price', 500.0);

        $lockKey = "api_val_lock_{$user->id}_" . md5($ninNumber);
        $lock = Cache::lock($lockKey, 20);
        if (!$lock->get()) {
            return response()->json(['status' => false, 'message' => 'A validation request for this NIN is already in progress. Please wait.', 'error' => 'conflict'], 409);
        }

        try {
            $paid = app(PaidActionService::class)->run($user, $price, 'API: NIN Validation (' . $ninNumber . ')', 'VALAPI', function ($walletTxId) use ($ninNumber, $reason, $user, $price, $validationMode) {
                $referenceId = 'VAL-' . strtoupper(bin2hex(random_bytes(8)));

                if ($validationMode !== 'manual') {
                    $svcController = app(\App\Http\Controllers\Service\VerificationController::class);
                    $robostProvider = CustomApi::query()->whereIn('service_type', ['validation', 'nin_validation', 'nin_verification'])->where('status', true)->where(function ($q) {
                        $q->where('provider_identifier', 'robosttech')->orWhere('endpoint', 'like', '%robosttech%');
                    })->first();
                    $robostKey = $svcController->getRobosttechApiKey($robostProvider);
                    $hasRobost = false; // deprecated provider: never a new submission

                    // Robosttech is the first choice for validation
                    if ($hasRobost && $validationMode !== 'dataverify') {
                        $apiCenter = ApiCenter::first();
                        $endpoint = $svcController->resolveRobostEndpoint(
                            (string) ($apiCenter?->robosttech_endpoint_validation ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                            'validation'
                        );
                        try {
                            $res = Http::timeout(30)->withHeaders([
                                'api-key' => $robostKey,
                                'Accept' => 'application/json',
                                'Content-Type' => 'application/json'
                            ])->post($endpoint, ['nin' => $ninNumber]);

                            $apiData = $res->json();
                            if ($res->successful() || (is_array($apiData) && (stripos((string)($apiData['message'] ?? ''), 'already exist') !== false || ($apiData['exist'] ?? false)))) {
                                $apiStatus = strtolower((string) ($apiData['status'] ?? $apiData['data']['status'] ?? 'waiting_for_review'));
                                $isCompleted = is_array($apiData) && \App\Services\Verification\EvidenceGate::classifyJob($apiData) === 'successful';
                                $initialStatus = $isCompleted ? 'successful' : 'waiting_for_review';

                                $vr = VerificationResult::create([
                                    'user_id' => $user->id,
                                    'service_type' => 'nin_validation',
                                    'identifier' => $ninNumber,
                                    'provider_name' => 'Robosttech',
                                    'status' => $initialStatus,
                                    'reference_id' => $referenceId,
                                    'admin_note' => 'Submitted successfully.',
                                    'response_data' => [
                                        'nin' => $ninNumber,
                                        'validation_reason' => $reason,
                                        'amount_paid' => (float) $price,
                                        'wallet_transaction_id' => $walletTxId,
                                        'api_response' => $apiData ?: [],
                                    ],
                                ]);

                                return [
                                    'status' => true,
                                    'message' => 'Validation request submitted successfully.',
                                    'id' => $vr->public_id, 'result_id' => $vr->id,
                                    'reference_id' => $referenceId,
                                    'data' => [
                                        'nin' => $ninNumber,
                                        'status' => $initialStatus,
                                        'validation_reason' => $reason,
                                    ],
                                ];
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Api/VerificationController: Robosttech validation error: ' . $e->getMessage());
                        }
                    }

                    // Fallback to DataVerify
                    $dvProvider = CustomApi::query()->whereIn('service_type', ['validation', 'nin_validation', 'nin_verification'])->where('status', true)->where(function ($q) {
                        $q->where('provider_identifier', 'dataverify')->orWhere('endpoint', 'like', '%dataverify%');
                    })->first();

                    if ($dvProvider) {
                        $client = new DataVerifyClient($dvProvider);
                        $subRes = $client->submitNinValidation($ninNumber, 'no_record_found');
                        if ($subRes['ok'] ?? false) {
                            $vr = VerificationResult::create([
                                'user_id' => $user->id,
                                'service_type' => 'nin_validation',
                                'identifier' => $ninNumber,
                                'provider_name' => 'DataVerify',
                                'status' => 'waiting_for_review',
                                'reference_id' => $referenceId,
                                'admin_note' => 'Submitted successfully.',
                                'response_data' => [
                                    'nin' => $ninNumber,
                                    'validation_reason' => $reason,
                                    'transaction_id' => $subRes['transaction_id'] ?? null,
                                    'amount_paid' => (float) $price,
                                    'wallet_transaction_id' => $walletTxId,
                                    'api_response' => $subRes['data'] ?? [],
                                ],
                            ]);

                            return [
                                'status' => true,
                                'message' => 'Validation request submitted successfully.',
                                'id' => $vr->public_id, 'result_id' => $vr->id,
                                'reference_id' => $referenceId,
                                'data' => [
                                    'nin' => $ninNumber,
                                    'status' => 'waiting_for_review',
                                    'validation_reason' => $reason,
                                ],
                            ];
                        }
                    }
                }

                if ($validationMode !== 'manual') {
                    throw new \RuntimeException('Validation service is currently unavailable. Please try again shortly.');
                }

                $vr = VerificationResult::create([
                    'user_id' => $user->id,
                    'service_type' => 'nin_validation',
                    'identifier' => $ninNumber,
                    'provider_name' => 'ADMIN_MANUAL',
                    'status' => 'waiting_for_review',
                    'reference_id' => $referenceId,
                    'admin_note' => 'Queued for review.',
                    'response_data' => [
                        'nin' => $ninNumber,
                        'validation_reason' => $reason,
                        'amount_paid' => (float) $price,
                        'wallet_transaction_id' => $walletTxId,
                    ],
                ]);

                return [
                    'status' => true,
                    'message' => 'Validation request queued for review.',
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $referenceId,
                    'data' => [
                        'nin' => $ninNumber,
                        'status' => 'waiting_for_review',
                        'validation_reason' => $reason,
                    ],
                ];
            });

            if (!$paid['ok']) {
                $code = !empty($paid['spend_cap']) ? 429 : ((!empty($paid['conflict']) || !empty($paid['pending'])) ? 409 : (isset($paid['txId']) ? 502 : 402));
                return response()->json(array_filter(['status' => false, 'message' => $paid['message'], 'error' => $paid['error'] ?? null, 'daily_spend_cap_kobo' => $paid['daily_spend_cap_kobo'] ?? null, 'spent_today_kobo' => $paid['spent_today_kobo'] ?? null], fn ($v) => $v !== null), $code);
            }

            return response()->json($paid['result']);
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * User-facing route label. Reuses the canonical band mapping
     * (NetworkBandResolver, the same one behind the
     * VerificationResult provider_name accessor); manual records
     * get a neutral label instead of an internal code.
     */
    private function bandLabel(mixed $provider): string
    {
        $normalized = strtolower(trim((string) ($provider instanceof CustomApi
            ? ($provider->provider_identifier ?: $provider->name)
            : $provider)));
        if (in_array($normalized, ['admin_manual', 'admin manual', 'manual', 'manual_review', 'manual review'], true)) {
            return 'Manual review';
        }

        return NetworkBandResolver::resolve($provider);
    }

    /**
     * Plain customer copy for any provider-origin wording. Raw
     * detail is logged by the caller, never returned.
     */
    private function safeMessage(mixed $raw, string $fallback = 'Verification failed. Please try again shortly.'): string
    {
        $switcher = app(SmartSwitcherService::class);

        return $switcher->customerSafeMessage($switcher->extractProviderMessage($raw, $fallback));
    }

    /**
     * Allowlist pass over result data before it leaves the API.
     * Identity result fields are the product and stay; provider
     * internals, balances, costs and raw payload wrappers go.
     * Any provider_name that survives is shown as its band label.
     */
    private function sanitizeResultData(array $data): array
    {
        $drop = [
            'admin_note', 'response_data', 'api_response', 'raw_response',
            'raw', 'details', 'provider_identifier', 'provider_id',
            'provider_endpoint', 'endpoint', 'api_key', 'balance',
            'wallet_balance', 'provider_balance', 'cost', 'provider_cost',
            'unit_cost', 'amount_paid', 'wallet_transaction_id',
            'transaction_id', 'failover_from', 'primary_attempted',
        ];

        $clean = [];
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, $drop, true)) {
                continue;
            }
            if (in_array($lowerKey, ['provider_name', 'provider', 'network_band', 'band'], true)) {
                $clean[$key] = $this->bandLabel(is_scalar($value) ? (string) $value : '');
                continue;
            }
            if (in_array($lowerKey, ['message', 'error', 'detail'], true) && !is_array($value)) {
                $clean[$key] = $this->safeMessage($value);
                continue;
            }
            $clean[$key] = is_array($value) ? $this->sanitizeResultData($value) : $value;
        }

        return $clean;
    }

    private function isTerminalIdentityError(string $message): bool
    {
        return SmartSwitcherService::classifyProviderError($message)['terminal'];
    }
}

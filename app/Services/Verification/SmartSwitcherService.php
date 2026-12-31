<?php

namespace App\Services\Verification;

use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Services\DataVerify\DataVerifyClient;
use App\Services\NinAuth\NinAuthClient;
use App\Services\Speedmap\SpeedmapClient;
use App\Services\Vuvaa\VuvaaClient;
use App\Support\DeprecatedProviders;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmartSwitcherService
{
    private const CIRCUIT_BREAKER_MINUTES = 3;

    /**
     * Get candidate providers sorted intelligently by health and priority.
     */
    public function getCandidateProviders(string $mode, ?int $preferredProviderId = null): Collection
    {
        $query = CustomApi::whereIn('service_type', [
            'nin',
            'nin_verification',
            'nin_face_verification',
            'nin_validation',
            'validation',
            'identity',
            'clearance',
            'ipe_clearance',
            'personalization',
        ])
        ->where('status', true);

        if (in_array($mode, ['validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'personalization', 'personalization_status'], true)) {
            // Deprecated providers only poll jobs already submitted.
            $query->whereIn('provider_identifier', str_ends_with($mode, '_status') ? ['robosttech', 'dataverify'] : ['dataverify']);
        }

        $allProviders = $query->get()->filter(fn (CustomApi $c) => $this->providerSupportsMode($c, $mode)
            && !DeprecatedProviders::blockedForMode($c, $mode)
            && !VuvaaClient::isVuvaaProvider($c)
            && (!NinAuthClient::isNinAuthProvider($c) || NinAuthClient::isConfigured($c))
            && (!SpeedmapClient::isSpeedmapProvider($c) || SpeedmapClient::isConfigured($c)))->values();

        // Calculate dynamic health score:
        // Providers with recent technical failures in the circuit breaker get de-prioritized to the end
        // Validation and IPE modes prioritize whichever provider has active credentials
        $sorted = $allProviders->sortBy(function (CustomApi $p) use ($mode) {
            $isRobost = strtolower((string) $p->provider_identifier) === 'robosttech';
            $isDv = strtolower((string) $p->provider_identifier) === 'dataverify' || str_contains(strtolower((string) $p->endpoint), 'dataverify');
            $modeBonus = 0;
            if (in_array($mode, ['phone', 'validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'demographic'], true)) {
                $apiCenter = ApiCenter::first();
                $hasKey = false;
                if ($isDv) {
                    $hasKey = !empty($p->api_key) || !empty($apiCenter?->dataverify_api_key) || !empty(env('DATAVERIFY_API_KEY')) || !empty(\App\Models\SystemSetting::get('dataverify_api_key'));
                } elseif ($isRobost) {
                    $hasKey = !empty($p->api_key) || !empty($apiCenter?->robosttech_api_key) || !empty(env('ROBOSTTECH_API_KEY')) || !empty(\App\Models\SystemSetting::get('robosttech_api_key')) || !empty(\App\Models\SystemSetting::get('robost_api_key'));
                }
                if ($isRobost && $hasKey) {
                    $modeBonus = -10000;
                } elseif ($hasKey) {
                    $modeBonus = -5000;
                } else {
                    $modeBonus = 5000;
                }
            }

            if (NinAuthClient::isNinAuthProvider($p) && in_array($mode, NinAuthClient::SUPPORTED_MODES, true)) {
                $modeBonus = -20000;
            }
            // Speedmap is the default once configured (owner ruling
            // 2026-12-22, replacing the StackAPI verification route).
            if (SpeedmapClient::isSpeedmapProvider($p) && in_array($mode, SpeedmapClient::SUPPORTED_MODES, true)) {
                $modeBonus = -30000;
            }
            $failCount = (int) Cache::get('provider.fail.count.' . $p->id, 0);
            $penalty = $failCount > 0 ? (1000 + $failCount * 50) : 0;
            return ((int) $p->priority) + $penalty + $modeBonus;
        })->unique(function (CustomApi $p) {
            return strtolower((string) ($p->provider_identifier ?: $p->endpoint ?: $p->id));
        })->values();

        if ($preferredProviderId) {
            $preferred = $allProviders->firstWhere('id', $preferredProviderId);
            if ($preferred) {
                return collect([$preferred])
                    ->concat($sorted->reject(fn (CustomApi $c) => $c->id === $preferred->id))
                    ->values();
            }
        }

        return $sorted;
    }

    /**
     * Execute NIN verification across available providers with smart failover.
     */
    public function verifyNin(
        Request $request,
        string $mode,
        ?CustomApi $preferredProvider = null,
        ?array $selfieMeta = null
    ): array {
        $isExplicitSelection = $request->filled('api_provider_id');

        // A status/requery check with no reference has nothing local
        // to check against. Refuse here instead of probing a provider
        // (and burning quota) with an empty identifier (P2-38).
        if ($mode === 'requery' && !$request->filled('reference_id')) {
            return [
                'status' => false,
                'message' => 'We could not find that verification request. Please start a new verification.',
                'errors' => ['Missing reference_id for requery.'],
                'attempted_providers' => [],
                'terminal' => true,
            ];
        }
        if ($mode === 'share_code' && !$request->filled('share_code')) {
            return [
                'status' => false,
                'message' => 'Please enter the share code and try again.',
                'errors' => ['Missing share_code.'],
                'attempted_providers' => [],
                'terminal' => true,
            ];
        }

        // If validation mode is configured to manual review, route directly to manual review queue
        if ($mode === 'validation' && SystemSetting::get('nin_validation_mode', 'auto') === 'manual') {
            $ninNum = (string) ($request->input('number') ?: $request->input('nin') ?: '');
            return [
                'status' => true,
                'message' => 'NIN Validation submitted successfully for manual admin review.',
                'data' => [
                    'nin' => $ninNum,
                    'validation_reason' => (string) ($request->input('validation_reason') ?: 'NIN Validation'),
                    'status' => 'waiting_for_review',
                    'service_mode' => 'Manual Admin Vetting',
                ],
                'provider' => 'ADMIN_MANUAL',
                'attempted_providers' => ['Manual Admin Queue'],
            ];
        }

        if ($isExplicitSelection && $preferredProvider
            && (VuvaaClient::isVuvaaProvider($preferredProvider)
                || (NinAuthClient::isNinAuthProvider($preferredProvider) && !NinAuthClient::isConfigured($preferredProvider))
                || (SpeedmapClient::isSpeedmapProvider($preferredProvider) && !SpeedmapClient::isConfigured($preferredProvider)))) {
            // Demo or unconfigured providers are never candidates, even
            // when selected explicitly.
            return [
                'status' => false,
                'message' => 'Verification is temporarily unavailable. Please try again shortly.',
                'errors' => ['Selected provider is not configured.'],
                'attempted_providers' => [],
            ];
        }

        if ($isExplicitSelection && $preferredProvider) {
            $candidates = collect([$preferredProvider]);
        } else {
            $candidates = $this->getCandidateProviders($mode, $preferredProvider?->id);
        }

        $errors = [];
        $attempted = [];
        // Total failover budget: sequential providers must finish
        // inside the origin limit or PHP is killed mid-request
        // (Cloudflare 502, no refund/record). 25s leaves headroom.
        $deadline = microtime(true) + 25;
        $identityErrors = [];
        $sawTerminal = false;

        foreach ($candidates as $provider) {
            if ($attempted !== [] && microtime(true) >= $deadline) {
                $errors[] = 'Failover budget exhausted before ' . $provider->name;
                break;
            }
            $attempted[] = $provider->name;
            try {
                $res = $this->callProvider($provider, $request, $mode, $selfieMeta);

                if (!empty($res['status']) && !empty($res['data'])
                    && $this->hasModeEvidence($mode, is_array($res['data']) ? $res['data'] : [], $request)) {
                    // Provider succeeded with evidence. Mark healthy
                    $this->recordProviderSuccess($provider);

                    $normalizedData = $this->normalizeIdentityData(
                        $res['data'],
                        $mode,
                        (string) ($request->input('number') ?: $request->input('share_code'))
                    );

                    return [
                        'status' => true,
                        'message' => $res['message'] ?? 'Verification Successful',
                        'data' => $normalizedData,
                        'provider' => $provider->name,
                        'attempted_providers' => $attempted,
                    ];
                }

                // A success flag with no usable evidence is not a
                // result and its wording must never reach the
                // customer as one (P2-38 empty-data success). Treat
                // it as a technical failure so failover continues.
                $claimedSuccessNoEvidence = !empty($res['status']);
                $errMsg = $claimedSuccessNoEvidence
                    ? 'Verification is temporarily unavailable. Please try again shortly.'
                    : $this->extractProviderMessage($res['message'] ?? null, 'Verification failed');
                // Raw provider wording is admin/log only; the customer
                // sees the mapped reason in $errMsg.
                $rawMsg = $claimedSuccessNoEvidence
                    ? 'Provider returned no usable result.'
                    : $this->extractProviderMessage($res['raw_message'] ?? $res['message'] ?? null, $errMsg);
                $errors[] = $provider->name . ': ' . $rawMsg;

                $classification = self::classifyProviderError(
                    $rawMsg,
                    isset($res['http_status']) ? (int) $res['http_status'] : null,
                    $res['response_code'] ?? $res['reason_code'] ?? $res['code'] ?? null,
                    !empty($res['terminal'])
                );

                if ($classification['technical']) {
                    $this->recordProviderFailure($provider, $rawMsg);
                    if (preg_match('/\b(balance|wallet|units?|funds?)\b/i', $rawMsg)) {
                        $this->alertAdminsProviderBalance($provider, $rawMsg);
                    }
                    Log::warning("SmartSwitcher: {$provider->name} technical failure on mode [{$mode}]. Auto-switching to next API.", [
                        'error' => $rawMsg,
                        'classification' => $classification['bucket'],
                    ]);
                } else {
                    $identityErrors[] = $errMsg;

                    // Terminal identity error (record not found, invalid
                    // NIN, demographic mismatch): stop failover. A
                    // technical fault never counts as terminal here,
                    // even if a provider client flagged it so.
                    if ($classification['terminal']) {
                        $sawTerminal = true;
                        Log::info("SmartSwitcher: Terminal identity result from {$provider->name} on mode [{$mode}]: '{$rawMsg}'. Halting failover to prevent upstream API overcharging.");
                        return [
                            'status' => false,
                            'message' => $this->customerSafeMessage($errMsg),
                            'errors' => $errors,
                            'attempted_providers' => $attempted,
                            'terminal' => true,
                        ];
                    }
                }

            } catch (\Throwable $e) {
                $this->recordProviderFailure($provider, $e->getMessage());
                $errors[] = $provider->name . ': ' . $e->getMessage();
                Log::warning("SmartSwitcher: {$provider->name} exception on mode [{$mode}]. Auto-switching to next API.", [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Fallback to Legacy DataVerify API Center only if DataVerify was NOT already attempted as a custom provider AND no explicit provider was chosen
        $alreadyAttemptedDataVerify = collect($attempted)->contains(function ($name) {
            return str_contains(strtolower((string) $name), 'dataverify');
        });

        if (microtime(true) < $deadline && !$isExplicitSelection && !$alreadyAttemptedDataVerify && !in_array($mode, ['validation', 'validation_status', 'selfie', 'share_code', 'requery'], true)) {
            $apiCenter = ApiCenter::first();
            $apiKey = $apiCenter?->dataverify_api_key ?: env('DATAVERIFY_API_KEY') ?: SystemSetting::get('dataverify_api_key');

            if ($apiKey) {
                $attempted[] = 'Legacy DataVerify Center';
                try {
                    $legacyRes = $this->callLegacyDataVerify($apiCenter, $apiKey, $request, $mode);
                    if (!empty($legacyRes['status']) && !empty($legacyRes['data']) && $this->hasModeEvidence($mode, is_array($legacyRes['data']) ? $legacyRes['data'] : [], $request)) {
                        $normalizedData = $this->normalizeIdentityData(
                            $legacyRes['data'],
                            $mode,
                            (string) $request->input('number')
                        );

                        return [
                            'status' => true,
                            'message' => 'Verification Successful',
                            'data' => $normalizedData,
                            'provider' => 'DataVerify Legacy API',
                            'attempted_providers' => $attempted,
                        ];
                    }
                    if (!empty($legacyRes['message'])) {
                        $legacyMsg = $this->extractProviderMessage($legacyRes['message'], 'Verification failed');
                        $errors[] = 'Legacy API: ' . $legacyMsg;
                        $legacyClass = self::classifyProviderError($legacyMsg, null, null, !empty($legacyRes['terminal']));
                        if (!$legacyClass['technical']) {
                            $identityErrors[] = $legacyMsg;
                            $sawTerminal = $sawTerminal || $legacyClass['terminal'];
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'Legacy API: ' . $e->getMessage();
                }
            }
        }

        // If a specific preferred provider was explicitly chosen, return its direct error message
        if ($isExplicitSelection && !empty($errors)) {
            $firstError = $errors[0];
            if (str_contains($firstError, ': ')) {
                $firstError = explode(': ', $firstError, 2)[1];
            }
            return [
                'status' => false,
                'message' => $this->customerSafeMessage($firstError),
                'errors' => $errors,
                'attempted_providers' => $attempted,
                'terminal' => $sawTerminal || self::classifyProviderError($firstError)['terminal'],
            ];
        }

        // If all providers failed, format intelligent message
        if (!empty($identityErrors)) {
            // Prioritize clear user messages (e.g. "NIN not found" or "No record found")
            return [
                'status' => false,
                'message' => $this->customerSafeMessage($identityErrors[0]),
                'errors' => $errors,
                'attempted_providers' => $attempted,
                'terminal' => $sawTerminal,
            ];
        }

        return [
            'status' => false,
            'message' => 'Verification is temporarily unavailable. Please try again shortly.',
            'errors' => $errors,
            'attempted_providers' => $attempted,
            'terminal' => false,
        ];
    }

    /**
     * Call individual provider based on its driver/identifier.
     */
    public function callProvider(CustomApi $provider, Request $request, string $mode, ?array $selfieMeta = null): array
    {
        $number = (string) $request->input('number', '');

        if (DeprecatedProviders::blockedForMode($provider, $mode)) {
            return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.', 'terminal' => true];
        }
        // Vuvaa is retired: never call it,
        // even if a legacy row is re-enabled by hand. Old records
        // stay readable; routing does not.
        if (VuvaaClient::isVuvaaProvider($provider)) {
            return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
        }

        // NINAuth Client (Band 1, Vuvaa's former place): raw NIN, phone, share code,
        // in-person selfie. No BVN, no wallet, no validation jobs.
        if (NinAuthClient::isNinAuthProvider($provider)) {
            if (!NinAuthClient::isConfigured($provider)) {
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
            $client = new NinAuthClient($provider);

            if ($mode === 'nin') {
                $res = $client->verifyRawNin($number, $request->input('reason') ?: null);
            } elseif ($mode === 'phone') {
                $res = $client->verifyPhoneNumber((string) ($request->input('phone') ?: $number), $request->input('reason') ?: null);
            } elseif ($mode === 'share_code') {
                $res = $client->verifyShareCode((string) $request->input('share_code'), $request->input('share_reason') ?: $request->input('reason') ?: null);
            } elseif ($mode === 'selfie') {
                $selfieImage = $selfieMeta['stored_selfie_base64'] ?? (string) $request->input('selfie');
                $res = $client->verifyInPerson($number, $selfieImage, $request->input('reason') ?: null);
            } else {
                return ['status' => false, 'message' => 'This verification type is not available right now.', 'terminal' => true];
            }

            return [
                'status' => $res['ok'] ?? false,
                'message' => $res['message'] ?? 'Verification service response error',
                'data' => $res['data'] ?? [],
                'provider' => $provider->name,
                'terminal' => !empty($res['terminal']),
                'http_status' => $res['http_status'] ?? null,
                'response_code' => $res['response_code'] ?? $res['code'] ?? null,
            ];
        }

        // Speedmap (default when configured): NIN, phone, share code, selfie, BVN.
        if (SpeedmapClient::isSpeedmapProvider($provider)) {
            if (!SpeedmapClient::isConfigured($provider)) {
                return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
            }
            $client = new SpeedmapClient($provider);
            if ($mode === 'nin') $res = $client->verifyNin($number);
            elseif ($mode === 'phone') $res = $client->verifyPhone((string) ($request->input('phone') ?: $number));
            elseif ($mode === 'share_code') $res = $client->verifyShareCode((string) $request->input('share_code'));
            elseif ($mode === 'selfie') $res = $client->verifySelfie($number, $selfieMeta['stored_selfie_base64'] ?? (string) $request->input('selfie'));
            elseif ($mode === 'bvn') $res = $client->verifyBvn((string) ($request->input('bvn') ?: $number));
            else return ['status' => false, 'message' => 'This verification type is not available right now.', 'terminal' => true];
            return ['status'=>$res['ok'] ?? false,'message'=>$res['message'] ?? 'Verification service response error',
                'data'=>$res['data'] ?? [],'provider'=>$provider->name,'terminal'=>!empty($res['terminal']),
                'http_status'=>$res['http_status'] ?? null,'response_code'=>$res['response_code'] ?? null,
                'raw_message'=>$res['raw_message'] ?? null,'reason_code'=>$res['reason_code'] ?? null];
        }

        // 2. DataVerify Client
        if (DataVerifyClient::isDataVerifyProvider($provider)) {
            $client = new DataVerifyClient($provider);

            if ($mode === 'nin') {
                $res = $client->verifyNin($number);
            } elseif ($mode === 'phone') {
                $phone = (string) ($request->input('phone') ?: $number);
                $res = $client->verifyPhone($phone);
            } elseif ($mode === 'demographic') {
                $res = $client->verify('demographic', [
                    'firstname' => (string) $request->input('firstname'),
                    'lastname' => (string) $request->input('lastname'),
                    'middlename' => (string) $request->input('middlename', ''),
                    'dob' => (string) ($request->input('dateOfBirth') ?: $request->input('dob')),
                    'gender' => (string) ($request->input('gender') ?? ''),
                ]);
            } elseif (in_array($mode, ['tracking', 'tid'], true)) {
                $tid = (string) ($request->input('tracking_id') ?: $request->input('number') ?: $number);
                $res = $client->verifyTracking($tid);
            } elseif ($mode === 'validation') {
                $validationType = (string) ($request->input('validation_reason') ?: $request->input('validation_type') ?: 'no_record_found');
                $normalizedType = match(strtolower($validationType)) {
                    'sim_validation', 'sim', 'sim card', 'sim validation', 'sim card validation' => 'sim_validation',
                    'bank_validation', 'bank', 'bvn', 'bvn validation', 'bank validation' => 'bank_validation',
                    'modification_validation', 'modification', 'data modification', 'name modification' => 'modification_validation',
                    'photographic_error', 'photo', 'photo error', 'photographic error' => 'photographic_error',
                    default => 'no_record_found'
                };
                $res = $client->submitNinValidation($number, $normalizedType);
            } elseif ($mode === 'validation_status') {
                $txId = (string) ($request->input('transaction_id') ?: $request->input('reference_id') ?: '');
                $res = $client->checkNinValidationStatus($number, $txId ?: null);
            } elseif (in_array($mode, ['clearance', 'ipe', 'ipe_clearance'], true)) {
                $trackingId = (string) ($request->input('tracking_id') ?: $request->input('number') ?: $number);
                $res = $client->submitIpeClearance($trackingId);
            } elseif (in_array($mode, ['clearance_status', 'ipe_status'], true)) {
                $trackingId = (string) ($request->input('tracking_id') ?: $request->input('number') ?: $number);
                $txId = (string) ($request->input('transaction_id') ?: $request->input('reference_id') ?: '');
                $res = $client->checkIpeClearanceStatus($trackingId, $txId ?: null);
            } elseif (in_array($mode, ['personalization'], true)) {
                $trackingId = (string) ($request->input('tracking_id') ?: $request->input('number') ?: $number);
                $res = $client->submitPersonalization($trackingId);
            } elseif (in_array($mode, ['personalization_status'], true)) {
                $trackingId = (string) ($request->input('tracking_id') ?: $request->input('number') ?: $number);
                $txId = (string) ($request->input('transaction_id') ?: $request->input('reference_id') ?: '');
                $res = $client->checkPersonalizationStatus($trackingId, $txId ?: null);
            } else {
                return ['status' => false, 'message' => "Mode [{$mode}] is not supported."];
            }

            return [
                'status' => $res['ok'] ?? false,
                'message' => $res['message'] ?? 'Verification service response error',
                'data' => $res['data'] ?? [],
                'provider' => $provider->name,
                'terminal' => !empty($res['terminal']),
                'http_status' => $res['http_status'] ?? null,
                'response_code' => $res['response_code'] ?? $res['code'] ?? null,
            ];
        }

        // 3. RobostTech Client
        if (strtolower((string) $provider->provider_identifier) === 'robosttech') {
            return $this->callRobostTech($provider, $request, $mode);
        }

        // D7: unimplemented generic routes are removed. Refuse plainly
        // before any debit; never POST the raw request to a guessed
        // endpoint or guess success from its reply.
        return ['status' => false, 'message' => 'This verification route is not available. Please try another mode.', 'terminal' => true];

        return ['status' => false, 'message' => "Provider [{$provider->name}] is not configured."];
    }

    /**
     * RobostTech HTTP caller.
     */
    private function callRobostTech(CustomApi $provider, Request $request, string $mode): array
    {
        $modePath = [
            'nin' => 'nin_verify',
            'phone' => 'nin_phone',
            'demographic' => 'nin_demo',
            'validation' => 'validation',
            'validation_status' => 'validation_status',
            'clearance' => 'clearance',
            'clearance_status' => 'clearance_status',
            'ipe' => 'clearance',
            'ipe_clearance' => 'clearance',
            'personalization' => 'personalization',
            'personalization_status' => 'personalization_status',
        ];
        if (in_array($mode, ['tracking', 'tid'], true)) {
            return ['status' => false, 'message' => 'Tracking check is not available on this route.'];
        }
        $path = $modePath[$mode] ?? 'nin_verify';
        $endpoint = rtrim((string) $provider->endpoint, '/');
        $knownActions = [
            'nin_verify',
            'nin_phone',
            'nin_demo',
            'validation_status',
            'validation',
            'clearance_status',
            'clearance',
            'personalization_status',
            'personalization',
            'balance',
        ];
        foreach ($knownActions as $action) {
            if (str_ends_with(strtolower($endpoint), '/' . $action)) {
                $endpoint = substr($endpoint, 0, -strlen('/' . $action));
                break;
            }
        }
        $url = rtrim($endpoint, '/') . '/' . ltrim($path, '/');

        $headers = is_array($provider->headers) ? $provider->headers : [];
        $headers['Content-Type'] = 'application/json';

        $apiKey = $provider->api_key 
            ?: ApiCenter::first()?->robosttech_api_key 
            ?: env('ROBOSTTECH_API_KEY') 
            ?: SystemSetting::get('robosttech_api_key');
        if (empty($apiKey)) {
            Log::warning('Verification provider is not configured: missing API key in admin config.');
            return ['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
        }
        if (empty($headers['api-key'])) {
            $headers['api-key'] = (string) $apiKey;
        }

        $number = trim((string) $request->input('number', ''));
        $payload = [];

        if (in_array($mode, ['nin', 'validation', 'validation_status'], true)) {
            $payload = ['nin' => $number];
            if ($mode === 'validation' && $request->filled('validation_reason')) {
                $payload['reason'] = trim((string) $request->input('validation_reason'));
                $payload['validation_reason'] = $payload['reason'];
            }
        } elseif ($mode === 'phone') {
            $payload = ['phone' => trim((string) ($request->input('phone') ?: $number))];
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
        } elseif (in_array($mode, ['clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'personalization', 'personalization_status'], true)) {
            $trackingId = trim((string) ($request->input('tracking_id') ?: $request->input('number') ?: $number));
            $payload = [
                'tracking_id' => $trackingId,
                'number' => $trackingId,
            ];
            if ($request->filled('category')) {
                $payload['category'] = trim((string) $request->input('category'));
            }
        }

        $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($provider->timeout_seconds ?: 15))))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->post($url, $payload);

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            // Provider errors can carry message as a nested array,
            // e.g. {"balance": "Your balance must be N120.00 or
            // above..."}. Extract the words for classification and
            // logs; raw JSON must never reach the customer.
            $raw = is_array($json) ? ($json['message'] ?? $json['detail'] ?? $json['error'] ?? null) : null;
            return ['status' => false, 'message' => $this->extractProviderMessage($raw, 'Verification request failed'), 'http_status' => $res->status(), 'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null];
        }

        $st = strtolower((string) ($json['status'] ?? ''));
        $ok = ($json['success'] ?? false) === true
            || ($json['approved'] ?? false) === true
            || ($json['cleared'] ?? false) === true
            || ($json['personalized'] ?? false) === true
            || $st === 'success' || $st === 'true' || $st === 'ok' || $st === 'completed' || ($json['status'] ?? null) === true;

        if (!$ok) {
            return ['status' => false, 'message' => $this->extractProviderMessage($json['message'] ?? $json['error'] ?? null, 'Verification failed'), 'http_status' => $res->status(), 'response_code' => $json['response_code'] ?? $json['code'] ?? null];
        }

        return [
            'status' => true,
            'message' => 'Verification Successful',
            'data' => $json['data'] ?? $json,
            'provider' => $provider->name,
        ];
    }

    /**
     * VerifyMe HTTP caller.
     */
    private function callVerifyMe(CustomApi $provider, Request $request, string $mode): array
    {
        $apiKey = $provider->api_key ?: env('VERIFYME_API_KEY') ?: SystemSetting::get('verifyme_api_key');
        if (empty($apiKey)) {
            return ['status' => false, 'message' => 'Verification service is not configured.'];
        }

        $url = (string) $provider->endpoint;
        $headers = [
            'Authorization' => 'Bearer ' . $apiKey,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        $number = trim((string) $request->input('number', ''));
        $payload = ['nin' => $number];

        if ($mode === 'phone') {
            $payload = ['phone' => trim((string) ($request->input('phone') ?: $number))];
        } elseif ($mode === 'demographic') {
            $payload = [
                'firstname' => (string) $request->input('firstname'),
                'lastname' => (string) $request->input('lastname'),
                'dob' => (string) $request->input('dob'),
            ];
        }

        $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($provider->timeout_seconds ?: 15))))
            ->withHeaders($headers)
            ->post($url, $payload);

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            return ['status' => false, 'message' => $this->extractProviderMessage(is_array($json) ? ($json['message'] ?? $json['error'] ?? null) : null, 'Verification request failed'), 'http_status' => $res->status(), 'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null];
        }

        $st = strtolower((string) ($json['status'] ?? ''));
        $ok = $st === 'success' || ($json['status'] ?? null) === true;

        if (!$ok) {
            return ['status' => false, 'message' => $this->extractProviderMessage($json['message'] ?? $json['error'] ?? null, 'Verification failed'), 'http_status' => $res->status(), 'response_code' => $json['response_code'] ?? $json['code'] ?? null];
        }

        return [
            'status' => true,
            'message' => 'Verification Successful',
            'data' => $json['data'] ?? $json,
            'provider' => $provider->name,
        ];
    }

    /**
     * Generic CustomApi HTTP POST caller.
     */
    private function callGenericHttpProvider(CustomApi $provider, Request $request, string $mode): array
    {
        $headers = is_array($provider->headers) ? $provider->headers : [];
        if (!empty($provider->api_key) && empty($headers['Authorization']) && empty($headers['api-key'])) {
            $headers['Authorization'] = 'Bearer ' . $provider->api_key;
        }

        $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($provider->timeout_seconds ?: 15))))
            ->withHeaders($headers)
            ->post($provider->endpoint, $request->all());

        $json = $res->json();
        $rawMsg = is_array($json) ? ($json['message'] ?? $json['error'] ?? null) : null;
        if (!$res->successful() || !is_array($json)) {
            return [
                'status' => false,
                'message' => $this->extractProviderMessage($rawMsg, 'Verification request failed. HTTP ' . $res->status()),
                'http_status' => $res->status(),
                'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null,
            ];
        }

        $st = strtolower(is_string($json['status'] ?? null) ? $json['status'] : '');
        $ok = $st === 'success' || $st === 'true' || ($json['status'] ?? null) === true;

        return [
            'status' => $ok,
            'message' => $this->extractProviderMessage($rawMsg, $ok ? 'Success' : 'Verification failed'),
            'data' => $json['data'] ?? $json,
            'provider' => $provider->name,
            'http_status' => $res->status(),
            'response_code' => $json['response_code'] ?? $json['code'] ?? null,
        ];
    }

    /**
     * Legacy DataVerify caller from api_centers.
     */
    private function callLegacyDataVerify(?ApiCenter $apiCenter, string $apiKey, Request $request, string $mode): array
    {
        $rawEndpoint = (string) ($apiCenter?->dataverify_endpoint_nin ?: 'https://dataverify.org/developers/nin_api/');
        $endpoint = DataVerifyClient::normalizeDomain($rawEndpoint) ?: 'https://dataverify.org/developers/nin_api/';
        $number = (string) $request->input('number', '');

        $payload = ['api_key' => $apiKey];
        if ($mode === 'phone') {
            $payload['phone'] = (string) ($request->input('phone') ?: $number);
        } else {
            $payload['nin'] = $number;
        }

        $res = Http::connectTimeout(5)->timeout(15)->asJson()->post($endpoint, $payload);
        $json = $res->json();

        if (!$res->successful() || !is_array($json)) {
            return [
                'status' => false,
                'message' => $this->extractProviderMessage(is_array($json) ? ($json['message'] ?? $json['error'] ?? null) : null, 'Verification request failed. HTTP ' . $res->status()),
                'http_status' => $res->status(),
                'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null,
            ];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $code = (string) ($json['response_code'] ?? '');
        $ok = $statusVal === 'success' || $statusVal === 'true' || $code === '00' || ($json['status'] ?? null) === true;

        if (!$ok) {
            return ['status' => false, 'message' => $this->extractProviderMessage($json['message'] ?? $json['error'] ?? null, 'Verification failed'), 'http_status' => $res->status(), 'response_code' => $json['response_code'] ?? $json['code'] ?? null];
        }

        return [
            'status' => true,
            'message' => 'Verification Successful',
            'data' => $json['data'] ?? ($json['user_data'] ?? $json),
        ];
    }

    /**
     * Check if a provider supports the given mode.
     */
    public function providerSupportsMode(CustomApi $provider, string $mode): bool
    {
        if (VuvaaClient::isVuvaaProvider($provider)) {
            return false; // retired, replaced by NINAuth
        }

        if (NinAuthClient::isNinAuthProvider($provider)) {
            return in_array($mode, NinAuthClient::SUPPORTED_MODES, true);
        }
        if (SpeedmapClient::isSpeedmapProvider($provider)) {
            return in_array($mode, SpeedmapClient::SUPPORTED_MODES, true);
        }

        $ident = strtolower((string) ($provider->provider_identifier ?: ''));

        if ($ident === 'robosttech') {
            return in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'personalization', 'personalization_status'], true);
        }

        if ($ident === 'dataverify') {
            return in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'validation', 'validation_status', 'clearance', 'clearance_status', 'ipe', 'ipe_clearance', 'personalization', 'personalization_status'], true);
        }

        $modes = is_array($provider->supported_modes) ? $provider->supported_modes : [];
        if (!empty($modes)) {
            return in_array($mode, $modes, true);
        }

        return $provider->service_type === 'nin_face_verification'
            ? $mode === 'selfie'
            : in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'vnin'], true);
    }

    /**
     * Circuit breaker: record provider technical failure.
     */
    public function recordProviderFailure(CustomApi $provider, string $error): void
    {
        $key = 'provider.fail.count.' . $provider->id;
        $count = (int) Cache::get($key, 0) + 1;
        Cache::put($key, $count, now()->addMinutes(self::CIRCUIT_BREAKER_MINUTES));
    }

    /**
     * Reset failure counter on success.
     */
    public function recordProviderSuccess(CustomApi $provider): void
    {
        Cache::forget('provider.fail.count.' . $provider->id);
    }

    /**
     * Pull a plain string out of a provider error payload. Message
     * fields sometimes arrive as nested arrays; the words are for
     * classification and operator logs, never raw JSON for customers.
     */
    public function extractProviderMessage(mixed $raw, string $fallback): string
    {
        if (is_string($raw) && trim($raw) !== '') {
            return trim($raw);
        }
        if (is_array($raw)) {
            // Prefer the field that actually carries the words. A
            // payload like {"code": "500", "message": "..."} must not
            // surface the code as the message (P2-38 wrong field).
            foreach (['message', 'detail', 'error', 'description', 'title', 'reason'] as $key) {
                if (array_key_exists($key, $raw)) {
                    $found = $this->extractProviderMessage($raw[$key], '');
                    if ($found !== '') {
                        return $found;
                    }
                }
            }
            foreach ($raw as $key => $value) {
                if (in_array(strtolower((string) $key), ['code', 'status', 'response_code', 'http_status'], true)) {
                    continue;
                }
                if (is_array($value)) {
                    $found = $this->extractProviderMessage($value, '');
                    if ($found !== '') {
                        return $found;
                    }
                } elseif (is_string($value) && trim($value) !== '' && !is_numeric(trim($value))) {
                    return trim($value);
                }
            }
        }
        return $fallback;
    }

    /**
     * The only provider wording a customer may see is a plain result
     * about their own record. Anything technical, JSON-shaped, or
     * naming our suppliers or their balances becomes a plain
     * unavailable message; the real error stays in operator logs.
     */
    public function customerSafeMessage(string $message): string
    {
        $trimmed = trim($message);
        $lower = strtolower($trimmed);
        $looksJson = str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[');
        $namesSupplier = str_contains($lower, 'robost')
            || str_contains($lower, 'dataverify')
            || str_contains($lower, 'vuvaa')
            || str_contains($lower, 'speedmap')
            || str_contains($lower, 'verifyme')
            || str_contains($lower, 'prembly')
            || str_contains($lower, 'qoreid')
            || str_contains($lower, 'ninauth')
            || str_contains($lower, 'stackapi')
            || str_contains($lower, 'identitypass');
        // Internals that are not a plain result about the customer's
        // own record: endpoints, credentials, stack traces, raw
        // markup, or a dump too long to be a sentence (P2-38).
        $looksInternal = (bool) preg_match(
            '#https?://|\bapi[ _-]?key\b|\bendpoint\b|stack trace|vendor/|\.php\b|\bbearer\b|\bauthorization\b|\bsecret\b|\bprovider\b|<[a-z][^>]*>#i',
            $trimmed
        );
        if ($trimmed === '' || strlen($trimmed) > 300 || $looksJson || $namesSupplier || $looksInternal
            || $this->isTechnicalError($trimmed)) {
            return 'Verification is temporarily unavailable. Please try again shortly.';
        }
        return $trimmed;
    }

    /**
     * A provider wallet running dry must shout to operators before
     * customers start failing. Throttled to one alert per provider
     * every six hours.
     */
    private function alertAdminsProviderBalance(CustomApi $provider, string $error): void
    {
        try {
            if (!Cache::add('provider.balance.alert.' . $provider->id, 1, now()->addHours(6))) {
                return;
            }
            $recipients = collect();
            if (\Illuminate\Support\Facades\Schema::hasTable('admins')) {
                $recipients = $recipients->merge(
                    \Illuminate\Support\Facades\DB::table('admins')->where('is_super_admin', 1)->pluck('email')
                );
            }
            $recipients->push((string) SystemSetting::get('agent_support_email', 'support@fuwa.ng'));
            $recipients = $recipients
                ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
                ->unique()
                ->values();
            if ($recipients->isEmpty()) {
                return;
            }
            \Illuminate\Support\Facades\Mail::to($recipients->all())
                ->send(new \App\Mail\AdminProviderBalanceMail($provider->name, $error));
        } catch (\Throwable $alertError) {
            Log::warning('Failed to send provider balance alert: ' . $alertError->getMessage());
        }
    }

    /**
     * The one shared provider-error classifier (P2-21). Every
     * surface that decides "fail over, halt, or tell the customer"
     * goes through here instead of keeping its own phrase list.
     *
     * Order of evidence:
     *  1. Structured signals: HTTP status and provider code.
     *     401/403/408/429 and 5xx are our-side faults, whatever the
     *     body says. A structured terminal code is an identity
     *     result only when nothing technical contradicts it.
     *  2. Technical phrases, matched on word boundaries with the
     *     context that makes them technical. Substring traps do not
     *     fire: "community" is not "unit", "fund at least N500" is
     *     not HTTP 500, and a bare "balance" or "insufficient data"
     *     is not a provider wallet fault. Rate limits, quota and
     *     maintenance are technical: fail over, never tell the
     *     customer their record was not found.
     *  3. Terminal identity phrases: the record itself is the
     *     answer, so failover stops and no second provider is paid
     *     to repeat it.
     *  4. Anything else is unknown: not terminal, not technical.
     *     Callers keep their existing fallback behaviour for it.
     *
     * A caller-supplied terminal flag is preserved for identity
     * results, but it never overrides a technical classification:
     * some provider clients flag a dry wallet as "terminal", and
     * halting failover on that strands the customer.
     *
     * @return array{bucket: string, technical: bool, terminal: bool}
     *         bucket is technical|terminal_identity|unknown
     */
    public static function classifyProviderError(
        mixed $message,
        ?int $httpStatus = null,
        mixed $providerCode = null,
        bool $terminalFlag = false
    ): array {
        $text = is_string($message)
            ? trim($message)
            : (new self())->extractProviderMessage($message, '');
        $lower = strtolower($text);

        $technical = ['bucket' => 'technical', 'technical' => true, 'terminal' => false];
        $terminal = ['bucket' => 'terminal_identity', 'technical' => false, 'terminal' => true];
        $unknown = ['bucket' => 'unknown', 'technical' => false, 'terminal' => false];

        // 1a. Structured HTTP status.
        if ($httpStatus !== null) {
            if (in_array($httpStatus, [401, 402, 403, 408, 429], true) || $httpStatus >= 500) {
                return $technical;
            }
        }

        // 1b. Structured provider code (numeric or symbolic).
        $code = is_scalar($providerCode) ? trim((string) $providerCode) : '';
        if ($code !== '') {
            if (is_numeric($code) && in_array((int) $code, [401, 402, 403, 408, 429, 500, 502, 503, 504], true)) {
                return $technical;
            }
            $codeWords = preg_replace('/[^a-z]+/', ' ', strtolower($code));
            if (preg_match('/\b(rate limit|quota|maintenance|unauthorized|forbidden|insufficient|unavailable|timeout|timed out|overloaded|throttl\w*)\b/', $codeWords)) {
                return $technical;
            }
            if (preg_match('/\b(not found|invalid (nin|bvn|vnin|phone|tracking|share)|no record|unregistered|mismatch|suspended|share code invalid|document unreadable|face mismatch|liveness failed|name mismatch)\b/', $codeWords)
                && !self::matchesTechnicalPhrase($lower)) {
                return $terminal;
            }
        }

        // 2. Technical phrases.
        if (self::matchesTechnicalPhrase($lower)) {
            return $technical;
        }

        // A bare 404 with no identity wording is a missing endpoint,
        // not a missing record.
        if ($httpStatus === 404 && !self::matchesTerminalPhrase($lower)) {
            return $technical;
        }

        // 3. Terminal identity phrases, then the preserved flag.
        if (self::matchesTerminalPhrase($lower) || $terminalFlag) {
            return $terminal;
        }

        return $unknown;
    }

    private static function matchesTechnicalPhrase(string $lower): bool
    {
        if ($lower === '') {
            return false;
        }

        $patterns = [
            // Transport and runtime faults.
            '/\bcurl error\b/',
            '/\bcould not resolve host\b/',
            '/\bconnection (timed out|refused|reset|closed)\b/',
            '/\bfailed to connect\b/',
            '/\bnetwork (error|unreachable|failure)\b/',
            '/\b(timed out|timeout)\b/',
            '/\bsqlstate\b/',
            '/\bexception\b/',
            '/\bstack trace\b/',
            '/\bdecryption failed\b/',
            '/\bmissing payload\b/',
            '/\binvalid (response|json) (from|received)\b/',
            '/\breturned no usable result\b/',
            '/\bnot configured\b/',
            // Auth and access: our credentials, not their record.
            '/\bunauthorized\b/',
            '/\bunauthenticated\b/',
            '/\bauthentication (failed|error)\b/',
            '/\bre-authentication failed\b/',
            '/\binvalid (api[ _-]?key|token|credentials?)\b/',
            '/\b(api[ _-]?key|token) (expired|invalid|missing|revoked)\b/',
            '/\bip address (blocked|not whitelisted|not allowed|denied)\b/',
            '/\baccess denied\b/',
            '/\bforbidden\b/',
            // HTTP codes only with code context, so an amount like
            // N500 in a sentence is never read as a server error.
            '/\b(http|status|error|code|response)\D{0,3}(401|403|408|429|500|502|503|504)\b/',
            '/^\s*(401|403|408|429|500|502|503|504)\b/',
            '/\b(401|403|408|429|500|502|503|504)\s+(unauthorized|forbidden|too many requests|internal server error|bad gateway|service unavailable|gateway timeout|request timeout)\b/',
            '/\bbad gateway\b/',
            '/\bgateway timeout\b/',
            '/\binternal server error\b/',
            // Rate limit, quota, maintenance: fail over (P2-21).
            '/\btoo many requests\b/',
            '/\brate[ -]?limit(ed|ing)?\b/',
            '/\bquota (exceeded|exhausted|reached|limit)\b/',
            '/\b(exceeded|reached) (your |the )?(quota|limit)\b/',
            '/\bunder maintenance\b/',
            '/\bmaintenance (mode|window|in progress)\b/',
            '/\bscheduled maintenance\b/',
            '/\bservice (is )?(temporarily )?unavailable\b/',
            '/\btemporarily unavailable\b/',
            '/\bsystem (is )?down\b/',
            '/\bdowntime\b/',
            // Provider wallet dry. "balance" alone, "unit" inside
            // another word, and "insufficient data" do not fire.
            '/\binsufficient (balance|funds?|units?|credits?|quota)\b/',
            '/\b(low|empty|zero) (wallet )?balance\b/',
            '/\bbalance (must be|is (too )?low|insufficient)\b/',
            '/\bnot enough (balance|funds?|units?|credits?)\b/',
            '/\bwallet (balance )?(is )?(empty|insufficient|low|dry)\b/',
            '/\bfund at least\b/',
            '/\b(top[ -]?up|recharge) (your )?(wallet|account|balance)\b/',
            '/\b(no|insufficient|low|exhausted) units?\b/',
            '/\bunits? (exhausted|finished|depleted)\b/',
            '/\bbuy (more )?units?\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $lower)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesTerminalPhrase(string $lower): bool
    {
        if ($lower === '') {
            return false;
        }

        $patterns = [
            '/\binvalid (nin|bvn|vnin|phone|tracking( id)?|share code|demographic)\b/',
            '/\b(nin|bvn|vnin|phone( number)?|tracking( id)?|identity|record|user|data|customer|account) not found\b/',
            '/\bno (record|match|identity|data) found\b/',
            '/\bnot found in (the )?database\b/',
            '/\b(record|nin|bvn|tracking id|identity) does not exist\b/',
            '/\bdoes not exist in (the )?database\b/',
            '/\bdoes not match any record\b/',
            '/\b(face|photo|selfie|demographic|facial|name|dob|date of birth) mismatch\b/',
            '/\b(selfie|photo|face) does not match\b/',
            '/\bfacial match failed\b/',
            '/\bface verification failed\b/',
            '/\bunmatched demographic\b/',
            '/\bdoes not match\b/',
            '/\b(nin )?(has not been|not) registered\b/',
            '/\bunregistered\b/',
            '/\bno record\b/',
            '/\b(nin|bvn) is suspended\b/',
            '/\bsuspended on the national identity/',
            '/\bshare code is invalid or has expired\b/',
            '/\bcould not read that document\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $lower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if error indicates an infrastructure/auth failure that warrants immediate failover.
     */
    public function isTechnicalError(string $message): bool
    {
        return self::classifyProviderError($message)['technical'];
    }

    public function isTerminalIdentityError(string $message): bool
    {
        return self::classifyProviderError($message)['terminal'];
    }

    /**
     * Per-mode terminal evidence. An acknowledgement, a pending
     * payload or another person's record is not a verification.
     */
    private function hasModeEvidence(string $mode, array $data, $request): bool
    {
        $flat = EvidenceGate::flatten($data);
        $reqStatus = strtolower(trim((string) ($flat['request_status'] ?? '')));
        $jobModes = ['validation', 'validation_status', 'clearance', 'clearance_status', 'personalization', 'personalization_status'];
        if (!in_array($mode, $jobModes, true)
            && (in_array($reqStatus, EvidenceGate::PENDING_WORDS, true)
                || in_array($reqStatus, EvidenceGate::FAILURE_WORDS, true))) {
            return false;
        }

        return match ($mode) {
            'nin' => EvidenceGate::identityEvidence($data, (string) $request->input('number')),
            'phone', 'demographic', 'tracking', 'tid', 'share_code' => EvidenceGate::identityEvidence($data),
            // Job modes: an accepted submission may be pending,
            // but an explicit failure is never a success. The
            // record-level status is set by the job classifier,
            // not by this transport result.
            'validation', 'validation_status', 'clearance', 'clearance_status',
            'personalization', 'personalization_status' =>
                EvidenceGate::classifyJob($data) !== 'failed'
                && !in_array($reqStatus, EvidenceGate::FAILURE_WORDS, true),
            default => EvidenceGate::lookupEvidence(['status' => true, 'data' => $data])
                || EvidenceGate::identityEvidence($data),
        };
    }

    /**
     * Normalizes identity JSON shapes across all providers into the
     * unified schema. Provider internals (credentials, wallet
     * balances, unit counts) are stripped, never merged through to
     * the customer payload (P2-38 raw return).
     */
    public function normalizeIdentityData(array $raw, string $mode, ?string $inputNumber = null): array
    {
        $data = $raw;
        foreach (['api_key', 'apikey', 'apiKey', 'secret', 'secret_key', 'client_id', 'client_secret', 'clientId', 'clientSecret', 'enterprise_id', 'enterpriseId', 'token', 'access_token', 'password', 'authorization', 'balance', 'wallet_balance', 'unit', 'units', 'credits'] as $internalKey) {
            unset($data[$internalKey]);
            if (isset($data['data']) && is_array($data['data'])) {
                unset($data['data'][$internalKey]);
            }
            if (isset($data['user_data']) && is_array($data['user_data'])) {
                unset($data['user_data'][$internalKey]);
            }
        }
        if (isset($data['data']) && is_array($data['data'])) {
            $data = array_merge($data, $data['data']);
        }
        if (isset($data['user_data']) && is_array($data['user_data'])) {
            $data = array_merge($data, $data['user_data']);
        }

        $firstname = $data['firstname'] ?? $data['firstName'] ?? $data['first_name'] ?? null;
        $surname = $data['surname'] ?? $data['lastName'] ?? $data['last_name'] ?? $data['lastname'] ?? null;
        $middlename = $data['middlename'] ?? $data['middleName'] ?? $data['middle_name'] ?? null;
        $telephoneno = $data['telephoneno'] ?? $data['phone1'] ?? $data['phone'] ?? $data['phone_number'] ?? $data['mobile'] ?? null;
        $birthdate = $data['birthdate'] ?? $data['dateOfBirth'] ?? $data['dob'] ?? $data['birth_date'] ?? null;
        $residenceAddress = $data['residence_address'] ?? $data['residence_AdressLine1'] ?? $data['residenceAddressLine1'] ?? $data['address'] ?? null;
        $residenceState = $data['residence_state'] ?? $data['residenceTown'] ?? $data['state_of_origin'] ?? null;
        $gender = !empty($data['gender']) ? strtoupper((string) $data['gender']) : (!empty($data['sex']) ? strtoupper((string) $data['sex']) : null);
        // Never synthesise the NIN from the request input: a phone
        // number or echoed input printed as a NIN is a false slip.
        $nin = $data['nin'] ?? $data['national_identity_number'] ?? $data['vnin'] ?? null;
        $photo = $data['photo'] ?? $data['image'] ?? $data['selfie'] ?? $data['picture'] ?? null;

        $normalized = array_merge($data, [
            'firstname' => $firstname,
            'surname' => $surname,
            'middlename' => $middlename,
            'telephoneno' => $telephoneno,
            'birthdate' => $birthdate,
            'residence_address' => $residenceAddress,
            'residence_state' => $residenceState,
            'gender' => $gender,
            'nin' => $nin,
            'photo' => $photo,
        ]);

        return $normalized;
    }
}

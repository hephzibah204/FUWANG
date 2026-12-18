<?php

namespace App\Services\NinAuth;

use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Services\Verification\EvidenceGate;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * NINAuth verification provider.
 *
 * Auth is plain `client-id` / `client-secret` headers per the
 * provider documentation; there is no RSA signing or payload
 * encryption in the documented flow, so no keys are stored here.
 * The base URL is not published in the docs: it, the credentials,
 * the enterprise UUID and the default request reason all come from
 * admin settings (SystemSetting `ninauth_*`, mirrored onto the
 * provider row config) or environment. Nothing is hard-coded, and
 * the provider is unconfigured, hence never a candidate, until
 * base_url + client_id + client_secret + enterprise_id are set.
 *
 * Endpoint paths default to the documented resource names and can
 * be overridden per provider row config (`paths` map) when the
 * provider publishes its exact base/path layout, without a deploy.
 */
class NinAuthClient
{
    public const PROVIDER_IDENTIFIER = 'ninauth';
    public const BAND = 7;
    public const SUPPORTED_MODES = ['nin', 'phone', 'share_code', 'selfie'];

    /** Default documented resource paths; {enterprise} / {id} substituted. */
    private const DEFAULT_PATHS = [
        'health' => '/health',
        'request_reasons' => '/enterprises/{enterprise}/request-reasons',
        'pii_fields' => '/enterprises/{enterprise}/pii-fields',
        'raw_nin' => '/enterprises/{enterprise}/verifications/raw-nin',
        'phone_number' => '/enterprises/{enterprise}/verifications/phone-number',
        'sharecode' => '/enterprises/{enterprise}/verifications/sharecode',
        'in_person_create' => '/enterprises/{enterprise}/verifications/in-person',
        'in_person_report' => '/enterprises/{enterprise}/verifications/in-person/{id}/verification-report',
        'online_qr_create' => '/enterprises/{enterprise}/verifications/online-qr',
        'online_qr_regenerate' => '/enterprises/{enterprise}/verifications/online-qr/{id}/regenerate',
        'online_qr_report' => '/enterprises/{enterprise}/verifications/online-qr/{id}/verification-report',
        'static_qr' => '/enterprises/{enterprise}/verifications/static-qr',
    ];

    private readonly array $cfg;
    private readonly array $config;

    public static function isNinAuthProvider(CustomApi $provider): bool
    {
        return strtolower(trim((string) ($provider->provider_identifier ?? ''))) === self::PROVIDER_IDENTIFIER;
    }

    /**
     * Resolve configuration: admin settings first, then environment,
     * then the provider row. No defaults for base_url or secrets.
     *
     * @return array{base_url: string, client_id: string, client_secret: string, enterprise_id: string, request_reason: string}
     */
    public static function resolveConfig(?CustomApi $provider = null): array
    {
        $cfg = $provider && is_array($provider->config) ? $provider->config : [];

        return [
            'base_url' => rtrim(trim((string) (SystemSetting::get('ninauth_base_url') ?: env('NINAUTH_BASE_URL') ?: ($cfg['base_url'] ?? $provider?->endpoint ?? ''))), '/'),
            'client_id' => trim((string) (SystemSetting::get('ninauth_client_id') ?: env('NINAUTH_CLIENT_ID') ?: ($cfg['client_id'] ?? ''))),
            'client_secret' => trim((string) (SystemSetting::get('ninauth_client_secret') ?: env('NINAUTH_CLIENT_SECRET') ?: ($cfg['client_secret'] ?? ''))),
            'enterprise_id' => trim((string) (SystemSetting::get('ninauth_enterprise_id') ?: env('NINAUTH_ENTERPRISE_ID') ?: ($cfg['enterprise_id'] ?? ''))),
            'request_reason' => trim((string) (SystemSetting::get('ninauth_request_reason') ?: env('NINAUTH_REQUEST_REASON') ?: ($cfg['request_reason'] ?? ''))),
        ];
    }

    public static function isConfigured(?CustomApi $provider = null): bool
    {
        if ($provider !== null && !self::isNinAuthProvider($provider)) {
            return false;
        }
        $config = self::resolveConfig($provider);

        return $config['base_url'] !== ''
            && $config['client_id'] !== ''
            && $config['client_secret'] !== ''
            && $config['enterprise_id'] !== '';
    }

    public function __construct(private readonly ?CustomApi $provider = null)
    {
        $this->cfg = $provider && is_array($provider->config) ? $provider->config : [];
        $this->config = self::resolveConfig($provider);

        if (!self::isConfigured($provider)) {
            throw new \RuntimeException('Verification provider is not configured.');
        }
    }

    // ---- Verification endpoints (wired into SmartSwitcher) ----

    public function verifyRawNin(string $nin, ?string $reason = null): array
    {
        $nin = preg_replace('/\D/', '', $nin);

        return $this->verify('raw_nin', [
            'nin' => $nin,
            'requestReason' => $this->reason($reason),
        ], $nin);
    }

    public function verifyPhoneNumber(string $phone, ?string $reason = null): array
    {
        return $this->verify('phone_number', [
            'phoneNumber' => trim($phone),
            'requestReason' => $this->reason($reason),
        ]);
    }

    public function verifyShareCode(string $shareCode, ?string $reason = null): array
    {
        return $this->verify('sharecode', [
            'shareCode' => trim($shareCode),
            'requestReason' => $this->reason($reason),
        ]);
    }

    /**
     * In-person (selfie) verification: create, then read the
     * verification-report. The create acknowledgement alone is
     * never a result; only a report carrying biographic evidence
     * for the requested NIN counts as success.
     */
    public function verifyInPerson(string $nin, string $selfieBase64, ?string $reason = null): array
    {
        $nin = preg_replace('/\D/', '', $nin);
        $created = $this->request('POST', 'in_person_create', [
            'nin' => $nin,
            'selfieImage' => $this->normalizeBase64($selfieBase64),
            'requestReason' => $this->reason($reason),
        ]);

        if ($this->hasBiographicEvidence($created, $nin)) {
            return $this->successResult($created);
        }

        $id = $this->extractId($created['data'] ?? []);
        if ($id !== null) {
            $report = $this->inPersonReport($id);
            if ($this->hasBiographicEvidence($report, $nin)) {
                return $this->successResult($report, $id);
            }
            if (!empty($report['message'])) {
                return $this->failureResult($report);
            }
        }

        return $this->failureResult($created, 'Verification is still being processed.');
    }

    public function inPersonReport(string $verificationId): array
    {
        return $this->request('GET', 'in_person_report', [], $verificationId);
    }

    // ---- Session / QR endpoints (client surface, not yet a paid mode) ----

    public function createOnlineQrSession(array $payload = []): array
    {
        return $this->request('POST', 'online_qr_create', array_merge([
            'requestReason' => $this->reason(null),
        ], $payload));
    }

    public function regenerateOnlineQrSession(string $sessionId): array
    {
        return $this->request('POST', 'online_qr_regenerate', [], $sessionId);
    }

    public function onlineQrReport(string $sessionId): array
    {
        return $this->request('GET', 'online_qr_report', [], $sessionId);
    }

    public function staticQr(array $payload = []): array
    {
        return $payload === []
            ? $this->request('GET', 'static_qr')
            : $this->request('POST', 'static_qr', $payload);
    }

    // ---- Catalogue / health ----

    public function requestReasons(): array
    {
        return $this->request('GET', 'request_reasons');
    }

    public function piiFields(): array
    {
        return $this->request('GET', 'pii_fields');
    }

    public function health(): array
    {
        return $this->request('GET', 'health');
    }

    // ---- Internals ----

    private function verify(string $pathKey, array $payload, ?string $expectedNin = null): array
    {
        $res = $this->request('POST', $pathKey, $payload);

        // EvidenceGate truth: a success flag without biographic
        // evidence for the requested record is not a verification.
        if ($this->hasBiographicEvidence($res, $expectedNin)) {
            return $this->successResult($res);
        }

        return $this->failureResult($res);
    }

    private function successResult(array $res, ?string $referenceId = null): array
    {
        $data = $this->normalizeBiographic(is_array($res['data'] ?? null) ? $res['data'] : []);
        $referenceId = $referenceId ?: $this->extractId($res['data'] ?? []);
        if ($referenceId !== null && empty($data['reference_id'])) {
            $data['reference_id'] = $referenceId;
        }

        return [
            'ok' => true,
            'message' => 'Verification Successful',
            'data' => $data,
            'http_status' => $res['http_status'] ?? 200,
        ];
    }

    private function failureResult(array $res, ?string $fallback = null): array
    {
        $message = trim((string) ($res['message'] ?? ''));
        if (!empty($res['ok']) && $message !== '' && $this->isSuccessWording($message)) {
            // Claimed success, no evidence: never pass the wording on.
            $message = '';
        }

        return [
            'ok' => false,
            'message' => $message !== '' ? $message : ($fallback ?? 'Verification failed'),
            'data' => is_array($res['data'] ?? null) ? $res['data'] : [],
            'http_status' => $res['http_status'] ?? null,
            'response_code' => $res['response_code'] ?? null,
            'terminal' => !empty($res['terminal']),
        ];
    }

    private function hasBiographicEvidence(array $res, ?string $expectedNin = null): bool
    {
        if (empty($res['ok'])) {
            return false;
        }
        $normalized = $this->normalizeBiographic(is_array($res['data'] ?? null) ? $res['data'] : []);

        return EvidenceGate::identityEvidence($normalized, $expectedNin);
    }

    /**
     * Map the provider `biographicData` object onto the identity
     * shape every other provider returns, so SmartSwitcher,
     * EvidenceGate, slips and PDFs see one schema.
     */
    public function normalizeBiographic(array $payload): array
    {
        $bio = $this->findBiographic($payload);
        $flat = EvidenceGate::flatten($payload);
        $src = array_merge($flat, $bio);

        $pick = static function (array $keys) use ($src) {
            foreach ($keys as $key) {
                if (isset($src[$key]) && is_scalar($src[$key]) && trim((string) $src[$key]) !== '') {
                    return trim((string) $src[$key]);
                }
            }
            return null;
        };

        $gender = $pick(['gender', 'sex']);

        $normalized = array_merge($src, [
            'firstname' => $pick(['firstname', 'firstName', 'first_name']),
            'surname' => $pick(['surname', 'lastName', 'lastname', 'last_name']),
            'middlename' => $pick(['middlename', 'middleName', 'middle_name']),
            'nin' => $pick(['nin', 'nationalIdentityNumber', 'national_identity_number']),
            'telephoneno' => $pick(['telephoneno', 'phoneNumber', 'phone_number', 'phone', 'mobile']),
            'birthdate' => $pick(['birthdate', 'dateOfBirth', 'date_of_birth', 'dob']),
            'gender' => $gender !== null ? strtoupper($gender) : null,
            'residence_address' => $pick(['residence_address', 'residenceAddress', 'address', 'residenceAddressLine1']),
            'residence_state' => $pick(['residence_state', 'residenceState', 'stateOfResidence', 'state']),
            'photo' => $pick(['photo', 'image', 'picture', 'photoBase64', 'photo_base64']),
        ]);

        // Provider internals never travel with the identity payload.
        foreach (['client_id', 'client_secret', 'clientId', 'clientSecret', 'enterprise_id', 'enterpriseId'] as $internal) {
            unset($normalized[$internal]);
        }

        return $normalized;
    }

    private function findBiographic(array $payload): array
    {
        foreach (['biographicData', 'biographic_data', 'biographic'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return $payload[$key];
            }
        }
        foreach (['data', 'result', 'response', 'verification', 'report'] as $nest) {
            if (isset($payload[$nest]) && is_array($payload[$nest])) {
                $found = $this->findBiographic($payload[$nest]);
                if ($found !== []) {
                    return $found;
                }
            }
        }

        return [];
    }

    private function extractId(mixed $payload): ?string
    {
        if (!is_array($payload)) {
            return null;
        }
        $flat = EvidenceGate::flatten($payload);
        foreach (['verificationId', 'verification_id', 'sessionId', 'session_id', 'referenceId', 'reference_id', 'reference', 'id'] as $key) {
            if (!empty($flat[$key]) && is_scalar($flat[$key])) {
                return (string) $flat[$key];
            }
        }

        return null;
    }

    private function request(string $method, string $pathKey, array $payload = [], ?string $id = null): array
    {
        $url = $this->url($pathKey, $id);

        try {
            $http = Http::timeout((int) ($this->provider?->timeout_seconds ?: 45))
                ->acceptJson()
                ->withHeaders([
                    'client-id' => $this->config['client_id'],
                    'client-secret' => $this->config['client_secret'],
                    'Content-Type' => 'application/json',
                ]);

            $response = strtoupper($method) === 'GET'
                ? $http->get($url, $payload)
                : $http->asJson()->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('NINAuth request failed', ['path' => $pathKey, 'error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.', 'data' => [], 'http_status' => null];
        }

        return $this->decode($response);
    }

    private function decode(Response $response): array
    {
        $status = $response->status();
        $json = $response->json();

        if (!is_array($json)) {
            return [
                'ok' => false,
                'message' => 'Invalid response from verification service.',
                'data' => [],
                'http_status' => $status,
            ];
        }

        $message = $this->extractMessage($json);
        $ok = $response->successful() && $this->isSuccessPayload($json);

        return [
            'ok' => $ok,
            'message' => $message !== '' ? $message : ($ok ? 'Success' : 'Verification failed'),
            'data' => $json,
            'http_status' => $status,
            'response_code' => $json['code'] ?? $json['response_code'] ?? $json['errorCode'] ?? null,
        ];
    }

    private function isSuccessPayload(array $json): bool
    {
        foreach (['success', 'status', 'verified', 'isVerified'] as $key) {
            if (($json[$key] ?? null) === true) {
                return true;
            }
            if (is_string($json[$key] ?? null) && $this->isSuccessWording($json[$key])) {
                return true;
            }
        }
        $data = $json['data'] ?? null;
        if (is_array($data)) {
            foreach (['success', 'status', 'verified', 'isVerified'] as $key) {
                if (($data[$key] ?? null) === true) {
                    return true;
                }
                if (is_string($data[$key] ?? null) && $this->isSuccessWording($data[$key])) {
                    return true;
                }
            }
        }
        // Some endpoints answer with the record itself and no flag;
        // biographic evidence is still required before any success
        // is reported to a caller, so presence alone is safe here.
        return $this->findBiographic($json) !== [];
    }

    private function isSuccessWording(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['success', 'successful', 'verified', 'completed', 'complete', 'valid', 'approved', 'ok', '00', '200'], true);
    }

    private function extractMessage(array $json): string
    {
        foreach (['message', 'detail', 'error', 'description'] as $key) {
            $value = $json[$key] ?? ($json['data'][$key] ?? null);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_array($value)) {
                $nested = $this->extractMessage($value);
                if ($nested !== '') {
                    return $nested;
                }
            }
        }

        return '';
    }

    private function url(string $pathKey, ?string $id = null): string
    {
        $paths = is_array($this->cfg['paths'] ?? null) ? $this->cfg['paths'] : [];
        $path = trim((string) ($paths[$pathKey] ?? self::DEFAULT_PATHS[$pathKey] ?? ''));
        $path = str_replace(
            ['{enterprise}', '{enterprise_id}', '{id}'],
            [rawurlencode($this->config['enterprise_id']), rawurlencode($this->config['enterprise_id']), rawurlencode((string) $id)],
            $path
        );

        return $this->config['base_url'] . '/' . ltrim($path, '/');
    }

    private function reason(?string $reason): string
    {
        $reason = trim((string) $reason);

        return $reason !== '' ? $reason : $this->config['request_reason'];
    }

    private function normalizeBase64(string $value): string
    {
        return str_contains($value, ',') ? last(explode(',', $value)) : $value;
    }
}

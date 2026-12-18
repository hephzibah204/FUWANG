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
 * The base URL defaults to the official developers host and can be
 * overridden in admin settings. Credentials and the default request
 * reason come from admin settings (SystemSetting `ninauth_*`,
 * mirrored onto the provider row config) or environment. The client
 * secret is admin-entered only and is never hard-coded. When the
 * supplied client ID is enterprise-style (ENT...) and no separate
 * enterprise ID is set, it doubles as the enterprise ID. The
 * provider is unconfigured, hence never a candidate, until client_id
 * + client_secret are set.
 *
 * Endpoint paths are exactly the documented
 * /api/v1/integration/enterprise/... layout and can still be
 * overridden per provider row config (`paths` map) without a deploy.
 */
class NinAuthClient
{
    public const PROVIDER_IDENTIFIER = 'ninauth';
    public const BAND = 1;
    public const SUPPORTED_MODES = ['nin', 'phone', 'share_code', 'selfie'];
    public const DEFAULT_BASE_URL = 'https://app.ninauth.nimc.gov.ng';

    /** Default documented resource paths; {enterprise} / {id} substituted. */
    private const DEFAULT_PATHS = [
        'health' => '/api/v1/health',
        'request_reasons' => '/api/v1/integration/enterprise/request-reasons',
        'pii_fields' => '/api/v1/integration/enterprise/pii-fields',
        'raw_nin' => '/api/v1/integration/enterprise/raw-nin/verify/{enterprise}',
        'phone_number' => '/api/v1/integration/enterprise/phone-number/verify/{enterprise}',
        'sharecode' => '/api/v1/integration/enterprise/sharecode/verify/{enterprise}',
        'in_person_create' => '/api/v1/integration/enterprise/in-person/create/{enterprise}',
        'in_person_report' => '/api/v1/integration/enterprise/in-person/session/verification-report',
        'online_qr_create' => '/api/v1/integration/enterprise/online/session/create',
        'online_qr_regenerate' => '/api/v1/integration/enterprise/online/session/regenerate/{id}',
        'online_qr_report' => '/api/v1/integration/enterprise/online/session/verification-report',
        'static_qr' => '/api/v1/integration/enterprise/online/static-qr/generate',
    ];

    private readonly array $cfg;
    private readonly array $config;

    public static function isNinAuthProvider(CustomApi $provider): bool
    {
        return strtolower(trim((string) ($provider->provider_identifier ?? ''))) === self::PROVIDER_IDENTIFIER;
    }

    /**
     * Resolve configuration: admin settings first, then environment,
     * then the provider row. Base URL defaults to the official
     * developers host; an enterprise-style client ID (ENT...) doubles
     * as enterprise_id when no separate one is set. No secret default.
     *
     * @return array{base_url: string, client_id: string, client_secret: string, enterprise_id: string, request_reason: string}
     */
    public static function resolveConfig(?CustomApi $provider = null): array
    {
        $cfg = $provider && is_array($provider->config) ? $provider->config : [];

        $clientId = trim((string) (SystemSetting::get('ninauth_client_id') ?: env('NINAUTH_CLIENT_ID') ?: ($cfg['client_id'] ?? '')));
        $enterpriseId = trim((string) (SystemSetting::get('ninauth_enterprise_id') ?: env('NINAUTH_ENTERPRISE_ID') ?: ($cfg['enterprise_id'] ?? '')));
        if ($enterpriseId === '' && str_starts_with(strtoupper($clientId), 'ENT')) {
            $enterpriseId = $clientId;
        }

        return [
            'base_url' => rtrim(trim((string) (SystemSetting::get('ninauth_base_url') ?: env('NINAUTH_BASE_URL') ?: ($cfg['base_url'] ?? $provider?->endpoint ?? '') ?: self::DEFAULT_BASE_URL)), '/'),
            'client_id' => $clientId,
            'client_secret' => trim((string) (SystemSetting::get('ninauth_client_secret') ?: env('NINAUTH_CLIENT_SECRET') ?: ($cfg['client_secret'] ?? ''))),
            'enterprise_id' => $enterpriseId,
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

    /** Truthful admin status from credential shape; never a units claim. */
    public static function environmentLabel(?CustomApi $provider = null): string
    {
        if (!self::isConfigured($provider)) {
            return 'Not configured';
        }
        $config = self::resolveConfig($provider);
        $secret = strtolower($config['client_secret']);
        $base = strtolower($config['base_url']);
        if (str_starts_with($secret, 'live_') || str_contains($secret, '_live_')) {
            return 'Live';
        }
        if (str_contains($secret, 'demo') || str_contains($secret, 'test') || str_contains($secret, 'sandbox')
            || str_contains($base, 'sandbox') || str_contains($base, 'demo') || str_contains($base, 'test')) {
            return 'Demo';
        }
        return 'Configured';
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
            'shareCode' => strtoupper(trim($shareCode)),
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
            'selfieImage' => ['image' => $this->normalizeBase64($selfieBase64)],
            'requestReason' => $this->reason($reason),
        ]);

        if ($this->hasBiographicEvidence($created, $nin)) {
            return $this->successResult($created);
        }

        $id = $this->extractId($created['data'] ?? []);
        if ($id !== null) {
            $report = $this->inPersonReport($id, $this->extractProvisionalId($created['data'] ?? []));
            if ($this->hasBiographicEvidence($report, $nin)) {
                return $this->successResult($report, $id);
            }
            if (!empty($report['message'])) {
                return $this->failureResult($report);
            }
        }

        return $this->failureResult($created, 'Verification is still being processed.');
    }

    public function inPersonReport(string $sessionId, ?string $provisionalId = null): array
    {
        return $this->request('POST', 'in_person_report', array_filter([
            'enterpriseId' => $this->config['enterprise_id'],
            'sessionId' => $sessionId,
            'provisionalId' => $provisionalId,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    // ---- Session / QR endpoints (client surface, not yet a paid mode) ----

    public function createOnlineQrSession(array $payload = []): array
    {
        return $this->request('POST', 'online_qr_create', array_merge([
            'enterpriseId' => $this->config['enterprise_id'],
            'requestReason' => $this->reason(null),
        ], $payload));
    }

    public function regenerateOnlineQrSession(string $sessionId): array
    {
        return $this->request('GET', 'online_qr_regenerate', [], $sessionId);
    }

    public function onlineQrReport(string $sessionId, ?string $provisionalId = null): array
    {
        return $this->request('POST', 'online_qr_report', array_filter([
            'enterpriseId' => $this->config['enterprise_id'],
            'sessionId' => $sessionId,
            'provisionalId' => $provisionalId,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    public function staticQr(array $payload = []): array
    {
        return $this->request('POST', 'static_qr', array_merge([
            'enterpriseId' => $this->config['enterprise_id'],
            'requestReason' => $this->reason(null),
        ], $payload));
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

    private function extractProvisionalId(mixed $payload): ?string
    {
        if (!is_array($payload)) {
            return null;
        }
        $flat = EvidenceGate::flatten($payload);
        foreach (['provisionalId', 'provisional_id'] as $key) {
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

<?php

namespace App\Services\Vuvaa;

use App\Models\CustomApi;
use App\Models\SystemSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class VuvaaClient
{
    private const TOKEN_TTL_SECONDS = 10800;

    // Owner ruling 2026-12-11: Vuvaa demo restored. Demo is the default
    // configuration; complete live credentials entered in admin override it.
    public const DEMO_CONFIG = [
        'endpoint' => 'https://premiere.vuvaa.com/demo/NIN_Validation_LIVE',
        'username' => 'fuwa_demo_0417190741',
        'password' => 'Password',
        'encryption_key' => 'FD!-F=15B46BAD21',
        'encryption_iv' => '0123456789012345',
    ];

    public static function isVuvaaProvider(CustomApi $provider): bool
    {
        $id = strtolower((string) ($provider->provider_identifier ?? ''));
        if (str_contains($id, 'vuvaa')) {
            return true;
        }

        return str_contains(strtolower((string) ($provider->endpoint ?? '')), 'vuvaa.com');
    }

    private readonly array $cfg;
    private readonly VuvaaCrypto $crypto;
    private readonly string $endpoint;
    private readonly string $resolvedUsername;
    private readonly string $resolvedPassword;

    /**
     * Resolve configuration: complete live credentials from admin
     * settings, environment, or the provider row override the demo
     * defaults. Partial or demo values fall back to the full demo set,
     * so live and demo fields never mix.
     *
     * @return array{endpoint: string, username: string, password: string, encryption_key: string, encryption_iv: string}
     */
    public static function resolveConfig(CustomApi $provider): array
    {
        $cfg = is_array($provider->config) ? $provider->config : [];

        $configured = [
            'endpoint' => trim((string) (SystemSetting::get('vuvaa_endpoint') ?: env('VUVAA_LIVE_URL') ?: ($provider->endpoint ?? ''))),
            'username' => trim((string) (SystemSetting::get('vuvaa_username') ?: env('VUVAA_USERNAME') ?: ($cfg['username'] ?? ''))),
            'password' => trim((string) (SystemSetting::get('vuvaa_password') ?: env('VUVAA_PASSWORD') ?: ($cfg['password'] ?? ''))),
            'encryption_key' => trim((string) (SystemSetting::get('vuvaa_encryption_key') ?: env('VUVAA_ENCRYPTION_KEY') ?: ($cfg['encryption_key'] ?? ''))),
            'encryption_iv' => trim((string) (SystemSetting::get('vuvaa_encryption_iv') ?: env('VUVAA_ENCRYPTION_IV') ?: ($cfg['encryption_iv'] ?? ''))),
        ];

        $complete = !in_array('', $configured, true);
        if ($complete && !self::isDemoConfig($configured)) {
            return $configured;
        }

        return self::DEMO_CONFIG;
    }

    public static function isDemoConfig(array $config): bool
    {
        $endpoint = strtolower((string) ($config['endpoint'] ?? ''));
        $username = strtolower((string) ($config['username'] ?? ''));

        return str_contains($endpoint, '/demo') || str_contains($username, 'demo');
    }

    public static function isDemoMode(CustomApi $provider): bool
    {
        return self::isDemoConfig(self::resolveConfig($provider));
    }

    /** Configured in either mode: demo defaults always count. */
    public static function isConfigured(CustomApi $provider): bool
    {
        if (!self::isVuvaaProvider($provider)) {
            return false;
        }

        return !in_array('', self::resolveConfig($provider), true);
    }

    /** True only when complete live credentials override the demo. */
    public static function isLiveConfigured(CustomApi $provider): bool
    {
        return self::isConfigured($provider) && !self::isDemoMode($provider);
    }

    public function __construct(private readonly CustomApi $provider)
    {
        $this->cfg = is_array($provider->config) ? $provider->config : [];
        $config = self::resolveConfig($provider);

        if ($config['endpoint'] === ''
            || $config['username'] === ''
            || $config['password'] === ''
            || $config['encryption_key'] === ''
            || $config['encryption_iv'] === '') {
            throw new \RuntimeException('Verification provider is not configured.');
        }

        $this->endpoint = $config['endpoint'];
        $this->resolvedUsername = $config['username'];
        $this->resolvedPassword = $config['password'];
        $this->crypto = new VuvaaCrypto($config['encryption_key'], $config['encryption_iv']);
    }

    public function verifyNin(string $nin, ?string $referenceId = null): array
    {
        $nin = preg_replace('/\D/', '', $nin);
        $referenceId = $referenceId ?: $this->generateReferenceId();

        $data = [
            'username' => $this->username(),
            'nin' => $nin,
            'reference_id' => $referenceId,
            'reason' => $this->defaultReason(),
        ];

        return $this->postEncrypted($this->path('verify_nin_path', '/verify_nin'), $data, true);
    }

    public function verifyBvn(string $bvn, ?string $referenceId = null): array
    {
        $bvn = preg_replace('/\D/', '', $bvn);
        $referenceId = $referenceId ?: $this->generateReferenceId();

        $data = [
            'username' => $this->username(),
            'bvn' => $bvn,
            'reference_id' => $referenceId,
        ];

        return $this->postEncrypted('/verify_bvn', $data, true);
    }

    public function verifyInPerson(string $nin, string $selfieBase64, ?string $referenceId = null): array
    {
        $nin = preg_replace('/\D/', '', $nin);
        $referenceId = $referenceId ?: $this->generateReferenceId();
        $selfieBase64 = $this->normalizeBase64($selfieBase64);

        $data = [
            'username' => $this->username(),
            'nin' => $nin,
            'selfieImage' => $selfieBase64,
            'reference_id' => $referenceId,
            'reason' => $this->defaultReason(),
        ];

        return $this->postEncrypted($this->path('in_person_path', '/in_person_verification'), $data, true);
    }

    public function verifyShareCode(string $shareCode, ?string $referenceId = null, ?string $reason = null): array
    {
        $referenceId = $referenceId ?: $this->generateReferenceId();

        $reason = trim((string) $reason);
        if ($reason === '') {
            $reason = $this->defaultReason();
        }

        $data = [
            'username' => $this->username(),
            'shareCode' => $shareCode,
            'reference_id' => $referenceId,
            'reason' => $reason,
        ];

        return $this->postEncrypted($this->path('share_code_path', '/share_code'), $data, true);
    }

    public function requery(string $referenceId): array
    {
        $data = [
            'username' => $this->username(),
            'reference_id' => $referenceId,
        ];

        return $this->postEncrypted($this->path('requery_path', '/requery'), $data, true);
    }

    public function getWalletDetails(): array
    {
        return $this->postEncrypted('/get_wallet_details', ['username' => $this->username()], true);
    }

    public function transactionHistory(array $filters = []): array
    {
        $data = array_merge(['username' => $this->username()], $filters);
        return $this->postEncrypted('/transaction_history', $data, true);
    }

    public function createUser(array $payload): array
    {
        return $this->postEncrypted('/create_user', $payload, false);
    }

    public function getReasons(): array
    {
        return $this->postEncrypted('/getReasons', ['username' => $this->username()], true);
    }

    private function postEncrypted(string $path, array $data, bool $authenticated): array
    {
        $url = $this->url($path);
        $headers = $this->headers();

        if ($authenticated) {
            $token = $this->getAccessToken();
            if ($token === null) {
                return ['ok' => false, 'message' => 'Authentication failed.', 'data' => []];
            }
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $payload = ['payload' => $this->crypto->encryptToBase64($data)];

        $response = $this->http($headers)->post($url, $payload);

        if ($authenticated && $response->status() === 401) {
            $this->forgetToken();
            $token = $this->getAccessToken();
            if ($token === null) {
                return ['ok' => false, 'message' => 'Re-authentication failed.', 'data' => []];
            }
            $headers['Authorization'] = 'Bearer ' . $token;
            $response = $this->http($headers)->post($url, $payload);
        }

        return $this->decodeResponse($response);
    }

    public function login(): ?string
    {
        $loginPayload = [
            'username' => $this->username(),
            'password' => $this->password(),
        ];

        $response = $this->http($this->headers())->post($this->url('/login'), [
            'payload' => $this->crypto->encryptToBase64($loginPayload),
        ]);

        $decoded = $this->decodeResponse($response);
        if (!$decoded['ok']) {
            // Consider logging the failure reason
            return null;
        }

        $token = Arr::get($decoded, 'data.data.access_token') 
            ?? Arr::get($decoded, 'data.access_token')
            ?? Arr::get($decoded, 'data.data.accessToken') 
            ?? Arr::get($decoded, 'data.accessToken');
        if (!is_string($token) || $token === '') {
            return null;
        }

        Cache::put($this->tokenCacheKey(), $token, now()->addSeconds(self::TOKEN_TTL_SECONDS - 300));

        return $token;
    }

    public function getAccessToken(): ?string
    {
        $token = Cache::get($this->tokenCacheKey());
        if (is_string($token) && $token !== '') {
            return $token;
        }
        return $this->login();
    }

    public function forgetToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    private function decodeResponse(Response $response): array
    {
        $status = $response->status();
        $body = $response->body();
        $json = $response->json();

        if (!$response->successful()) {
            if (is_array($json) && isset($json['payload']) && is_string($json['payload'])) {
                try {
                    $decrypted = $this->crypto->decryptBase64ToArray($json['payload']);
                    return [
                        'ok' => false,
                        'message' => $decrypted['message'] ?? $decrypted['detail'] ?? ('HTTP Error ' . $status),
                        'data' => $decrypted,
                        'status' => $status,
                    ];
                } catch (\Throwable $e) {
                    // Fall through to standard HTTP error handling
                }
            }

            $message = 'HTTP Error ' . $status;
            if (is_array($json) && (isset($json['message']) || isset($json['detail']))) {
                $message = $json['message'] ?? $json['detail'];
            }
            return ['ok' => false, 'message' => $message, 'data' => $json ?: $body, 'status' => $status];
        }

        if (!is_array($json) || !isset($json['payload'])) {
            \Illuminate\Support\Facades\Log::error('Vuvaa Response Payload Missing', [
                'status' => $status,
                'body' => $body,
            ]);
            return ['ok' => false, 'message' => 'Invalid response format: missing payload.', 'data' => $json ?: $body];
        }

        try {
            $decrypted = $this->crypto->decryptBase64ToArray($json['payload']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Vuvaa Decryption Exception', [
                'error' => $e->getMessage(),
                'payload' => $json['payload'],
            ]);
            return ['ok' => false, 'message' => 'Decryption failed: ' . $e->getMessage(), 'data' => []];
        }

        $statusCode = $decrypted['statusCode'] ?? $decrypted['status_code'] ?? $decrypted['status'] ?? $decrypted['code'] ?? null;
        $statusText = strtolower((string) $statusCode);
        $ok = in_array($statusText, ['00', '200', 'success', 'ok', 'true'], true);

        // Normalize wallet units so callers can read a stable key.
        if (isset($decrypted['data'][0]['validation_units'])) {
            $decrypted['wallet_units'] = (int) $decrypted['data'][0]['validation_units'];
        } elseif (isset($decrypted['data']['validation_units'])) {
            $decrypted['wallet_units'] = (int) $decrypted['data']['validation_units'];
        }

        return [
            'ok' => $ok,
            'message' => $decrypted['message'] ?? ($ok ? 'Success' : 'Failed'),
            'data' => $decrypted,
        ];
    }

    private function url(string $path): string
    {
        return rtrim($this->endpoint, '/') . '/' . ltrim($path, '/');
    }

    private function headers(): array
    {
        return array_merge($this->provider->headers ?? [], ['Content-Type' => 'application/json']);
    }

    private function http(array $headers)
    {
        return Http::timeout((int) ($this->provider->timeout_seconds ?? 60))->withHeaders($headers);
    }

    private function username(): string
    {
        return $this->resolvedUsername;
    }

    private function password(): string
    {
        return $this->resolvedPassword;
    }

    private function normalizeBase64(string $value): string
    {
        if (str_contains($value, ',')) {
            return last(explode(',', $value));
        }
        return $value;
    }

    private function path(string $key, string $fallback): string
    {
        $configured = trim((string) ($this->cfg[$key] ?? ''));
        if ($configured === '') {
            return $fallback;
        }

        return '/' . ltrim($configured, '/');
    }

    private function defaultReason(): string
    {
        return trim((string) ($this->cfg['reason'] ?? env('VUVAA_REASON') ?? 'nyscCheck'));
    }

    private function tokenCacheKey(): string
    {
        return 'vuvaa.token.' . md5($this->username());
    }

    private function generateReferenceId(): string
    {
        return ($this->cfg['reference_prefix'] ?? 'REF') . date('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
    }
}

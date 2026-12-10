<?php

namespace App\Services;

use App\Models\CustomApi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ServiceRouter
{
    protected string $serviceType;
    protected array $providers = [];

    public function __construct(string $serviceType)
    {
        $this->serviceType = $serviceType;
        $this->loadProviders();
    }

    public static function for(string $serviceType): self
    {
        return new static($serviceType);
    }

    protected function loadProviders(): void
    {
        $this->providers = CustomApi::where('service_type', $this->serviceType)
            ->where('status', true)
            ->orderBy('priority', 'asc')
            ->get()
            ->all();
    }

    /**
     * Get all active providers for this service
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    /**
     * Attempt to verify using providers in order of priority
     */
    public function verify(array $payload, ?int $providerId = null): array
    {
        if ($providerId) {
            $specificProvider = collect($this->providers)->firstWhere('id', $providerId);
            if ($specificProvider) {
                return $this->callProvider($specificProvider, $payload);
            }
        }

        if (empty($this->providers)) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active providers found for ' . $this->serviceType);
        }

        $errors = [];
        foreach ($this->providers as $provider) {
            try {
                $response = $this->callProvider($provider, $payload);
                if ($response['status']) {
                    return $response;
                }
                $errors[] = "{$provider->name}: " . ($response['message'] ?? 'Unknown error');
            } catch (\Throwable $e) {
                $errors[] = "{$provider->name}: Service temporarily unavailable";
                Log::error("Provider Failover: {$provider->name} failed.", ['error' => $e->getMessage()]);
            }
        }

        Log::error('ServiceRouter: all providers failed for ' . $this->serviceType, ['errors' => $errors]);

        return [
            'status' => false,
            'message' => 'All verification channels are currently unavailable. Please try again shortly.',
        ];
    }

    protected function callProvider(CustomApi $provider, array $payload): array
    {
        $http = Http::timeout($provider->timeout_seconds ?: 45);
        
        $headers = $provider->headers ?: [];
        $apiKey = $provider->api_key;
        $endpoint = $provider->endpoint;

        // Custom provider-specific logic
        if ($provider->provider_identifier === 'robosttech') {
            $headers['api-key'] = $apiKey;
            $headers['Content-Type'] = 'application/json';
        } elseif ($provider->provider_identifier === 'dataverify') {
            $payload['api_key'] = $apiKey;
        }

        if (!empty($headers)) {
            $http = $http->withHeaders($headers);
        }

        try {
            $response = $http->post($endpoint, $payload);
        } catch (\Throwable $e) {
            Log::warning("Provider {$provider->name} network failure", [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => false,
                'message' => 'Verification provider service unavailable.',
                'provider' => $provider->name,
                'provider_id' => $provider->id,
            ];
        }

        if ($response->successful()) {
            try {
                $data = $response->json();
                if (!is_array($data)) {
                    throw new \RuntimeException('Provider returned invalid JSON response.');
                }
                // HTTP 200 is transport, not outcome. A failure
                // body, a not-found message or empty data must
                // fail over, not stop at a false success.
                $statusWord = strtolower(trim((string) ($data['status'] ?? '')));
                $reqStatus = strtolower(trim((string) ($data['request_status'] ?? $data['data']['request_status'] ?? '')));
                $payload = $data['data'] ?? $data['user_data'] ?? null;
                $outcomeOk = ($data['status'] ?? null) !== false
                    && ($data['success'] ?? null) !== false
                    && !in_array($statusWord, \App\Services\Verification\EvidenceGate::FAILURE_WORDS, true)
                    && !in_array($reqStatus, \App\Services\Verification\EvidenceGate::FAILURE_WORDS, true)
                    && is_array($payload) && $payload !== [];
                if (!$outcomeOk) {
                    return [
                        'status' => false,
                        'message' => 'Verification was not successful. Please check the details and try again.',
                        'provider' => $provider->name,
                        'provider_id' => $provider->id,
                    ];
                }
                return [
                    'status' => true,
                    'data' => $data,
                    'provider' => $provider->name,
                    'provider_id' => $provider->id
                ];
            } catch (\Exception $e) {
                return [
                    'status' => false,
                    'message' => 'JSON Parsing Error: ' . $e->getMessage(),
                    'provider' => $provider->name
                ];
            }
        }

        $errorData = $response->json();
        $message = (is_array($errorData) ? ($errorData['message'] ?? $errorData['detail'] ?? null) : null) ?: 'Provider connection error (' . $response->status() . ')';

        return [
            'status' => false,
            'message' => $message,
            'provider' => $provider->name
        ];
    }
}

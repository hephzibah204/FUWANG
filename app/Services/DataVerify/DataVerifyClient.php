<?php

namespace App\Services\DataVerify;

use App\Models\ApiCenter;
use App\Models\CustomApi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DataVerifyClient
{
    public function __construct(private readonly ?CustomApi $provider = null)
    {
    }

    public static function normalizeDomain(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        // Migrate all requests from legacy dataverify domains to dataverify.org
        return (string) preg_replace(
            '#https?://(?:api\.)?dataverify\.(?:com\.ng|ng)#i',
            'https://dataverify.org',
            $url
        );
    }

    public static function isDataVerifyProvider(?CustomApi $provider): bool
    {
        if (!$provider) {
            return false;
        }

        $identifier = strtolower((string) ($provider->provider_identifier ?? ''));
        if (str_contains($identifier, 'dataverify')) {
            return true;
        }

        $endpoint = strtolower((string) ($provider->endpoint ?? ''));

        return str_contains($endpoint, 'dataverify.org')
            || str_contains($endpoint, 'dataverify.com.ng')
            || str_contains($endpoint, 'dataverify.ng');
    }

    public function verifyNin(string $nin, ?string $validationType = null): array
    {
        return $this->verify('nin', [
            'number' => $nin,
            'validation_type' => $validationType,
        ]);
    }

    public function verifyPhone(string $phone): array
    {
        return $this->verify('phone', [
            'number' => $phone,
        ]);
    }

    public function verifyTracking(string $trackingId): array
    {
        return $this->verify('tracking', [
            'number' => $trackingId,
            'tracking_id' => $trackingId,
        ]);
    }

    /**
     * @param array{
     *   number?: string,
     *   firstname?: string,
     *   lastname?: string,
     *   dob?: string,
     *   gender?: string
     * } $input
     * @return array{ok:bool,message:string,data:array}
     */
    public function verify(string $mode, array $input, ?string $requestedType = null): array
    {
        if (!in_array($mode, ['nin', 'phone', 'demographic', 'tracking', 'tid'], true)) {
            return ['ok' => false, 'message' => 'Selected mode is not supported by DataVerify.', 'data' => []];
        }

        $configuredEndpoint = (string) $this->provider->endpoint;
        $path = $this->resolvePath($mode, $requestedType);
        $url = $this->resolveEndpoint($configuredEndpoint, $path);

        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return ['ok' => false, 'message' => 'DataVerify API key is missing.', 'data' => []];
        }

        $headers = is_array($this->provider->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = ['api_key' => $apiKey];
        if ($mode === 'nin') {
            $payload['nin'] = preg_replace('/\D/', '', (string) ($input['number'] ?? ''));
            if (!empty($input['validation_type'])) {
                $payload['validation_type'] = trim((string) $input['validation_type']);
            }
        } elseif ($mode === 'phone') {
            $payload['phone'] = preg_replace('/\D/', '', (string) ($input['number'] ?? ''));
        } elseif ($mode === 'tracking' || $mode === 'tid') {
            $tid = trim((string) ($input['tracking_id'] ?? $input['number'] ?? $input['tid'] ?? ''));
            $payload['tracking_id'] = $tid;
            $payload['tid'] = $tid;
        } else {
            $payload['firstname'] = strtoupper(trim((string) ($input['firstname'] ?? '')));
            $payload['lastname'] = strtoupper(trim((string) ($input['lastname'] ?? '')));
            $payload['dob'] = $this->formatDob((string) ($input['dob'] ?? ''));
            $payload['gender'] = $this->normalizeGender((string) ($input['gender'] ?? ''));
        }
        $res = Http::timeout((int) ($this->provider->timeout_seconds ?: 60))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->post($url, $payload);
        $json = $res->json();

        if (!$res->successful()) {
            $message = (is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null)
                ?: 'DataVerify verification failed.';

            Log::warning('DataVerify NIN call failed', [
                'provider_id' => $this->provider->id,
                'status' => $res->status(),
                'mode' => $mode,
                'url' => $url,
                'body' => $res->body(),
            ]);

            return [
                'ok' => false,
                'message' => $message,
                'data' => is_array($json) ? $json : [],
                'terminal' => $this->isTerminalProviderError($message),
            ];
        }

        if (!is_array($json)) {
            return ['ok' => false, 'message' => 'DataVerify returned invalid response.', 'data' => []];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? '');
        $looksSuccessful = $statusVal === 'success' || $statusVal === 'true' || $responseCode === '00' || $responseCode === '0';
        if (!$looksSuccessful) {
            $message = (string) ($json['message'] ?? 'DataVerify verification was not successful.');

            return [
                'ok' => false,
                'message' => $message,
                'data' => $json,
                'terminal' => $this->isTerminalProviderError($message),
            ];
        }

        return [
            'ok' => true,
            'message' => (string) ($json['message'] ?? 'Verification successful'),
            'data' => is_array($json['data'] ?? null) ? $json['data'] : (is_array($json['user_data'] ?? null) ? $json['user_data'] : $json),
        ];
    }

    /**
     * @return array{ok:bool,message:string,data:array}
     */
    public function verifyBvn(string $bvn, ?string $requestedType = null): array
    {
        $path = $this->resolveBvnPath($requestedType);
        $url = $this->resolveBvnEndpoint((string) $this->provider->endpoint, $path);
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return ['ok' => false, 'message' => 'DataVerify API key is missing.', 'data' => []];
        }

        $headers = is_array($this->provider->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'bvn' => trim($bvn),
        ];

        $res = Http::timeout((int) ($this->provider->timeout_seconds ?: 60))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->post($url, $payload);
        $json = $res->json();

        if (!$res->successful()) {
            Log::warning('DataVerify BVN call failed', [
                'provider_id' => $this->provider->id,
                'status' => $res->status(),
                'url' => $url,
                'body' => $res->body(),
            ]);

            return [
                'ok' => false,
                'message' => (is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null) ?: 'DataVerify BVN verification failed.',
                'data' => is_array($json) ? $json : [],
            ];
        }

        if (!is_array($json)) {
            return ['ok' => false, 'message' => 'DataVerify returned invalid response.', 'data' => []];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? '');
        $looksSuccessful = $statusVal === 'success' || $responseCode === '00';
        if (!$looksSuccessful) {
            return [
                'ok' => false,
                'message' => (string) ($json['message'] ?? 'DataVerify BVN verification was not successful.'),
                'data' => $json,
            ];
        }

        return [
            'ok' => true,
            'message' => (string) ($json['message'] ?? 'BVN verified'),
            'data' => is_array($json['user_data'] ?? null) ? $json['user_data'] : $json,
        ];
    }

    /**
     * Submit a BVN Retrieval request to DataVerify
     *
     * @param string $phone
     * @param string $fullName
     * @param string|null $dob
     * @return array{ok: bool, provider_transaction_id: ?string, message: string, data: array, terminal?: bool}
     */
    public function submitBvnRetrieval(string $phone, string $fullName, ?string $dob = null): array
    {
        $url = $this->resolveBvnRetrievalEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'phone' => trim($phone),
            'phone_number' => trim($phone),
            'name' => trim($fullName),
            'owner_name' => trim($fullName),
            'full_name' => trim($fullName),
        ];

        if (!empty($dob)) {
            $payload['dob'] = $this->formatDob($dob);
        }

        $timeout = (int) ($this->provider?->timeout_seconds ?: 60);

        try {
            $res = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('DataVerify BVN Retrieval submission network error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => 'Network error connecting to DataVerify BVN Retrieval service: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();

        if (!$res->successful()) {
            $message = (is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null)
                ?: 'DataVerify BVN retrieval submission failed with HTTP status ' . $res->status();

            Log::warning('DataVerify BVN retrieval submission HTTP failed', [
                'status' => $res->status(),
                'url' => $url,
                'body' => $res->body(),
            ]);

            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => $message,
                'data' => is_array($json) ? $json : [],
                'terminal' => $this->isTerminalProviderError($message),
            ];
        }

        if (!is_array($json)) {
            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => 'DataVerify returned an invalid response.',
                'data' => [],
            ];
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? '');
        $looksSuccessful = in_array($statusVal, ['success', 'true', 'pending', 'processing', 'ok', 'queued'], true)
            || in_array($responseCode, ['00', '0', '01'], true);

        if (!$looksSuccessful) {
            $message = (string) ($json['message'] ?? 'DataVerify BVN retrieval submission failed.');

            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => $message,
                'data' => $json,
                'terminal' => $this->isTerminalProviderError($message),
            ];
        }

        $providerTxId = $json['transaction_id'] 
            ?? $json['reference'] 
            ?? $json['data']['transaction_id'] 
            ?? $json['data']['reference'] 
            ?? $json['id'] 
            ?? null;

        return [
            'ok' => true,
            'provider_transaction_id' => $providerTxId ? (string) $providerTxId : null,
            'message' => (string) ($json['message'] ?? 'BVN retrieval request submitted successfully.'),
            'data' => is_array($json['data'] ?? null) ? $json['data'] : $json,
        ];
    }

    /**
     * Check BVN Retrieval status on DataVerify
     *
     * @param string $transactionId
     * @return array{ok: bool, status: string, bvn: ?string, message: string, data: array, refund?: bool}
     */
    public function checkBvnRetrievalStatus(string $transactionId): array
    {
        $url = $this->resolveBvnRetrievalStatusEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'status' => 'error',
                'bvn' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'transaction_id' => trim($transactionId),
            'reference' => trim($transactionId),
        ];

        $timeout = (int) ($this->provider?->timeout_seconds ?: 60);

        try {
            $res = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('DataVerify BVN Retrieval status check network error', [
                'url' => $url,
                'tx_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 'pending',
                'bvn' => null,
                'message' => 'Unable to reach provider to check status: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();

        if (!$res->successful() || !is_array($json)) {
            Log::warning('DataVerify BVN retrieval status check non-success response', [
                'status' => $res->status(),
                'url' => $url,
                'body' => $res->body(),
            ]);

            return [
                'ok' => false,
                'status' => 'pending',
                'bvn' => null,
                'message' => is_array($json) ? ($json['message'] ?? 'Failed to check status') : 'Invalid response from provider',
                'data' => is_array($json) ? $json : [],
            ];
        }

        $statusVal = strtolower((string) ($json['status'] ?? $json['data']['status'] ?? ''));
        $message = (string) ($json['message'] ?? $json['detail'] ?? '');
        $data = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json['user_data'] ?? null) ? $json['user_data'] : $json);

        $retrievedBvn = $data['bvn'] 
            ?? $data['bvn_number'] 
            ?? $data['response']['bvn'] 
            ?? $json['bvn'] 
            ?? null;

        // Check for Completed / Success
        if (
            in_array($statusVal, ['completed', 'successful', 'success', 'resolved'], true) 
            || (!empty($retrievedBvn) && strlen(trim((string)$retrievedBvn)) === 11)
        ) {
            return [
                'ok' => true,
                'status' => 'completed',
                'bvn' => (string) $retrievedBvn,
                'message' => $message ?: 'BVN retrieved successfully.',
                'data' => $data,
            ];
        }

        // Check for Not Found / Failed / Refundable condition
        $lowerMsg = strtolower($message);
        $isNotFound = in_array($statusVal, ['not_found', 'not found', 'failed', 'declined', 'rejected', 'unresolved'], true)
            || str_contains($lowerMsg, 'not found')
            || str_contains($lowerMsg, 'no record')
            || str_contains($lowerMsg, 'cannot find')
            || str_contains($lowerMsg, 'could not be retrieved');

        if ($isNotFound) {
            return [
                'ok' => false,
                'status' => 'not_found',
                'bvn' => null,
                'message' => $message ?: 'BVN record not found.',
                'data' => $data,
                'refund' => true,
            ];
        }

        // Still pending / processing
        return [
            'ok' => true,
            'status' => 'pending',
            'bvn' => null,
            'message' => $message ?: 'BVN retrieval is currently in progress.',
            'data' => $data,
        ];
    }

    /**
     * Instant BVN retrieval transaction ids are prefixed IBVN by
     * DataVerify (the queued endpoint uses BVNR), which is how the
     * poller and the status check know which status endpoint a
     * pending request belongs to.
     */
    public static function isInstantBvnTransactionId(?string $transactionId): bool
    {
        return is_string($transactionId) && str_starts_with($transactionId, 'IBVN');
    }

    /**
     * Instant BVN Retrieval (DataVerify, launched 2026-12-01).
     *
     * One synchronous call: send the phone number and the owner's
     * name, get the full BVN record back in the same response,
     * usually within seconds. DataVerify charges only when a BVN is
     * found; a miss is refunded inside the same reply. Rarely the
     * search is still finishing (request_status "pending") — the
     * transaction id can then be resolved through
     * checkBvnRetrievalInstantStatus().
     *
     * Returns the platform-normalized shape:
     * ['ok', 'status' => completed|not_found|pending|error, 'bvn',
     *  'refund', 'message', 'data', 'provider_transaction_id', 'charged']
     */
    public function retrieveBvnInstant(string $phone, string $name, string $slipType = 'none'): array
    {
        $url = $this->resolveBvnRetrievalInstantEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'status' => 'error',
                'bvn' => null,
                'refund' => false,
                'provider_transaction_id' => null,
                'charged' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'phone' => trim($phone),
            'name' => trim($name),
        ];
        if ($slipType !== '' && $slipType !== 'none') {
            $payload['slip_type'] = $slipType;
        }

        // The vendor's own example allows 90s: the answer is normally
        // back in 2-3 seconds, but a premature client timeout would
        // leave the charge state unknown, so never go below that.
        $timeout = max(90, (int) ($this->provider?->timeout_seconds ?: 0));

        try {
            $res = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('DataVerify Instant BVN Retrieval network error', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 'error',
                'bvn' => null,
                'refund' => false,
                'provider_transaction_id' => null,
                'charged' => null,
                'message' => 'Network error connecting to DataVerify BVN Retrieval service: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!is_array($json)) {
            Log::warning('DataVerify Instant BVN Retrieval invalid response', [
                'status' => $res->status(),
                'url' => $url,
                'body' => $res->body(),
            ]);

            return [
                'ok' => false,
                'status' => 'error',
                'bvn' => null,
                'refund' => false,
                'provider_transaction_id' => null,
                'charged' => null,
                'message' => 'Invalid response from DataVerify BVN Retrieval service.',
                'data' => [],
            ];
        }

        return $this->normalizeInstantBvnResponse($json, $res->status());
    }

    /**
     * Status check for an Instant BVN Retrieval that came back
     * "pending" (free; same response shape as the retrieve call).
     * Transient failures degrade to "pending" so pollers keep the
     * request alive instead of resolving it on a network blip,
     * mirroring checkBvnRetrievalStatus().
     */
    public function checkBvnRetrievalInstantStatus(string $transactionId, string $slipType = 'none'): array
    {
        $url = $this->resolveBvnRetrievalInstantStatusEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'status' => 'error',
                'bvn' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'transaction_id' => trim($transactionId),
        ];
        if ($slipType !== '' && $slipType !== 'none') {
            $payload['slip_type'] = $slipType;
        }

        $timeout = (int) ($this->provider?->timeout_seconds ?: 60);

        try {
            $res = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('DataVerify Instant BVN Retrieval status check network error', [
                'url' => $url,
                'tx_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 'pending',
                'bvn' => null,
                'message' => 'Unable to reach provider to check status: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!is_array($json)) {
            return [
                'ok' => false,
                'status' => 'pending',
                'bvn' => null,
                'message' => 'Invalid response from provider',
                'data' => [],
            ];
        }

        $normalized = $this->normalizeInstantBvnResponse($json, $res->status());

        // A hard error on a status check is not a resolution: keep
        // the request pending so a later poll can settle it.
        if ($normalized['status'] === 'error') {
            $normalized['status'] = 'pending';
            $normalized['ok'] = false;
        }

        return $normalized;
    }

    /**
     * Map an Instant BVN Retrieval response (retrieve or status
     * call — same shape) onto the normalized array the rest of the
     * platform already consumes.
     */
    private function normalizeInstantBvnResponse(array $json, int $httpStatus): array
    {
        $transactionId = isset($json['transaction_id']) ? (string) $json['transaction_id'] : null;
        $requestStatus = strtolower((string) ($json['request_status'] ?? ''));
        $message = (string) ($json['message'] ?? $json['detail'] ?? '');
        $userData = is_array($json['user_data'] ?? null) ? $json['user_data'] : [];
        $bvn = isset($userData['bvn']) ? trim((string) $userData['bvn']) : '';
        $charged = array_key_exists('charged', $json) ? (bool) $json['charged'] : null;

        $base = [
            'bvn' => null,
            'refund' => false,
            'provider_transaction_id' => $transactionId,
            'charged' => $charged,
            'message' => $message,
            'data' => !empty($userData) ? $userData : $json,
        ];

        if ($requestStatus === 'completed' && strlen($bvn) === 11) {
            return array_merge($base, [
                'ok' => true,
                'status' => 'completed',
                'bvn' => $bvn,
                'message' => $message ?: 'BVN retrieved successfully.',
            ]);
        }

        if ($requestStatus === 'failed' || ($json['refunded'] ?? false) === true) {
            return array_merge($base, [
                'ok' => false,
                'status' => 'not_found',
                'refund' => true,
                'message' => $message ?: 'No BVN is linked to this phone number and name.',
            ]);
        }

        // 409 = the same phone is already being searched on this key
        // (already_open): not charged again, and the in-flight
        // transaction id is returned so the request can be polled.
        if ($requestStatus === 'pending' || $httpStatus === 409) {
            return array_merge($base, [
                'ok' => true,
                'status' => 'pending',
                'message' => $message ?: 'BVN retrieval is currently in progress.',
            ]);
        }

        if ($httpStatus >= 400) {
            Log::warning('DataVerify Instant BVN Retrieval HTTP failed', [
                'status' => $httpStatus,
                'body' => $json,
            ]);

            return array_merge($base, [
                'ok' => false,
                'status' => 'error',
                'message' => $message ?: 'DataVerify BVN Retrieval failed with HTTP status ' . $httpStatus,
            ]);
        }

        return array_merge($base, [
            'ok' => true,
            'status' => 'pending',
            'message' => $message ?: 'BVN retrieval is currently in progress.',
        ]);
    }

    public function resolveBvnRetrievalInstantEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_bvn_retrieval_instant')
            ?? $this->apiCenterEndpointValue('dataverify_endpoint_bvn_retrieval_instant')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/bvn_retrieval_instant.php';
    }

    public function resolveBvnRetrievalInstantStatusEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_bvn_retrieval_instant_status')
            ?? $this->apiCenterEndpointValue('dataverify_endpoint_bvn_retrieval_instant_status')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/bvn_retrieval_instant_status.php';
    }

    /**
     * Read an endpoint override from the api_centers table when the
     * column exists. The instant-retrieval override columns are not
     * part of the original api_centers schema, so querying them
     * unconditionally would throw; SystemSetting is the primary
     * override route for these endpoints.
     */
    private function apiCenterEndpointValue(string $column): ?string
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('api_centers', $column)) {
                return null;
            }

            $value = ApiCenter::query()->value($column);

            return $value !== null ? (string) $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function resolveBvnRetrievalEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_bvn_retrieval')
            ?? ApiCenter::query()->value('dataverify_endpoint_bvn_retrieval')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/bvn_retrieval.php';
    }

    public function resolveBvnRetrievalStatusEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_bvn_retrieval_status')
            ?? ApiCenter::query()->value('dataverify_endpoint_bvn_retrieval_status')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/bvn_retrieval_status.php';
    }

    /**
     * Submit a Personalization request to DataVerify
     *
     * @param string $trackingId Alphanumeric NIMC tracking ID (max 20 characters)
     * @return array{ok: bool, tracking_id: string, transaction_id: ?string, price: ?float, message: string, data: array, status: string}
     */
    public function submitPersonalization(string $trackingId): array
    {
        $url = $this->resolvePersonalizationEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'tracking_id' => trim($trackingId),
        ];

        try {
            $res = Http::timeout((int) ($this->provider?->timeout_seconds ?: 60))
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => 'Connection to DataVerify failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'DataVerify personalization submission failed.') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $isAccepted = ($json['accepted'] ?? false) === true
            || ($json['status'] ?? false) === true
            || strtolower((string) ($json['status'] ?? '')) === 'success'
            || strtolower((string) ($json['request_status'] ?? '')) === 'pending';

        if (!$isAccepted) {
            $msg = (string) ($json['message'] ?? $json['detail'] ?? 'DataVerify personalization request rejected.');
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => $msg,
                'data' => $json,
            ];
        }

        $txId = (string) ($json['transaction_id'] ?? $json['data']['transaction_id'] ?? '');

        return [
            'ok' => true,
            'status' => 'pending',
            'tracking_id' => $trackingId,
            'transaction_id' => $txId ?: null,
            'price' => isset($json['price']) ? (float) $json['price'] : null,
            'category' => (string) ($json['category'] ?? 'to_get_slip'),
            'message' => (string) ($json['message'] ?? 'Personalization request submitted successfully to DataVerify.'),
            'data' => $json,
        ];
    }

    /**
     * Poll / check status of a Personalization request on DataVerify
     *
     * @param string $trackingId Alphanumeric NIMC tracking ID
     * @param string|null $transactionId Optional transaction ID from submission
     * @return array{ok: bool, status: string, tracking_id: string, transaction_id: ?string, nin: ?string, user_data: ?array, pdf_base64: ?string, message: string, data: array}
     */
    public function checkPersonalizationStatus(string $trackingId, ?string $transactionId = null): array
    {
        $url = $this->resolvePersonalizationStatusEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => $transactionId,
                'nin' => null,
                'user_data' => null,
                'pdf_base64' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'tracking_id' => trim($trackingId),
        ];
        if (!empty($transactionId)) {
            $payload['transaction_id'] = trim($transactionId);
        }

        try {
            $res = Http::timeout((int) ($this->provider?->timeout_seconds ?: 60))
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => $transactionId,
                'nin' => null,
                'user_data' => null,
                'pdf_base64' => null,
                'message' => 'Connection to DataVerify failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'DataVerify status check failed.') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'status' => 'failed',
                'tracking_id' => $trackingId,
                'transaction_id' => $transactionId,
                'nin' => null,
                'user_data' => null,
                'pdf_base64' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $rawReqStatus = strtolower(trim((string) (
            $json['request_status']
            ?? $json['data']['request_status']
            ?? $json['status']
            ?? $json['data']['status']
            ?? 'pending'
        )));

        $hasNin = !empty($json['nin']) || !empty($json['data']['nin']) || !empty($json['user_data']['nin']);
        $hasPdf = !empty($json['pdf_base64']) || !empty($json['data']['pdf_base64']) || !empty($json['user_data']['pdf_base64']);

        $isCompleted = in_array($rawReqStatus, ['completed', 'complete', 'successful', 'success', 'done', 'approved'], true) || ($hasNin && $hasPdf);
        $isFailed = in_array($rawReqStatus, ['failed', 'fail', 'rejected', 'error', 'record_not_found', 'not_found'], true);

        $status = $isCompleted ? 'successful' : ($isFailed ? 'failed' : 'pending');

        $resolvedNin = $json['nin'] ?? $json['data']['nin'] ?? ($json['user_data']['nin'] ?? null);
        $userData = $json['user_data'] ?? $json['data']['user_data'] ?? ($json['data'] ?? null);
        $pdfBase64 = $json['pdf_base64'] ?? $json['data']['pdf_base64'] ?? ($json['user_data']['pdf_base64'] ?? null);

        return [
            'ok' => true,
            'status' => $status,
            'tracking_id' => $trackingId,
            'transaction_id' => (string) ($json['transaction_id'] ?? $transactionId),
            'nin' => $resolvedNin ? (string) $resolvedNin : null,
            'user_data' => is_array($userData) ? $userData : null,
            'pdf_base64' => is_string($pdfBase64) ? $pdfBase64 : null,
            'message' => (string) ($json['message'] ?? ($isCompleted ? 'Personalization completed.' : 'Personalization in progress.')),
            'data' => $json,
        ];
    }

    /**
     * Submit an IPE Clearance request to DataVerify
     *
     * @param string $trackingId Alphanumeric NIMC tracking ID (max 20 characters)
     * @return array{ok: bool, tracking_id: string, transaction_id: ?string, price: ?float, message: string, data: array}
     */
    public function submitIpeClearance(string $trackingId): array
    {
        $url = $this->resolveIpeEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'trackingID' => trim($trackingId),
            'tracking_id' => trim($trackingId),
        ];

        try {
            $res = Http::timeout((int) ($this->provider?->timeout_seconds ?: 60))
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => 'Connection to DataVerify failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'DataVerify IPE submission failed.') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $statusVal = strtolower((string) ($json['status'] ?? $json['data']['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? $json['data']['response_code'] ?? '');
        $isExplicitFailure = in_array($statusVal, ['failed', 'error', 'false', 'rejected'], true)
            || ($json['status'] ?? null) === false
            || ($json['success'] ?? null) === false;

        $looksSuccessful = !$isExplicitFailure && (
            in_array($statusVal, ['success', 'successful', 'true', 'pending', 'processing', 'ok', 'queued', 'completed', 'waiting_for_review'], true)
            || ($json['status'] ?? null) === true
            || ($json['success'] ?? null) === true
            || in_array($responseCode, ['00', '0', '01'], true)
            || !empty($json['transaction_id'])
            || !empty($json['data']['transaction_id'])
            || !empty($json['reference'])
        );

        if (!$looksSuccessful) {
            $msg = (string) ($json['message'] ?? $json['detail'] ?? 'DataVerify IPE submission failed.');
            return [
                'ok' => false,
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => $msg,
                'data' => $json,
            ];
        }

        $txId = $json['transaction_id'] 
            ?? $json['data']['transaction_id'] 
            ?? $json['reference'] 
            ?? $json['data']['reference'] 
            ?? $json['id'] 
            ?? $json['data']['id'] 
            ?? null;

        return [
            'ok' => true,
            'tracking_id' => (string) ($json['trackingID'] ?? $json['tracking_id'] ?? $trackingId),
            'transaction_id' => $txId ? (string) $txId : null,
            'price' => isset($json['price']) ? (float) $json['price'] : (isset($json['data']['price']) ? (float) $json['data']['price'] : null),
            'message' => (string) ($json['message'] ?? 'IPE Clearance request submitted successfully.'),
            'data' => $json,
        ];
    }

    /**
     * Check status of an IPE Clearance request on DataVerify
     *
     * @param string $trackingId
     * @param ?string $transactionId
     * @return array{ok: bool, request_status: string, status: string, tracking_id: string, new_tracking_id: ?string, new_nin: ?string, message: string, data: array}
     */
    public function checkIpeClearanceStatus(string $trackingId, ?string $transactionId = null): array
    {
        $url = $this->resolveIpeStatusEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'request_status' => 'error',
                'status' => 'pending',
                'tracking_id' => $trackingId,
                'new_tracking_id' => null,
                'new_nin' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'trackingID' => trim($trackingId),
            'tracking_id' => trim($trackingId),
        ];
        if (!empty($transactionId)) {
            $payload['transaction_id'] = trim($transactionId);
            $payload['reference'] = trim($transactionId);
        }

        try {
            $res = Http::timeout((int) ($this->provider?->timeout_seconds ?: 45))
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'request_status' => 'error',
                'status' => 'pending',
                'tracking_id' => $trackingId,
                'new_tracking_id' => null,
                'new_nin' => null,
                'message' => 'Connection to DataVerify failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? 'Status check failed') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'request_status' => 'error',
                'status' => 'pending',
                'tracking_id' => $trackingId,
                'new_tracking_id' => null,
                'new_nin' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $rawReqStatus = strtolower((string) (
            $json['request_status'] 
            ?? $json['status'] 
            ?? $json['data']['request_status'] 
            ?? $json['data']['status'] 
            ?? ''
        ));
        $newTid = \App\Models\VerificationResult::extractNewTrackingId($json, $trackingId);
        $newNin = $json['newNIN'] ?? $json['new_nin'] ?? $json['data']['newNIN'] ?? $json['data']['new_nin'] ?? null;

        $normalizedStatus = 'waiting_for_review';
        if (in_array($rawReqStatus, ['completed', 'successful', 'success', 'cleared', 'resolved', '1', 'true'], true) || ($json['status'] ?? null) === true || !empty($newTid) || !empty($newNin)) {
            $normalizedStatus = 'successful';
        } elseif (in_array($rawReqStatus, ['failed', 'rejected', 'error', '0', 'false'], true) || ($json['status'] ?? null) === false) {
            $normalizedStatus = 'failed';
        }

        return [
            'ok' => true,
            'request_status' => $rawReqStatus,
            'status' => $normalizedStatus,
            'tracking_id' => (string) ($json['trackingID'] ?? $json['tracking_id'] ?? $trackingId),
            'new_tracking_id' => $newTid ? (string) $newTid : null,
            'new_nin' => $newNin ? (string) $newNin : null,
            'message' => (string) ($json['message'] ?? ($normalizedStatus === 'successful' ? 'Clearance completed successfully.' : 'Status retrieved')),
            'data' => $json,
        ];
    }

    /**
     * Submit NIN Validation request to DataVerify
     *
     * @param string $nin 11-digit National Identity Number
     * @param string $validationType e.g. no_record_found, sim_validation, bank_validation, modification_validation, photographic_error
     * @return array{ok: bool, nin: string, transaction_id: ?string, request_status: string, price: ?float, message: string, data: array}
     */
    public function submitNinValidation(string $nin, string $validationType = 'no_record_found'): array
    {
        $url = $this->resolveNinValidationEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'nin' => $nin,
                'transaction_id' => null,
                'request_status' => 'error',
                'price' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'nin' => trim($nin),
            'number' => trim($nin),
            'validation_type' => $validationType,
        ];

        try {
            $res = Http::timeout((int) ($this->provider?->timeout_seconds ?: 60))
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'nin' => $nin,
                'transaction_id' => null,
                'request_status' => 'error',
                'price' => null,
                'message' => 'Connection to DataVerify failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'DataVerify validation submission failed.') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'nin' => $nin,
                'transaction_id' => null,
                'request_status' => 'error',
                'price' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $statusVal = strtolower((string) ($json['status'] ?? $json['data']['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? $json['data']['response_code'] ?? '');
        $isExplicitFailure = in_array($statusVal, ['failed', 'error', 'false', 'rejected'], true)
            || ($json['status'] ?? null) === false
            || ($json['success'] ?? null) === false;

        $looksSuccessful = !$isExplicitFailure && (
            in_array($statusVal, ['success', 'successful', 'true', 'pending', 'processing', 'ok', 'queued', 'validated', 'completed'], true)
            || ($json['status'] ?? null) === true
            || ($json['success'] ?? null) === true
            || in_array($responseCode, ['00', '0', '01'], true)
            || !empty($json['transaction_id'])
            || !empty($json['data']['transaction_id'])
            || !empty($json['reference'])
        );

        if (!$looksSuccessful) {
            $msg = (string) ($json['message'] ?? $json['detail'] ?? 'DataVerify validation submission failed.');
            return [
                'ok' => false,
                'nin' => $nin,
                'transaction_id' => null,
                'request_status' => 'error',
                'price' => null,
                'message' => $msg,
                'data' => $json,
            ];
        }

        $txId = $json['transaction_id'] 
            ?? $json['data']['transaction_id'] 
            ?? $json['reference'] 
            ?? $json['data']['reference'] 
            ?? $json['id'] 
            ?? $json['data']['id'] 
            ?? null;

        return [
            'ok' => true,
            'nin' => (string) ($json['nin'] ?? $nin),
            'transaction_id' => $txId ? (string) $txId : null,
            'request_status' => (string) ($json['request_status'] ?? $statusVal ?: 'pending'),
            'price' => isset($json['price']) ? (float) $json['price'] : (isset($json['data']['price']) ? (float) $json['data']['price'] : null),
            'message' => (string) ($json['message'] ?? 'NIN submitted for validation successfully.'),
            'data' => $json,
        ];
    }

    /**
     * Check status of a NIN Validation request on DataVerify
     *
     * @param string $nin
     * @param ?string $transactionId
     * @return array{ok: bool, request_status: string, status: string, nin: string, response: ?string, error_detail: ?string, message: string, data: array}
     */
    public function checkNinValidationStatus(string $nin, ?string $transactionId = null): array
    {
        $url = $this->resolveNinValidationStatusEndpoint();
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'request_status' => 'error',
                'status' => 'pending',
                'nin' => $nin,
                'response' => null,
                'error_detail' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'nin' => trim($nin),
            'number' => trim($nin),
        ];
        if (!empty($transactionId)) {
            $payload['transaction_id'] = trim($transactionId);
            $payload['reference'] = trim($transactionId);
        }

        try {
            $res = Http::timeout((int) ($this->provider?->timeout_seconds ?: 45))
                ->acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'request_status' => 'error',
                'status' => 'pending',
                'nin' => $nin,
                'response' => null,
                'error_detail' => null,
                'message' => 'Connection to DataVerify failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? 'Validation status check failed') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'request_status' => 'error',
                'status' => 'pending',
                'nin' => $nin,
                'response' => null,
                'error_detail' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $rawReqStatus = strtolower((string) (
            $json['request_status'] 
            ?? $json['status'] 
            ?? $json['data']['request_status'] 
            ?? $json['data']['status'] 
            ?? ''
        ));
        $normalizedStatus = 'waiting_for_review';
        if (in_array($rawReqStatus, ['validated', 'successful', 'success', 'completed', 'cleared', 'valid', '1', 'true'], true) || ($json['status'] ?? null) === true) {
            $normalizedStatus = 'successful';
        } elseif (in_array($rawReqStatus, ['failed', 'rejected', 'error', 'invalid', '0', 'false'], true) || ($json['status'] ?? null) === false) {
            $normalizedStatus = 'failed';
        }

        return [
            'ok' => ($json['status'] ?? false) === true || $normalizedStatus === 'successful',
            'request_status' => $rawReqStatus ?: 'pending',
            'status' => $normalizedStatus,
            'nin' => (string) ($json['nin'] ?? $nin),
            'response' => $json['response'] ?? null,
            'error_detail' => $json['error_detail'] ?? null,
            'message' => (string) ($json['response'] ?? $json['error_detail'] ?? $json['message'] ?? 'Status retrieved'),
            'data' => $json,
        ];
    }

    public function resolveIpeEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_ipe')
            ?? ApiCenter::query()->first()?->getAttribute('dataverify_endpoint_ipe')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/ipe.php';
    }

    public function resolveIpeStatusEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_ipe_status')
            ?? ApiCenter::query()->first()?->getAttribute('dataverify_endpoint_ipe_status')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/ipe_status.php';
    }

    public function resolveNinValidationEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_validation')
            ?? ApiCenter::query()->first()?->getAttribute('dataverify_endpoint_validation')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/validation.php';
    }

    public function resolveNinValidationStatusEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_validation_status')
            ?? ApiCenter::query()->first()?->getAttribute('dataverify_endpoint_validation_status')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/validation_status.php';
    }

    public function resolvePersonalizationEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_personalization')
            ?? ApiCenter::query()->first()?->getAttribute('dataverify_endpoint_personalization')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/personalization.php';
    }

    public function resolvePersonalizationStatusEndpoint(): string
    {
        $configured = trim((string) (
            \App\Models\SystemSetting::get('dataverify_endpoint_personalization_status')
            ?? ApiCenter::query()->first()?->getAttribute('dataverify_endpoint_personalization_status')
            ?? ''
        ));

        if ($configured !== '') {
            return self::normalizeDomain($configured);
        }

        return 'https://dataverify.org/api/developers/personalization_status.php';
    }

    /**
     * Check wallet balance on DataVerify (free inquiry)
     *
     * @return array{ok: bool, balance: ?float, message: string, data: array}
     */
    public function checkBalance(): array
    {
        $url = 'https://dataverify.org/api/developers/balance.php';
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'balance' => null,
                'message' => 'DataVerify API key is missing.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $timeout = (int) ($this->provider?->timeout_seconds ?: 30);
        $res = null;

        try {
            // Note: DataVerify strictly rejects api_key in query string ("Do not send the API key in the query string.
            // Use the Authorization: Bearer header, the X-API-Key header, or a JSON body.")
            // 1. Try GET with headers only (no query string)
            $res = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders($headers)
                ->get($url);

            // 2. If GET returns 405 (Method Not Allowed) or fails, try POST with JSON body
            if (!$res->successful() || $res->status() === 405) {
                $postRes = Http::timeout($timeout)
                    ->acceptJson()
                    ->asJson()
                    ->withHeaders($headers)
                    ->post($url, [
                        'api_key' => $apiKey,
                    ]);

                if ($postRes->successful() || $res->status() === 405) {
                    $res = $postRes;
                }
            }
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'balance' => null,
                'message' => 'Failed to reach DataVerify balance endpoint: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res ? $res->json() : null;
        if (!$res || !$res->successful() || !is_array($json)) {
            $errMsg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'Failed to check balance') : ($res ? ('HTTP ' . $res->status() . ' - Invalid response from DataVerify') : 'No response from DataVerify');
            return [
                'ok' => false,
                'balance' => null,
                'message' => is_string($errMsg) ? $errMsg : json_encode($errMsg),
                'data' => is_array($json) ? $json : [],
            ];
        }

        $rawBalance = $json['balance']
            ?? $json['data']['balance']
            ?? $json['data']['wallet_balance']
            ?? $json['wallet_balance']
            ?? $json['wallet']
            ?? $json['data']['wallet']
            ?? $json['user']['wallet_balance']
            ?? $json['data']['user']['wallet_balance']
            ?? null;

        $parsedBalance = null;
        if ($rawBalance !== null) {
            if (is_numeric($rawBalance)) {
                $parsedBalance = (float) $rawBalance;
            } elseif (is_string($rawBalance)) {
                $cleaned = preg_replace('/[^0-9.]/', '', str_replace(',', '', $rawBalance));
                if (is_numeric($cleaned)) {
                    $parsedBalance = (float) $cleaned;
                }
            }
        }

        $statusVal = strtolower((string) ($json['status'] ?? ''));
        $responseCode = (string) ($json['response_code'] ?? '');
        $isSuccess = $statusVal === 'success' || $statusVal === 'true' || $responseCode === '00' || $responseCode === '0' || $parsedBalance !== null;

        if (!$isSuccess && $parsedBalance === null) {
            return [
                'ok' => false,
                'balance' => null,
                'message' => (string) ($json['message'] ?? 'DataVerify returned unsuccessful status.'),
                'data' => $json,
            ];
        }

        return [
            'ok' => true,
            'balance' => $parsedBalance,
            'message' => (string) ($json['message'] ?? 'Balance fetched successfully.'),
            'data' => $json,
        ];
    }

    private function resolvePath(string $mode, ?string $requestedType): string
    {
        $pathMap = [
            'nin' => 'nin_premium',
            'phone' => 'nin_premium_phone',
            'demographic' => 'nin_premium_demo.php',
            'tracking' => 'fetch_by_tid',
            'tid' => 'fetch_by_tid',
        ];
        $path = $pathMap[$mode] ?? 'nin_premium';

        $typeKey = trim((string) $requestedType);
        if ($typeKey === '') {
            return $path;
        }

        $type = $this->provider?->verificationTypes()->where('type_key', $typeKey)->first();
        $suffix = trim((string) data_get($type, 'meta.path_suffix', ''));
        if ($suffix !== '') {
            return $this->normalizePhpPathSuffix($suffix);
        }

        return $path;
    }

    /**
     * Prefer the selected provider's credential, while retaining compatibility
     * with installations that still store DataVerify credentials in api_centers.
     */
    private function apiKey(): string
    {
        $apiKey = trim((string) ($this->provider?->api_key ?? ''));
        if ($apiKey !== '') {
            return $apiKey;
        }

        $customKey = trim((string) (CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->value('api_key') ?? ''));
        if ($customKey !== '') {
            return $customKey;
        }

        $apiCenterKey = trim((string) (ApiCenter::query()->value('dataverify_api_key') ?? ''));
        if ($apiCenterKey !== '') {
            return $apiCenterKey;
        }

        return trim((string) (env('DATAVERIFY_API_KEY') ?: \App\Models\SystemSetting::get('dataverify_api_key', '')));
    }

    private function isTerminalProviderError(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'insufficient balance')
            || str_contains($message, 'insufficient fund')
            || str_contains($message, 'invalid api key')
            || str_contains($message, 'ip address blocked')
            || str_contains($message, 'invalid nin')
            || str_contains($message, 'nin not found')
            || str_contains($message, 'record not found')
            || str_contains($message, 'no record found')
            || str_contains($message, 'record does not exist')
            || str_contains($message, 'identity not found')
            || str_contains($message, 'invalid bvn')
            || str_contains($message, 'bvn not found')
            || str_contains($message, 'invalid phone')
            || str_contains($message, 'does not match');
    }

    private function resolveBvnPath(?string $requestedType): string
    {
        $path = 'bvn_premium.php';

        $typeKey = trim((string) $requestedType);
        if ($typeKey === '') {
            return $path;
        }

        $type = $this->provider?->verificationTypes()->where('type_key', $typeKey)->first();
        $suffix = trim((string) data_get($type, 'meta.path_suffix', ''));
        if ($suffix !== '') {
            return $this->normalizeBvnPathSuffix($suffix);
        }

        return $path;
    }

    private function resolveEndpoint(string $configured, string $path): string
    {
        $configured = self::normalizeDomain(trim($configured));
        $suffix = ltrim($path, '/');
        if (str_starts_with(strtolower($suffix), 'nin_slips/')) {
            $suffix = substr($suffix, strlen('nin_slips/'));
        }

        if ($configured === '') {
            return 'https://dataverify.org/developers/nin_slips/' . $suffix;
        }

        $configuredHost = strtolower((string) parse_url($configured, PHP_URL_HOST));
        if (in_array($configuredHost, ['api.dataverify.org', 'dataverify.org', 'api.dataverify.com.ng', 'api.dataverify.ng', 'dataverify.com.ng', 'dataverify.ng'], true)) {
            if ($configured === 'https://dataverify.org' || $configured === 'https://dataverify.org/nin' || str_ends_with($configured, '/nin')) {
                return 'https://dataverify.org/developers/nin_slips/' . $suffix;
            }
        }

        $trimmed = rtrim($configured, '/');
        $lowerTrimmed = strtolower($trimmed);
        if (str_ends_with(strtolower($trimmed), '.php')) {
            if (str_ends_with($lowerTrimmed, '/nin_api.php')) {
                $base = (string) preg_replace('#/nin_api\.php$#i', '', $trimmed);
                return rtrim($base, '/') . '/nin_slips/' . $suffix;
            }
            return preg_replace('#/[^/]+\.php$#i', '/' . $suffix, $trimmed) ?? ('https://dataverify.org/developers/nin_slips/' . $suffix);
        }

        $last = strtolower((string) basename($trimmed));
        $known = ['nin_premium', 'nin_premium_phone', 'nin_premium_demo', 'nin_by_phone', 'nin_api', 'nin'];
        if (in_array($last, $known, true)) {
            $base = (string) preg_replace('#/[^/]+$#', '', $trimmed);
            if ($last === 'nin_api') {
                if ($suffix === 'fetch_by_tid') {
                    return rtrim($trimmed, '/') . '/' . $suffix;
                }
                return rtrim($base, '/') . '/nin_slips/' . $suffix;
            }
            return rtrim($base, '/') . '/' . $suffix;
        }

        return $trimmed . '/' . $suffix;
    }

    private function normalizePhpPathSuffix(string $suffix): string
    {
        $normalized = ltrim(trim($suffix), '/');
        if ($normalized === '') {
            return 'nin_premium';
        }

        if (!str_ends_with(strtolower($normalized), '.php')) {
            $normalized .= '.php';
        }

        return $normalized;
    }

    private function normalizeBvnPathSuffix(string $suffix): string
    {
        $normalized = ltrim(trim($suffix), '/');
        if ($normalized === '') {
            return 'bvn_premium.php';
        }

        if (!str_ends_with(strtolower($normalized), '.php') && !str_contains(basename($normalized), '.')) {
            $normalized .= '.php';
        }

        return $normalized;
    }

    private function resolveBvnEndpoint(string $configured, string $path): string
    {
        $configured = self::normalizeDomain(trim($configured));
        $suffix = ltrim($path, '/');

        if ($configured === '') {
            return 'https://dataverify.org/developers/bvn_slip/' . $suffix;
        }

        $trimmed = rtrim($configured, '/');
        if (str_ends_with(strtolower($trimmed), '.php')) {
            return preg_replace('#/[^/]+\.php$#i', '/' . $suffix, $trimmed) ?? ('https://dataverify.org/developers/bvn_slip/' . $suffix);
        }

        $last = strtolower((string) basename($trimmed));
        $known = ['bvn_premium', 'bvn_standard', 'bvn', 'bvn_slip', 'bvn_premium.php', 'bvn_standard.php'];
        if (in_array($last, $known, true)) {
            $base = (string) preg_replace('#/[^/]+$#', '', $trimmed);
            return rtrim($base, '/') . '/' . $suffix;
        }

        return $trimmed . '/' . $suffix;
    }

    private function formatDob(string $dob): string
    {
        $dob = trim($dob);
        if ($dob === '') {
            return $dob;
        }

        try {
            return \Carbon\Carbon::parse($dob)->format('d-m-Y');
        } catch (\Throwable $e) {
            return $dob;
        }
    }

    private function normalizeGender(string $gender): string
    {
        $value = strtolower(trim($gender));
        if ($value === 'male' || $value === 'm') {
            return 'm';
        }
        if ($value === 'female' || $value === 'f') {
            return 'f';
        }

        return $value;
    }
}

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
            return ['ok' => false, 'message' => 'Selected mode is not supported.', 'data' => []];
        }

        $configuredEndpoint = (string) $this->provider->endpoint;
        $path = $this->resolvePath($mode, $requestedType);
        $url = $this->resolveEndpoint($configuredEndpoint, $path);

        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return ['ok' => false, 'message' => 'Verification service is not configured.', 'data' => []];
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
        $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
            ->acceptJson()
            ->asJson()
            ->withHeaders($headers)
            ->post($url, $payload);
        $json = $res->json();

        if (!$res->successful()) {
            $message = (is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null)
                ?: 'Verification failed.';

            Log::warning('DataVerify NIN call failed', [
                'provider_id' => $this->provider->id,
                'status' => $res->status(),
                'mode' => $mode,
                'url' => $url,
                'body' => $res->body(),
            ]);

            $classification = $this->classify($message, $res->status(), is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null);
            return [
                'ok' => false,
                'message' => $classification['message'],
                'data' => is_array($json) ? $json : [],
                'terminal' => $classification['terminal'],
                'technical' => $classification['technical'],
                'http_status' => $res->status(),
                'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null,
            ];
        }

        if (!is_array($json)) {
            return ['ok' => false, 'message' => 'The verification service returned an invalid response.', 'data' => [], 'technical' => true, 'http_status' => $res->status()];
        }

        $statusVal = strtolower(is_string($json['status'] ?? null) ? $json['status'] : '');
        $responseCode = (string) ($json['response_code'] ?? '');
        $looksSuccessful = $statusVal === 'success' || $statusVal === 'true' || $responseCode === '00' || $responseCode === '0';
        if (!$looksSuccessful) {
            $classification = $this->classify($json['message'] ?? $json['error'] ?? null, $res->status(), $json['response_code'] ?? $json['code'] ?? null);

            return [
                'ok' => false,
                'message' => $classification['message'] !== '' ? $classification['message'] : 'Verification was not successful.',
                'data' => $json,
                'terminal' => $classification['terminal'],
                'technical' => $classification['technical'],
                'http_status' => $res->status(),
                'response_code' => $json['response_code'] ?? $json['code'] ?? null,
            ];
        }

        $data = is_array($json['data'] ?? null) ? $json['data'] : (is_array($json['user_data'] ?? null) ? $json['user_data'] : $json);
        $expectedNin = $mode === 'nin' ? (string) ($input['number'] ?? '') : null;
        if (!\App\Services\Verification\EvidenceGate::identityEvidence($data, $expectedNin)) {
            return [
                'ok' => false,
                'message' => 'Identity record not found for the details provided.',
                'data' => $json,
                'terminal' => true,
            ];
        }

        return [
            'ok' => true,
            'message' => (string) ($json['message'] ?? 'Verification successful'),
            'data' => $data,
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
            return ['ok' => false, 'message' => 'Verification service is not configured.', 'data' => []];
        }

        $headers = is_array($this->provider->headers) ? $this->provider->headers : [];
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $payload = [
            'api_key' => $apiKey,
            'bvn' => trim($bvn),
        ];

        $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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

            $classification = $this->classify(is_array($json) ? ($json['message'] ?? $json['detail'] ?? $json['error'] ?? null) : null, $res->status(), is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null);
            return [
                'ok' => false,
                'message' => $classification['message'] !== '' ? $classification['message'] : 'BVN verification failed.',
                'data' => is_array($json) ? $json : [],
                'terminal' => $classification['terminal'],
                'technical' => $classification['technical'],
                'http_status' => $res->status(),
                'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null,
            ];
        }

        if (!is_array($json)) {
            return ['ok' => false, 'message' => 'The verification service returned an invalid response.', 'data' => [], 'technical' => true, 'http_status' => $res->status()];
        }

        $statusVal = strtolower(is_string($json['status'] ?? null) ? $json['status'] : '');
        $responseCode = (string) ($json['response_code'] ?? '');
        $looksSuccessful = $statusVal === 'success' || $responseCode === '00';
        if (!$looksSuccessful) {
            $classification = $this->classify($json['message'] ?? $json['error'] ?? null, $res->status(), $json['response_code'] ?? $json['code'] ?? null);
            return [
                'ok' => false,
                'message' => $classification['message'] !== '' ? $classification['message'] : 'BVN verification was not successful.',
                'data' => $json,
                'terminal' => $classification['terminal'],
                'technical' => $classification['technical'],
                'http_status' => $res->status(),
                'response_code' => $json['response_code'] ?? $json['code'] ?? null,
            ];
        }

        $data = is_array($json['user_data'] ?? null) ? $json['user_data'] : $json;
        if (!\App\Services\Verification\EvidenceGate::bvnEvidence($data, $bvn)) {
            return [
                'ok' => false,
                'message' => 'BVN record not found for the details provided.',
                'data' => $json,
                'terminal' => true,
                'technical' => false,
            ];
        }

        return [
            'ok' => true,
            'message' => (string) ($json['message'] ?? 'BVN verified'),
            'data' => $data,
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
                'message' => 'Verification service is not configured.',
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

        $timeout = min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15)));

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
                'message' => 'Network error connecting to the BVN retrieval service: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();

        if (!$res->successful()) {
            $message = (is_array($json) ? ($json['message'] ?? $json['detail'] ?? null) : null)
                ?: 'BVN retrieval submission failed with HTTP status ' . $res->status();

            Log::warning('DataVerify BVN retrieval submission HTTP failed', [
                'status' => $res->status(),
                'url' => $url,
                'body' => $res->body(),
            ]);

            $classification = $this->classify($message, $res->status(), is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null);
            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => $classification['message'],
                'data' => is_array($json) ? $json : [],
                'terminal' => $classification['terminal'],
                'technical' => $classification['technical'],
                'http_status' => $res->status(),
                'response_code' => is_array($json) ? ($json['response_code'] ?? $json['code'] ?? null) : null,
            ];
        }

        if (!is_array($json)) {
            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => 'The verification service returned an invalid response.',
                'data' => [],
            ];
        }

        $looksSuccessful = \App\Services\Verification\EvidenceGate::submitAccepted($json);

        if (!$looksSuccessful) {
            $classification = $this->classify($json['message'] ?? $json['error'] ?? null, $res->status(), $json['response_code'] ?? $json['code'] ?? null);

            return [
                'ok' => false,
                'provider_transaction_id' => null,
                'message' => $classification['message'] !== '' ? $classification['message'] : 'BVN retrieval submission failed.',
                'data' => $json,
                'terminal' => $classification['terminal'],
                'technical' => $classification['technical'],
                'http_status' => $res->status(),
                'response_code' => $json['response_code'] ?? $json['code'] ?? null,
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
                'message' => 'Verification service is not configured.',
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

        $timeout = min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15)));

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

        // Completed only with a real retrieved BVN: 11 digits.
        // A success word alone, or any 11-character string, is not
        // evidence and stays pending.
        $bvnDigits = preg_replace('/\D/', '', (string) $retrievedBvn);
        if (strlen($bvnDigits) === 11
            && !in_array($statusVal, ['failed', 'declined', 'rejected', 'not_found', 'not found', 'unresolved'], true)) {
            $retrievedBvn = $bvnDigits;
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
                'message' => 'Verification service is not configured.',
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
            $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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
                'message' => 'Connection to the verification service failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'Personalization submission failed.') : ('HTTP ' . $res->status());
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

        // Acceptance must be pollable by tracking ID and must not
        // carry an explicit failure. A bare status:true with a
        // failed request_status is a rejection, not acceptance.
        $reqStatus = strtolower(trim((string) ($json['request_status'] ?? $json['data']['request_status'] ?? '')));
        $isAccepted = !in_array($reqStatus, \App\Services\Verification\EvidenceGate::FAILURE_WORDS, true)
            && (($json['accepted'] ?? false) === true
                || in_array($reqStatus, \App\Services\Verification\EvidenceGate::PENDING_WORDS, true)
                || !empty($json['transaction_id'])
                || !empty($json['data']['transaction_id']));

        if (!$isAccepted) {
            $msg = (string) ($json['message'] ?? $json['detail'] ?? 'Personalization request rejected.');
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
            'message' => (string) ($json['message'] ?? 'Personalization request submitted successfully.'),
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
                'message' => 'Verification service is not configured.',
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
            $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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
                'message' => 'Connection to the verification service failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'Status check failed.') : ('HTTP ' . $res->status());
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

        // Personalisation keeps the same tracking ID and returns a
        // printable NIN slip (owner ruling 2026-12-10). Done only
        // on terminal success plus slip evidence; the
        // new-tracking-ID rule applies to IPE clearance only.
        $newTid = \App\Models\VerificationResult::extractNewTrackingId($json, $trackingId);
        $classification = \App\Services\Verification\EvidenceGate::classifyPersonalization($json);
        $isFailed = $classification === 'failed';
        $isCompleted = $classification === 'successful';
        if (!$isCompleted && !$isFailed
            && in_array($rawReqStatus, ['completed', 'complete', 'successful', 'success', 'done', 'approved'], true)) {
            Log::warning('Provider claims personalization completed but returned no slip evidence; keeping pending', [
                'tracking_id' => $trackingId,
                'request_status' => $rawReqStatus,
            ]);
        }

        $status = $isCompleted ? 'successful' : ($isFailed ? 'failed' : 'pending');

        $resolvedNin = $json['nin'] ?? $json['data']['nin'] ?? ($json['user_data']['nin'] ?? null);
        $userData = $json['user_data'] ?? $json['data']['user_data'] ?? ($json['data'] ?? null);
        $pdfBase64 = $json['pdf_base64'] ?? $json['data']['pdf_base64'] ?? ($json['user_data']['pdf_base64'] ?? null);

        return [
            'ok' => true,
            'status' => $status,
            'tracking_id' => $trackingId,
            'new_tracking_id' => $newTid ? (string) $newTid : null,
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
                'message' => 'Verification service is not configured.',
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
            $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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
                'message' => 'Connection to the verification service failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'IPE submission failed.') : ('HTTP ' . $res->status());
            return [
                'ok' => false,
                'tracking_id' => $trackingId,
                'transaction_id' => null,
                'price' => null,
                'message' => (string) $msg,
                'data' => is_array($json) ? $json : [],
            ];
        }

        $looksSuccessful = \App\Services\Verification\EvidenceGate::submitAccepted($json);

        if (!$looksSuccessful) {
            $msg = (string) ($json['message'] ?? $json['detail'] ?? 'IPE submission failed.');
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
                'message' => 'Verification service is not configured.',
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
            $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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
                'message' => 'Connection to the verification service failed: ' . $e->getMessage(),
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

        // A clearance is only done when a NEW tracking ID (or new
        // NIN) has been issued. The provider's top-level status:true
        // merely means the API call succeeded; its request_status
        // carries the real state (e.g. "pending"). Treating
        // status:true as cleared marked still-pending clearances
        // successful with the original tracking ID echoed back
        // (production case 2026-12-10, CLR-0FA45A74).
        $normalizedStatus = 'waiting_for_review';
        if (!empty($newTid) || !empty($newNin)) {
            $normalizedStatus = 'successful';
        } elseif (in_array($rawReqStatus, ['failed', 'rejected'], true)) {
            $normalizedStatus = 'failed';
        } elseif (in_array($rawReqStatus, ['completed', 'successful', 'success', 'cleared', 'resolved'], true)) {
            \Illuminate\Support\Facades\Log::warning('Provider claims IPE clearance completed but issued no new tracking ID; keeping under review', [
                'tracking_id' => $trackingId,
                'request_status' => $rawReqStatus,
            ]);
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
                'message' => 'Verification service is not configured.',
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
            $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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
                'message' => 'Connection to the verification service failed: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res->json();
        if (!$res->successful() || !is_array($json)) {
            $msg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'Validation submission failed.') : ('HTTP ' . $res->status());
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

        $looksSuccessful = \App\Services\Verification\EvidenceGate::submitAccepted($json);

        if (!$looksSuccessful) {
            $msg = (string) ($json['message'] ?? $json['detail'] ?? 'Validation submission failed.');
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
            'request_status' => (string) ($json['request_status'] ?? 'pending'),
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
                'message' => 'Verification service is not configured.',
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
            $res = Http::connectTimeout(5)->timeout(min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15))))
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
                'message' => 'Connection to the verification service failed: ' . $e->getMessage(),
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

        // Twin of the fixed clearance bug: status:true / '1' /
        // 'true' is transport noise. Only a terminal
        // request_status finishes a validation; pending vetoes
        // every bare success flag.
        $rawReqStatus = strtolower(trim((string) (
            $json['request_status']
            ?? $json['data']['request_status']
            ?? ''
        )));
        $classified = \App\Services\Verification\EvidenceGate::classifyJob($json);
        $normalizedStatus = $classified === 'successful' ? 'successful'
            : ($classified === 'failed' ? 'failed' : 'waiting_for_review');

        return [
            'ok' => $normalizedStatus !== 'waiting_for_review' || $rawReqStatus !== '',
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
                'message' => 'Verification service is not configured.',
                'data' => [],
            ];
        }

        $headers = is_array($this->provider?->headers) ? $this->provider->headers : [];
        $headers['Authorization'] = 'Bearer ' . $apiKey;
        $headers['X-API-Key'] = $apiKey;
        $headers['api-key'] = $apiKey;
        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';

        $timeout = min(15, max(5, (int) ($this->provider->timeout_seconds ?? 15)));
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
                'message' => 'Failed to reach the verification balance endpoint: ' . $e->getMessage(),
                'data' => [],
            ];
        }

        $json = $res ? $res->json() : null;
        if (!$res || !$res->successful() || !is_array($json)) {
            $errMsg = is_array($json) ? ($json['message'] ?? $json['detail'] ?? 'Failed to check balance') : ($res ? ('HTTP ' . $res->status() . ' - Invalid response from the verification service') : 'No response from the verification service');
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
                'message' => (string) ($json['message'] ?? 'The verification service returned an unsuccessful status.'),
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

    /**
     * Classify a provider failure through the one shared
     * classifier (P2-21). A dry wallet, a bad key or a blocked IP
     * is technical and failover may continue; only an identity
     * result is terminal. The message is extracted first, so a
     * nested-array message can never TypeError here.
     *
     * @return array{message: string, terminal: bool, technical: bool, bucket: string}
     */
    private function classify(mixed $rawMessage, ?int $httpStatus = null, mixed $providerCode = null): array
    {
        $switcher = app(\App\Services\Verification\SmartSwitcherService::class);
        $message = $switcher->extractProviderMessage($rawMessage, '');
        $classification = \App\Services\Verification\SmartSwitcherService::classifyProviderError(
            $message,
            $httpStatus,
            $providerCode
        );

        return [
            'message' => $message,
            'terminal' => $classification['terminal'],
            'technical' => $classification['technical'],
            'bucket' => $classification['bucket'],
        ];
    }

    private function resolveBvnPath(?string $requestedType): string
    {
        // Premium data is served only on an explicit premium request. An
        // absent or unrecognised type falls back to the basic endpoint,
        // never the premium one, so a basic payment cannot buy premium data.
        $typeKey = strtolower(trim((string) $requestedType));
        if (!in_array($typeKey, ['basic', 'premium'], true)) {
            return 'bvn_standard.php';
        }

        $type = $this->provider?->verificationTypes()
            ->where('status', true)
            ->where('type_key', $typeKey)
            ->first();
        $suffix = trim((string) data_get($type, 'meta.path_suffix', ''));
        if ($suffix !== '') {
            $path = $this->normalizeBvnPathSuffix($suffix);
            // A basic request must never be routed to the premium endpoint,
            // even if the configured suffix points there.
            if ($typeKey === 'basic' && strtolower(basename($path)) === 'bvn_premium.php') {
                return 'bvn_standard.php';
            }

            return $path;
        }

        return $typeKey === 'premium' ? 'bvn_premium.php' : 'bvn_standard.php';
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
            return 'bvn_standard.php';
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

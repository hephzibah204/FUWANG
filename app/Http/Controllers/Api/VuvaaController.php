<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomApi;
use App\Models\VerificationResult;
use App\Services\PaidActionService;
use App\Services\VerificationResultService;
use App\Services\Vuvaa\VuvaaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Developer API endpoints backed by the upstream identity provider.
 *
 * The provider login, wallet and transaction history endpoints are not
 * exposed here: they would hand customers our own provider credential and
 * provider balance. Every endpoint that returns a verification result is
 * charged to the API token owner's wallet through PaidActionService, which
 * refunds automatically when the provider call fails.
 */
class VuvaaController extends Controller
{
    public function createUser(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
            'firstname' => ['required', 'string'],
            'lastname' => ['required', 'string'],
            'username' => ['required', 'string'],
            'dob' => ['required', 'string'],
            'gender' => ['required', 'string'],
            'address' => ['required', 'string'],
            'state' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'account_level' => ['required', 'string'],
            'enterprise_id' => ['required', 'string'],
            'ip_addresses' => ['required', 'array'],
            'ip_addresses.*' => ['string'],
            'ip_val_flag' => ['required', 'integer', 'in:0,1'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
        ]);

        $provider = $this->pickProvider($request);
        if (! $provider) {
            return $this->unavailable();
        }

        return $this->charged($request, 'API: Verification Account Creation', 'ACCTAPI', function () use ($request, $payload, $provider) {
            $result = (new VuvaaClient($provider))->createUser($this->withoutKeys($payload, ['api_provider_id']));

            $this->store($request, 'vuvaa_create_user', (string) $payload['username'], $provider->name, $result['data'] ?? $result, $result['ok'] ? 'success' : 'failed');

            if (! $result['ok']) {
                Log::warning('Developer API account creation failed', ['message' => $result['message'] ?? 'Unknown']);
                throw new \RuntimeException('Account creation failed. Please check the details and try again.');
            }

            return ['status' => true, 'message' => 'OK', 'data' => $this->scrub($result['data'] ?? null)];
        });
    }

    public function verifyNin(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'nin' => ['required', 'string'],
            'reference_id' => ['nullable', 'string', 'max:120'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
        ]);

        return $this->chargedVerification(
            $request,
            'API: NIN Verification',
            'vuvaa_verify_nin',
            (string) $payload['nin'],
            $payload['reference_id'] ?? null,
            fn (VuvaaClient $client) => $client->verifyNin((string) $payload['nin'], $payload['reference_id'] ?? null),
        );
    }

    public function inPersonVerification(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'nin' => ['required', 'string'],
            'image' => ['required', 'string'],
            'reference_id' => ['nullable', 'string', 'max:120'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
        ]);

        return $this->chargedVerification(
            $request,
            'API: In-Person Verification',
            'vuvaa_in_person',
            (string) $payload['nin'],
            $payload['reference_id'] ?? null,
            fn (VuvaaClient $client) => $client->verifyInPerson((string) $payload['nin'], (string) $payload['image'], $payload['reference_id'] ?? null),
        );
    }

    public function shareCode(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'share_code' => ['required', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:120'],
            'reference_id' => ['nullable', 'string', 'max:120'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
        ]);

        return $this->chargedVerification(
            $request,
            'API: Share Code Verification',
            'vuvaa_share_code',
            (string) $payload['share_code'],
            $payload['reference_id'] ?? null,
            fn (VuvaaClient $client) => $client->verifyShareCode((string) $payload['share_code'], $payload['reference_id'] ?? null, $payload['reason'] ?? null),
        );
    }

    /**
     * Fetch a previous verification again. Free, like the web requery,
     * because the original verification was already paid for. Only records
     * owned by the API token's user can be requeried. Any other reference
     * is answered as not found, with no data.
     */
    public function requery(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'reference_id' => ['required', 'string', 'max:120'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
        ]);

        $referenceId = (string) $payload['reference_id'];

        if (! $this->ownsReference($request, $referenceId)) {
            return response()->json(['status' => false, 'message' => 'No record found for that reference.'], 404);
        }

        $provider = $this->pickProvider($request);
        if (! $provider) {
            return $this->unavailable();
        }

        $result = (new VuvaaClient($provider))->requery($referenceId);

        if (! $result['ok']) {
            Log::warning('Developer API requery failed', ['message' => $result['message'] ?? 'Unknown']);
            return response()->json(['status' => false, 'message' => 'Requery failed. Please try again shortly.'], 502);
        }

        return response()->json(['status' => true, 'message' => 'OK', 'data' => $this->scrub($result['data'] ?? null)]);
    }

    /**
     * Reason codes a caller may pass to share code verification.
     * Reference data only, so it is not charged and not stored as a
     * verification record.
     */
    public function reasons(Request $request): JsonResponse
    {
        $request->validate([
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
        ]);

        $provider = $this->pickProvider($request);
        if (! $provider) {
            return $this->unavailable();
        }

        $result = (new VuvaaClient($provider))->getReasons();

        if (! $result['ok']) {
            Log::warning('Developer API reasons request failed', ['message' => $result['message'] ?? 'Unknown']);
            return response()->json(['status' => false, 'message' => 'Request failed. Please try again shortly.'], 502);
        }

        return response()->json(['status' => true, 'message' => 'OK', 'data' => $this->scrub($result['data'] ?? null)]);
    }

    /**
     * Run a result-returning verification through PaidActionService at the
     * server-side developer API NIN price. The wallet is debited first and
     * refunded automatically if the provider call fails, so a customer is
     * never charged for a result they did not get, and never gets a result
     * they did not pay for.
     */
    private function chargedVerification(Request $request, string $orderType, string $serviceType, string $identifier, ?string $clientReferenceId, callable $call): JsonResponse
    {
        $provider = $this->pickProvider($request);
        if (! $provider) {
            return $this->unavailable();
        }

        return $this->charged($request, $orderType, 'NINAPI', function () use ($request, $provider, $serviceType, $identifier, $clientReferenceId, $call) {
            $result = $call(new VuvaaClient($provider));

            $storedData = $result['data'] ?? $result;
            if ($clientReferenceId !== null && $clientReferenceId !== '' && is_array($storedData) && ! isset($storedData['reference_id'])) {
                // Keep the caller's reference on the record so a later
                // requery can prove this record belongs to them.
                $storedData['reference_id'] = $clientReferenceId;
            }

            $saved = $this->store($request, $serviceType, $identifier, $provider->name, $storedData, $result['ok'] ? 'success' : 'failed');

            if (! $result['ok']) {
                Log::warning('Developer API verification failed', [
                    'service_type' => $serviceType,
                    'message' => $result['message'] ?? 'Unknown',
                ]);
                throw new \RuntimeException('Verification failed. Please check the details and try again.');
            }

            return [
                'status' => true,
                'message' => 'OK',
                'result_id' => $saved?->id,
                'reference_id' => $saved?->reference_id,
                'slip_url' => $saved ? URL::temporarySignedRoute(
                    'services.nin.slip',
                    now()->addDays(7),
                    ['id' => $saved->id, 'type' => 'premium_slip']
                ) : null,
                'data' => $this->scrub($result['data'] ?? null),
            ];
        });
    }

    private function charged(Request $request, string $orderType, string $txIdPrefix, callable $action): JsonResponse
    {
        $user = $request->user();
        $price = (float) $user->getDeveloperApiPrice('developer_api_nin_price', 100.0);

        $paid = app(PaidActionService::class)->run($user, $price, $orderType, $txIdPrefix, $action);

        if (! $paid['ok']) {
            // No transaction id means the debit itself was refused, for
            // example insufficient balance, and the action never ran.
            $code = isset($paid['txId']) ? 502 : 402;
            return response()->json(['status' => false, 'message' => $paid['message'] ?? 'Request failed.'], $code);
        }

        return response()->json($paid['result']);
    }

    /**
     * A reference belongs to the caller only if one of their own
     * verification records carries it, either as the record reference or
     * as the reference stored with the provider response.
     */
    private function ownsReference(Request $request, string $referenceId): bool
    {
        $escaped = addcslashes($referenceId, '%_\\');

        return VerificationResult::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('service_type', ['vuvaa_verify_nin', 'vuvaa_in_person', 'vuvaa_share_code'])
            ->where(function ($query) use ($referenceId, $escaped) {
                $query->where('reference_id', $referenceId)
                    ->orWhere('response_data', 'like', '%"reference_id":"' . $escaped . '"%')
                    ->orWhere('response_data', 'like', '%"reference_id": "' . $escaped . '"%');
            })
            ->exists();
    }

    /**
     * Strip provider internals (balances, units, tokens) from anything
     * returned to a customer.
     */
    private function scrub(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $blocked = ['wallet_units', 'validation_units', 'wallet_balance', 'balance', 'access_token', 'accessToken'];
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, $blocked, true)) {
                continue;
            }
            $clean[$key] = $this->scrub($value);
        }

        return $clean;
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'], 503);
    }

    private function pickProvider(Request $request): ?CustomApi
    {
        if ($request->filled('api_provider_id')) {
            $p = CustomApi::find($request->integer('api_provider_id'));
            if ($p && $p->status && VuvaaClient::isLiveConfigured($p)) {
                return $p;
            }
            return null;
        }

        return CustomApi::query()
            ->where('status', true)
            ->where(function ($q) {
                $q->where('provider_identifier', 'like', '%vuvaa%')
                    ->orWhere('endpoint', 'like', '%vuvaa.com%');
            })
            ->orderByRaw("CASE WHEN service_type = 'nin_verification' THEN 0 WHEN service_type = 'nin_face_verification' THEN 1 ELSE 2 END")
            ->orderBy('priority', 'asc')
            ->get()
            ->first(fn (CustomApi $candidate) => VuvaaClient::isLiveConfigured($candidate));
    }

    private function store(Request $request, string $serviceType, string $identifier, string $providerName, mixed $data, string $status): ?VerificationResult
    {
        return app(VerificationResultService::class)->create(
            $request->user(),
            $serviceType,
            $identifier,
            $providerName,
            $data,
            $status,
            'REF'
        );
    }

    private function withoutKeys(array $data, array $keys): array
    {
        foreach ($keys as $k) {
            unset($data[$k]);
        }
        return $data;
    }
}

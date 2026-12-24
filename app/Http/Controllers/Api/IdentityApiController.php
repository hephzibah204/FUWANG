<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VerificationResult;
use App\Services\PaidActionService;
use App\Services\Speedmap\SpeedmapClient;
use App\Services\StackApi\StackApiClient;
use App\Services\Verification\SmartSwitcherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Developer API identity services beyond NIN/BVN: CAC, TIN, driver's
 * licence, voter's card, phone lookup, share code and selfie NIN.
 * Same wallet rules as the rest of the developer API: debit first,
 * exact-once refund on failure, provider names never returned.
 */
class IdentityApiController extends Controller
{
    public function cac(Request $request)
    {
        $request->validate(['rc_number' => ['required', 'string', 'max:32']]);

        return $this->runSpeedmap($request, 'business', 'cac_verification',
            strtoupper(trim((string) $request->rc_number)),
            'developer_api_cac_price', 400.0, 'CAC', 'Business verified.');
    }

    public function tin(Request $request)
    {
        $request->validate(['number' => ['required', 'string', 'max:32']]);
        $number = trim((string) $request->number);

        if (! StackApiClient::isConfigured()) {
            return $this->unavailable('TIN verification');
        }

        $user = $request->user();
        $price = (float) $user->getDeveloperApiPrice('developer_api_tin_price', 200.0);

        $paid = app(PaidActionService::class)->run($user, $price, 'API: TIN Verification', 'TINAPI',
            function () use ($user, $number, $request) {
                $res = (new StackApiClient())->verifyTin($number);
                if (empty($res['ok'])) {
                    throw new \RuntimeException($this->safeMessage($res['message'] ?? null));
                }
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                $vr = VerificationResult::create(array_merge([
                    'user_id' => $user->id,
                    'service_type' => 'tin_verification',
                    'identifier' => $number,
                    'provider_name' => 'stackapi',
                    'status' => 'successful',
                    'reference_id' => 'VRF-' . strtoupper(bin2hex(random_bytes(8))),
                    'response_data' => $data,
                ], \App\Services\DeveloperApi\DeveloperApiGuard::attestationColumns($request)));

                return [
                    'status' => true,
                    'message' => 'TIN verified.',
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $vr->reference_id,
                    'data' => $this->sanitize($data),
                ];
            });

        return $this->respond($paid);
    }

    public function driversLicence(Request $request)
    {
        $request->validate(['license_number' => ['required', 'string', 'max:64']]);

        return $this->runSpeedmap($request, 'drivers-licence', 'drivers_license_verification',
            strtoupper(trim((string) $request->license_number)),
            'developer_api_drivers_license_price', 350.0, 'Licence', 'Licence verified.');
    }

    public function votersCard(Request $request)
    {
        $request->validate(['vin' => ['required', 'string', 'max:64']]);

        return $this->runSpeedmap($request, 'voters-card', 'voters_card_verification',
            strtoupper(trim((string) $request->vin)),
            'developer_api_voters_card_price', 250.0, 'Voters', 'Voter card verified.');
    }

    public function phone(Request $request)
    {
        $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $digits = preg_replace('/\D+/', '', (string) $request->phone);
        if (str_starts_with($digits, '234')) {
            $digits = '0' . substr($digits, 3);
        }
        if (! preg_match('/^0\d{10}$/', $digits)) {
            return response()->json(['status' => false, 'message' => 'Phone number must be a valid Nigerian number.'], 422);
        }
        $request->merge(['phone' => $digits]);

        return $this->runSpeedmap($request, 'phone', 'phone_verification', $digits,
            'developer_api_phone_price', 100.0, 'Phone', 'Phone verified.');
    }

    public function shareCode(Request $request)
    {
        $request->validate(['share_code' => ['required', 'string', 'size:6']]);
        $code = strtoupper(trim((string) $request->share_code));
        $request->merge(['share_code' => $code]);

        return $this->runSpeedmap($request, 'share-code', 'nin_verification', $code,
            'developer_api_share_code_price', 80.0, 'ShareCode', 'NIN verified.', premiumSlip: true);
    }

    public function selfie(Request $request)
    {
        $request->validate([
            'nin' => ['required', 'string'],
            'selfie' => ['required', 'string'],
        ]);
        $nin = preg_replace('/\D+/', '', (string) $request->nin);
        if (! preg_match('/^\d{11}$/', $nin)) {
            return response()->json(['status' => false, 'message' => 'NIN must be exactly 11 digits.'], 422);
        }

        if (! SpeedmapClient::isConfigured()) {
            return $this->unavailable('Selfie verification');
        }

        $user = $request->user();
        $price = (float) $user->getDeveloperApiPrice('developer_api_selfie_price', 150.0);

        $paid = app(PaidActionService::class)->run($user, $price, 'API: Selfie NIN Verification', 'SELFAPI',
            function () use ($user, $nin, $request) {
                $res = (new SpeedmapClient())->verifySelfie($nin, (string) $request->selfie, \App\Services\DeveloperApi\DeveloperApiGuard::attestation($request));
                if (empty($res['ok'])) {
                    throw new \RuntimeException($this->safeMessage($res['message'] ?? null));
                }
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                $vr = VerificationResult::create(array_merge([
                    'user_id' => $user->id,
                    'service_type' => 'nin_verification',
                    'identifier' => $nin,
                    'provider_name' => 'speedmap',
                    'status' => 'successful',
                    'reference_id' => 'VRF-' . strtoupper(bin2hex(random_bytes(8))),
                    'response_data' => $data,
                ], \App\Services\DeveloperApi\DeveloperApiGuard::attestationColumns($request)));

                return [
                    'status' => true,
                    'message' => 'NIN verified.',
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $vr->reference_id,
                    'slip_url' => $this->safeSlipUrl($vr->id),
                    'data' => $this->sanitize($data),
                ];
            });

        return $this->respond($paid);
    }

    private function runSpeedmap(Request $request, string $slug, string $serviceType, string $identifier,
        string $priceKey, float $defaultPrice, string $label, string $successMessage, bool $premiumSlip = false)
    {
        if (! SpeedmapClient::isConfigured()) {
            return $this->unavailable($label . ' verification');
        }

        $user = $request->user();
        $price = (float) $user->getDeveloperApiPrice($priceKey, $defaultPrice);
        $input = $request->only(['rc_number', 'license_number', 'vin', 'phone', 'share_code']);

        $paid = app(PaidActionService::class)->run($user, $price, 'API: ' . $label . ' Verification', 'IDVAPI',
            function () use ($user, $slug, $serviceType, $identifier, $input, $successMessage, $premiumSlip, $request) {
                $res = (new SpeedmapClient())->verifyService($slug, $input, \App\Services\DeveloperApi\DeveloperApiGuard::attestation($request));
                if (empty($res['ok'])) {
                    Log::warning('API identity verification failed.', ['service' => $slug, 'error' => $res['message'] ?? null]);
                    throw new \RuntimeException($this->safeMessage($res['message'] ?? null));
                }
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                $vr = VerificationResult::create(array_merge([
                    'user_id' => $user->id,
                    'service_type' => $serviceType,
                    'identifier' => $identifier,
                    'provider_name' => 'speedmap',
                    'status' => 'successful',
                    'reference_id' => 'VRF-' . strtoupper(bin2hex(random_bytes(8))),
                    'response_data' => array_merge($data, ['summary' => $res['summary'] ?? []]),
                ], \App\Services\DeveloperApi\DeveloperApiGuard::attestationColumns($request)));

                $out = [
                    'status' => true,
                    'message' => $successMessage,
                    'id' => $vr->public_id, 'result_id' => $vr->id,
                    'reference_id' => $vr->reference_id,
                    'data' => $this->sanitize($data),
                ];
                if ($premiumSlip) {
                    $out['slip_url'] = $this->safeSlipUrl($vr->id);
                }

                return $out;
            });

        return $this->respond($paid);
    }

    private function respond(array $paid)
    {
        if (! $paid['ok']) {
            $code = !empty($paid['spend_cap']) ? 429 : ((!empty($paid['conflict']) || !empty($paid['pending'])) ? 409 : (isset($paid['txId']) ? 502 : 402));

            return response()->json(array_filter(['status' => false, 'message' => $paid['message'], 'error' => $paid['error'] ?? null, 'daily_spend_cap_kobo' => $paid['daily_spend_cap_kobo'] ?? null, 'spent_today_kobo' => $paid['spent_today_kobo'] ?? null], fn ($v) => $v !== null), $code);
        }

        return response()->json($paid['result']);
    }

    private function unavailable(string $label)
    {
        return response()->json([
            'status' => false,
            'message' => $label . ' is temporarily unavailable. Please try again shortly.',
        ], 503);
    }

    private function safeMessage(mixed $raw): string
    {
        $switcher = app(SmartSwitcherService::class);

        return $switcher->customerSafeMessage($switcher->extractProviderMessage($raw, 'Verification failed. Please try again shortly.'));
    }

    /** Provider internals never leave the API. */
    private function sanitize(array $data): array
    {
        $drop = ['provider_name', 'provider', 'provider_identifier', 'provider_id', 'endpoint',
            'api_key', 'balance', 'wallet_balance', 'provider_balance', 'cost', 'provider_cost',
            'unit_cost', 'amount_paid', 'raw', 'raw_response', 'api_response', '_billing_amount_kobo', 'billing'];

        $clean = [];
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $drop, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->sanitize($value) : $value;
        }

        return $clean;
    }

    /** Slip link is decoration on a delivered result: generating
     *  it must never throw into the refund path after the provider
     *  succeeded and the result record exists. */
    private function safeSlipUrl(int $id): ?string
    {
        try {
            return \Illuminate\Support\Facades\URL::temporarySignedRoute('services.nin.slip', now()->addDays(7), ['id' => $id, 'type' => 'premium_slip']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Slip URL generation non-fatal failure', ['error' => $e->getMessage()]);
            return null;
        }
    }
}

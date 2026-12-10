<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CustomApi;
use App\Models\InsurancePolicy;
use App\Services\WalletService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InsuranceController extends Controller
{
    /**
     * A provider counts as wired only with an active record and a
     * real, non-sandbox endpoint. Anything else is not for sale
     * (P1-29, D14).
     */
    private function activeProvider(?int $providerId = null): ?CustomApi
    {
        $query = CustomApi::where('service_type', 'insurance_motor')->where('status', true);
        $provider = $providerId ? $query->where('id', $providerId)->first() : $query->first();

        if (!$provider || !$this->isRealEndpoint((string) $provider->endpoint)) {
            return null;
        }

        return $provider;
    }

    private function isRealEndpoint(string $endpoint): bool
    {
        $endpoint = trim($endpoint);
        if ($endpoint === '') {
            return false;
        }
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        if ($host === '' || str_contains($host, 'sandbox') || str_contains($host, 'test') || str_contains($host, 'localhost')) {
            return false;
        }
        return str_starts_with($endpoint, 'https://');
    }

    private function unavailable()
    {
        return response()->json([
            'status' => false,
            'message' => 'Motor insurance is not available right now. You have not been charged. Please try again later.',
        ]);
    }

    public function motorIndex()
    {
        $insuranceProviders = CustomApi::where('service_type', 'insurance_motor')
                                ->where('status', true)
                                ->get()
                                ->filter(fn ($p) => $this->isRealEndpoint((string) $p->endpoint))
                                ->values();
        $insuranceAvailable = $insuranceProviders->isNotEmpty();

        return view('services.insurance.motor', compact('insuranceProviders', 'insuranceAvailable'));
    }

    /**
     * Fetch motor options (colours, brands, and so on) from the
     * configured provider. No hardcoded sandbox endpoint.
     */
    public function getMotorOptions(Request $request)
    {
        $type = $request->query('type');
        $id = $request->query('id');

        $provider = $this->activeProvider();
        if (!$provider) {
            return $this->unavailable();
        }

        // Provider endpoint is the pay URL, for example
        // https://example.com/api/pay. Options live under its base.
        $base = preg_replace('#/pay/?$#', '', rtrim((string) $provider->endpoint, '/'));
        if ($type === 'variation') {
            $url = "{$base}/service-variations?serviceID=ui-insure";
        } elseif (in_array($type, ['model', 'lga'], true)) {
            $url = "{$base}/universal-insurance/options/{$type}/{$id}";
        } else {
            $url = "{$base}/universal-insurance/options/{$type}";
        }

        try {
            $response = Http::withHeaders($provider->headers ?? [])->timeout(30)->get($url);
            $body = $response->json();
            if ($response->successful() && is_array($body) && isset($body['content'])) {
                return response()->json(['status' => true, 'data' => $body['content']]);
            }
            return response()->json(['status' => false, 'message' => 'We could not load the insurance options right now. Please try again.']);
        } catch (\Throwable $e) {
            Log::error('Insurance options fetch failed', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => 'We could not load the insurance options right now. Please try again.']);
        }
    }

    /**
     * Purchase motor insurance. A success code alone is not cover
     * (P1-29): certificate or policy evidence must come back and be
     * saved before the customer is told they are insured.
     */
    public function buyMotorInsurance(Request $request)
    {
        $request->validate([
            'variation_code' => 'required',
            'amount' => 'required|numeric|min:1',
            'phone' => 'required|digits:11',
            'email' => 'required|email',
            'insured_name' => 'required|string',
            'plate_number' => 'required|string',
            'chasis_number' => 'required|string',
            'engine_capacity' => 'required',
            'vehicle_make' => 'required',
            'vehicle_model' => 'required',
            'vehicle_color' => 'required',
            'year_of_make' => 'required|digits:4',
            'state' => 'required',
            'lga' => 'required',
            'api_provider_id' => 'nullable|exists:custom_apis,id',
        ]);

        $provider = $this->activeProvider($request->filled('api_provider_id') ? (int) $request->api_provider_id : null);
        if (!$provider) {
            return $this->unavailable();
        }

        $user = Auth::user();
        $totalAmount = (float) $request->amount;

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, $totalAmount, 'Motor Insurance', 'INS');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        $requestId = now()->format('YmdHi') . bin2hex(random_bytes(3));

        try {
            $response = Http::withHeaders($provider->headers ?? [])
                ->timeout(60)
                ->post($provider->endpoint, [
                    'request_id' => $requestId,
                    'serviceID' => 'ui-insure',
                    'billersCode' => $request->plate_number,
                    'variation_code' => $request->variation_code,
                    'amount' => $request->amount,
                    'phone' => $request->phone,
                    'Insured_Name' => $request->insured_name,
                    'engine_capacity' => $request->engine_capacity,
                    'Chasis_Number' => $request->chasis_number,
                    'Plate_Number' => $request->plate_number,
                    'vehicle_make' => $request->vehicle_make,
                    'vehicle_color' => $request->vehicle_color,
                    'vehicle_model' => $request->vehicle_model,
                    'YearofMake' => $request->year_of_make,
                    'state' => $request->state,
                    'lga' => $request->lga,
                    'email' => $request->email,
                ]);

            $data = $response->json();
            $code = is_array($data) ? (string) ($data['code'] ?? '') : '';

            if (!$response->successful() || $code !== '000' || !is_array($data)) {
                throw new \RuntimeException('Insurance purchase was not confirmed. Code: ' . $code);
            }

            [$certUrl, $policyNumber] = $this->policyEvidence($data);
            if ($certUrl === null && $policyNumber === null) {
                // Code 000 with no certificate and no policy number
                // is not proof of cover. Fail and refund.
                throw new \RuntimeException('Insurance purchase returned no certificate or policy evidence.');
            }

            $policy = InsurancePolicy::create([
                'user_id' => $user->id,
                'reference' => $requestId,
                'plate_number' => $request->plate_number,
                'insured_name' => $request->insured_name,
                'variation_code' => (string) $request->variation_code,
                'amount' => $totalAmount,
                'certificate_url' => $certUrl,
                'policy_number' => $policyNumber,
                'status' => 'active',
                'provider_response' => $data,
            ]);

            $wallet->markTransactionSuccess($debit['txId']);

            return response()->json([
                'status' => true,
                'message' => 'Insurance purchased successfully!',
                'certUrl' => $policy->certificate_url,
                'policy_number' => $policy->policy_number,
                'reference' => $requestId,
            ]);
        } catch (\Throwable $e) {
            Log::error('Motor insurance purchase failed', [
                'reference' => $requestId,
                'error' => $e->getMessage(),
            ]);
            $refund = $wallet->failAndRefundDetailed($user, $totalAmount, 'Motor Insurance', $debit['txId']);
            return response()->json([
                'status' => false,
                'refunded' => $refund['ok'],
                'message' => 'We could not complete your insurance purchase.' . ($refund['ok'] ? ' Your wallet has been refunded.' : ' Your refund could not be completed automatically. Please contact support.'),
            ]);
        }
    }

    /**
     * Pull certificate URL and policy number from the places the
     * provider may put them. Empty strings count as missing.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function policyEvidence(array $data): array
    {
        $pick = function (array $keys) use ($data): ?string {
            foreach ($keys as $key) {
                $value = data_get($data, $key);
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
                if (is_numeric($value) && (string) $value !== '') {
                    return (string) $value;
                }
            }
            return null;
        };

        $certUrl = $pick([
            'certUrl', 'cert_url', 'certificate_url', 'certificateUrl',
            'content.certUrl', 'content.cert_url', 'content.certificate_url',
            'data.certUrl', 'data.certificate_url',
        ]);
        if ($certUrl !== null && !str_starts_with($certUrl, 'http://') && !str_starts_with($certUrl, 'https://')) {
            $certUrl = null;
        }

        $policyNumber = $pick([
            'policy_number', 'policyNumber', 'policy_no', 'policyNo',
            'content.policy_number', 'content.policyNumber', 'content.policy_no',
            'data.policy_number', 'data.policyNumber',
            'content.transactions.policy_number',
        ]);

        return [$certUrl, $policyNumber];
    }
}

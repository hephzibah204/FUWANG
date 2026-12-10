<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Models\AccountBalance;
use App\Models\ApiCenter;
use App\Models\BankDetail;
use App\Models\PaymentGateway;
use App\Services\VirtualAccounts\VirtualAccountService;
use App\Support\DbTable;
use App\Support\PaymentProviderCredentials;

class FundingController extends Controller
{
    /**
     * Get active payment gateways for the frontend.
     */
    public function getActiveGateways()
    {
        $hasTable = Schema::hasTable('payment_gateways') && DbTable::isBaseTable('payment_gateways');
        if ($hasTable && PaymentGateway::count() === 0) {
            try {
                (new \Database\Seeders\PaymentGatewaySeeder())->run();
            } catch (\Throwable $e) {
                Log::error('Failed to seed gateways: ' . $e->getMessage());
            }
        }

        $gateways = PaymentGateway::where('is_active', true)
            ->orderBy('priority', 'asc')
            ->get(['name', 'display_name', 'logo_url', 'is_active', 'config']);

        $apiCenter = ApiCenter::first();
        $flw = PaymentProviderCredentials::flutterwave($apiCenter);
        $mnf = PaymentProviderCredentials::monnify($apiCenter);
        $gateways->transform(function ($gateway) use ($apiCenter, $flw, $mnf) {
            $config = (array) ($gateway->config ?? []);
            $publicConfig = [];

            if ($gateway->name === 'paystack') {
                $publicConfig['public_key'] = PaymentProviderCredentials::paystack($apiCenter)['public_key'];
            } elseif ($gateway->name === 'flutterwave') {
                $publicConfig['public_key'] = $flw['public_key'] ?? $config['public_key'] ?? null;
            } elseif ($gateway->name === 'monnify') {
                $publicConfig['api_key'] = $mnf['api_key'] ?? $config['api_key'] ?? null;
                $publicConfig['contract_code'] = $mnf['contract_code'] ?? $config['contract_code'] ?? null;
            }

            $gateway->config = $publicConfig;

            $gwKey = strtolower((string) $gateway->name);
            $knownLogos = [
                'paystack' => '/images/gateways/paystack.svg',
                'flutterwave' => '/images/gateways/flutterwave.svg',
                'monnify' => '/images/gateways/monnify.svg',
                'payvessel' => '/images/gateways/payvessel.svg',
                'palmpay' => '/images/gateways/palmpay.svg',
            ];
            if (isset($knownLogos[$gwKey])) {
                $gateway->logo_url = asset($knownLogos[$gwKey]);
            } elseif (empty($gateway->logo_url)) {
                $gateway->logo_url = asset('images/gateways/' . $gwKey . '.svg');
            } else {
                $gateway->logo_url = asset(ltrim((string) $gateway->logo_url, '/'));
            }

            return $gateway;
        });

        return response()->json(['status' => true, 'gateways' => $gateways]);
    }

    public function validateProviderConfig(Request $request)
    {
        $name = $request->input('gateway');
        if ($name === 'wallet') {
            return response()->json(['status' => true, 'message' => 'Wallet balance is sufficient']);
        }
        
        $gateway = PaymentGateway::where('name', $name)->first();
        if (!$gateway) {
            return response()->json(['status' => false, 'message' => 'Provider not found']);
        }

        if (!$gateway->is_active) {
            return response()->json(['status' => false, 'message' => 'Selected provider is currently disabled']);
        }

        $apiCenter = ApiCenter::first();
        $isConfigured = false;

        if ($name === 'paystack') {
            $keys = PaymentProviderCredentials::paystack($apiCenter);
            $isConfigured = (bool) ($keys['public_key'] && $keys['secret_key']);
        } elseif ($name === 'flutterwave') {
            $flw = PaymentProviderCredentials::flutterwave($apiCenter);
            $isConfigured = (bool) ($flw['public_key'] && $flw['secret_key']);
        } elseif ($name === 'monnify') {
            $mnf = PaymentProviderCredentials::monnify($apiCenter);
            $isConfigured = (bool) ($mnf['api_key'] && $mnf['secret_key']);
        } elseif ($name === 'payvessel') {
            $isConfigured = (bool) ($apiCenter?->payvessel_api_key && $apiCenter?->payvessel_secret_key);
        } elseif ($name === 'paymentpoint') {
            $isConfigured = (bool) ($apiCenter?->paypoint_api_key && $apiCenter?->paypoint_secret_key);
        }

        if (!$isConfigured) {
            Log::warning("API keys missing for gateway: {$name}");
            return response()->json(['status' => false, 'message' => 'No API key set for selected provider']);
        }

        Log::info("API configuration validated for gateway: {$name}");
        return response()->json(['status' => true, 'message' => 'Configuration validated']);
    }

    /**
     * Show the bank details for manual funding.
     */
    public function bankDetails()
    {
        $details = DB::table('manual_funding')->first();
        return response()->json(['status' => true, 'details' => $details]);
    }

    public function fundPage()
    {
        return view('wallet.fund');
    }

    /**
     * User submits a manual funding request (proof of transfer).
     */
    public function submitRequest(Request $request)
    {
        $request->validate([
            'amount'    => 'required|numeric|min:100',
            'reference' => 'required|string|max:100',
        ]);

        $user = Auth::user();

        $userRef = trim((string) $request->reference);
        $safeRef = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $userRef));
        $safeRef = $safeRef ?: 'REF';
        $reference = 'MANUAL-' . substr($safeRef, 0, 24) . '-' . strtoupper(bin2hex(random_bytes(8)));

        DB::table('fundings')->insert([
            'email' => $user->email,
            'amount' => (float) $request->amount,
            'reference' => $reference,
            'description' => 'Manual Funding Request. User Ref: ' . $userRef,
            'funding_type' => 'Manual Funding Request',
            'fullname' => $user->fullname ?? $user->username,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (Schema::hasTable('funding_history') && DbTable::isBaseTable('funding_history')) {
            DB::table('funding_history')->insert([
                'funding_type' => 'Manual Funding Request',
                'amount' => $request->amount,
                'email' => $user->email,
                'fullname' => $user->fullname ?? $user->username,
                'date' => now(),
            ]);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Your funding request of ₦' . number_format($request->amount, 2)
                       . ' has been submitted. Reference: ' . $request->reference
                       . '. An admin will credit your wallet shortly.',
        ]);
    }

    public function reservePalmpay(Request $request)
    {
        $user = Auth::user();

        $number = $user->number ?? $request->input('number');
        if (!$number || !preg_match('/^\d{11}$/', (string) $number)) {
            return response()->json(['status' => false, 'message' => 'Update your profile phone number first.']);
        }

        $apiCenter = ApiCenter::first();

        $apiKey = $apiCenter->paypoint_api_key ?? null;
        $secretKey = $apiCenter->paypoint_secret_key ?? null;
        $businessId = $apiCenter->paypoint_businessid ?? null;
        $endpoint = $apiCenter->paypoint_endpoint ?? null;

        if ((!$apiKey || !$secretKey || !$businessId || !$endpoint) && Schema::hasTable('paypoint_details')) {
            $row = DB::table('paypoint_details')->first();
            if ($row) {
                $apiKey = $apiKey ?: ($row->paypoint_api_key ?? null);
                $secretKey = $secretKey ?: ($row->paypoint_secret_key ?? null);
                $businessId = $businessId ?: ($row->paypoint_businessid ?? null);
                $endpoint = $endpoint ?: ($row->paypoint_endpoint ?? null);
            }
        }

        if (!$apiKey || !$secretKey || !$businessId || !$endpoint) {
            return response()->json(['status' => false, 'message' => 'Bank transfer accounts are not available right now.']);
        }

        $payload = [
            'email' => $user->email,
            'name' => $user->fullname ?? $user->username ?? $user->email,
            'phoneNumber' => (string) $number,
            'bankCode' => ['20946'],
            'businessId' => (string) $businessId,
        ];

        try {
            $res = Http::withHeaders([
                'Authorization' => 'Bearer ' . $secretKey,
                'Content-Type' => 'application/json',
                'api-key' => $apiKey,
            ])->timeout(60)->post($endpoint, $payload);

            $data = $res->json();

            if (!$res->successful()) {
                Log::warning('PalmPay reserve account failed', [
                    'status' => $res->status(),
                    'body' => $res->body(),
                ]);
                return response()->json(['status' => false, 'message' => 'Your bank transfer account could not be created. Please try again later.']);
            }

            if (($data['status'] ?? null) !== 'success') {
                return response()->json(['status' => false, 'message' => 'Your bank transfer account could not be created. Please try again later.']);
            }

            $accountNumber = $data['bankAccounts'][0]['accountNumber'] ?? null;
            if (!$accountNumber || trim((string) $accountNumber) === '') {
                return response()->json(['status' => false, 'message' => 'Your bank transfer account is not ready yet. Please try again later.']);
            }
            $accountStatus = strtolower(trim((string) ($data['bankAccounts'][0]['accountStatus'] ?? $data['bankAccounts'][0]['status'] ?? '')));
            if ($accountStatus !== '' && !in_array($accountStatus, ['active', 'enabled', 'approved', 'live'], true)) {
                return response()->json([
                    'status' => false,
                    'pending' => true,
                    'message' => 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.',
                ]);
            }

            BankDetail::updateOrCreate(
                ['email' => $user->email],
                ['palmpay' => (string) $accountNumber]
            );

            return response()->json([
                'status' => true,
                'message' => 'Your bank transfer account is ready.',
                'accountNumber' => (string) $accountNumber,
            ]);
        } catch (\Throwable $e) {
            Log::error('PalmPay reserve account exception', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => 'Bank transfer accounts are not available right now.']);
        }
    }

    public function ensureAutoFundingAccounts(Request $request)
    {
        $user = Auth::user();

        $result = app(VirtualAccountService::class)->ensureAccounts($user, false);

        return response()->json($this->autoFundingResponse($result));
    }

    public function listVirtualAccounts(Request $request)
    {
        $user = Auth::user();
        $service = app(VirtualAccountService::class);
        $accounts = $service->presentAccounts($user);
        $pending = $service->hasPendingAccounts($user);

        return response()->json([
            // Success only when an account can receive transfers now.
            'status' => $accounts !== [],
            'pending' => $pending,
            'message' => $accounts !== []
                ? 'Your bank transfer accounts are ready.'
                : ($pending
                    ? 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'
                    : 'No bank transfer accounts are ready yet.'),
            'accounts' => $accounts,
        ]);
    }

    public function regenerateAutoFundingAccounts(Request $request)
    {
        $user = Auth::user();
        if (($user->role ?? 'user') !== 'admin') {
            return response()->json(['status' => false, 'message' => 'Forbidden'], 403);
        }

        $result = app(VirtualAccountService::class)->ensureAccounts($user, true);

        // A regenerated row that is still pending or blank is not success.
        return response()->json($this->autoFundingResponse($result));
    }

    private function autoFundingResponse(array $result): array
    {
        $accounts = $result['accounts'] ?? [];
        $pending = (bool) ($result['pending'] ?? false);
        $ready = ($result['status'] ?? false) && $accounts !== [];

        return [
            'status' => $ready,
            'pending' => $pending,
            'message' => $ready
                ? 'Your bank transfer accounts are ready.'
                : ($pending
                    ? 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'
                    : $this->autoFundingFailureMessage($result['providers'] ?? [])),
            'accounts' => $accounts,
        ];
    }

    /**
     * Plain customer reason when no usable account exists. Provider
     * names and setup details stay internal.
     */
    private function autoFundingFailureMessage(array $providers): string
    {
        $messages = [];
        foreach ($providers as $row) {
            if (!is_array($row) || ($row['ok'] ?? false)) {
                continue;
            }
            $msg = trim((string) ($row['message'] ?? ''));
            if ($msg !== '') {
                $messages[] = $msg;
            }
        }
        $messages = array_values(array_unique($messages));
        if ($messages === []) {
            return 'Bank transfer accounts are not ready yet. Please try again later or use another funding method.';
        }
        $text = implode(' ', $messages);
        foreach (['PayVessel', 'Payvessel', 'Monnify', 'Flutterwave', 'Paystack', 'PalmPay', 'Palmpay', 'PaymentPoint', 'Paymentpoint'] as $name) {
            $text = str_ireplace($name, 'bank transfer', $text);
        }
        return $text;
    }
}

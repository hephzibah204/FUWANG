<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\VtuTransaction;
use App\Services\EducationEpinConsolidationService;
use App\Services\EpinCatalogService;
use App\Services\VtuHubService;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class VTUController extends Controller
{
    protected $vtuHub;

    public function __construct(VtuHubService $vtuHub)
    {
        $this->vtuHub = $vtuHub;
    }

    /**
     * Return formatted HTML response (redirect with session flash message) for web requests,
     * or structured JSON for AJAX/API requests.
     */
    protected function respondWithVtuResult(Request $request, $result, ?string $fallbackRoute = null, int $statusHttp = 200)
    {
        if ($request->wantsJson() || $request->ajax()) {
            $code = !empty($result['pending']) ? 202 : ((is_array($result) && !empty($result['status'])) ? $statusHttp : ($statusHttp >= 400 ? $statusHttp : 422));
            return response()->json($result, $code);
        }

        $status = is_array($result) && !empty($result['status']);
        $message = is_array($result) 
            ? (string) ($result['message'] ?? ($status ? 'Transaction completed successfully!' : 'Transaction could not be completed.')) 
            : (string) $result;

        $redirect = $fallbackRoute ? redirect()->route($fallbackRoute) : back();

        return $redirect
            ->with(!empty($result['pending']) ? 'info' : ($status ? 'success' : 'error'), $message)
            ->with('vtu_result', is_array($result) ? $result : ['status' => $status, 'message' => $message])
            ->withInput();
    }

    public function hubIndex()
    {
        $user = Auth::user();
        if ($user) {
            $user->load('balance');
        }

        $walletBalance = (float) (($user?->balance?->user_balance) ?? 0);

        $base = VtuTransaction::query();
        if ($user) {
            $base->where('user_id', $user->id);
        } else {
            $base->whereRaw('1 = 0');
        }

        $monthStart = now()->startOfMonth();
        $monthEnd = now()->endOfMonth();

        $monthSpend = (float) (clone $base)
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->where('direction', 'debit')
            ->where('status', 'success')
            ->sum('total');

        $monthSuccessCount = (int) (clone $base)
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->where('status', 'success')
            ->count();

        $pendingCount = (int) (clone $base)
            ->where('status', 'pending')
            ->count();

        $failedCount = (int) (clone $base)
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->where('status', 'failed')
            ->count();

        $recentVtu = (clone $base)
            ->latest()
            ->take(8)
            ->get();

        $lastVtu = $recentVtu->first();

        return view('services.vtu.hub', compact(
            'walletBalance',
            'monthSpend',
            'monthSuccessCount',
            'pendingCount',
            'failedCount',
            'recentVtu',
            'lastVtu'
        ));
    }

    public function providers(Request $request, string $serviceType)
    {
        abort_unless(isset(config('vtu_services.service_types', [])[$serviceType]), 404);
        return response()->json(['status' => true, 'providers' => app(\App\Services\VtuProviderService::class)->listing($serviceType)]);
    }

    public function airtimeIndex()
    {
        $user = Auth::user();
        if ($user) {
            $user->load('balance');
        }
        $walletBalance = (float) (($user?->balance?->user_balance) ?? 0);

        return view('services.vtu.airtime', compact('walletBalance'));
    }

    public function dataIndex()
    {
        $dataProviders = app(\App\Services\VtuCatalogService::class)->dataProviders();
        $defaultDataBandLabel = app(\App\Services\VtuProviderService::class)->listing('vtu_data')->isNotEmpty() ? 'Datasub247' : 'Network Band';
        $plans = app(\App\Services\VtuCatalogService::class)->dataPlans()->groupBy('network');
        $walletBalance = (float) (Auth::user()?->balance?->user_balance ?? 0);
        return view('services.vtu.data', compact('plans', 'dataProviders', 'walletBalance', 'defaultDataBandLabel'));
    }

    public function cableIndex()
    {
        $user = Auth::user();
        if ($user) {
            $user->load('balance');
        }
        $walletBalance = (float) (($user?->balance?->user_balance) ?? 0);

        return view('services.vtu.cable', compact('walletBalance'));
    }

    public function validateCable(Request $request)
    {
        $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'serviceID' => ['required', 'string'],
            'smart_card_number' => ['required', 'string'],
        ]);

        $payload = [
            'serviceID' => $request->serviceID,
            'smart_card_number' => $request->smart_card_number,
        ];

        $res = $this->vtuHub->validateCustomer('vtu_cable_tv', $payload, $request->input('provider_id'));
        if (! $res['status']) {
            return response()->json($res, 422);
        }

        return response()->json([
            'status' => true,
            'message' => 'Smartcard validated successfully.',
            'customer' => $res['customer'] ?? null,
        ]);
    }

    public function electricityIndex()
    {
        $user = Auth::user();
        if ($user) {
            $user->load('balance');
        }
        $walletBalance = (float) (($user?->balance?->user_balance) ?? 0);

        return view('services.vtu.electricity', compact('walletBalance'));
    }

    public function validateElectricity(Request $request)
    {
        $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'serviceID' => ['required', 'string'],
            'variation_code' => ['required', 'string'],
            'meter_number' => ['required', 'string'],
        ]);

        $payload = [
            'serviceID' => $request->serviceID,
            'variation_code' => $request->variation_code,
            'meter_number' => $request->meter_number,
        ];

        $res = $this->vtuHub->validateCustomer('vtu_electricity', $payload, $request->input('provider_id'));
        if (! $res['status']) {
            return response()->json($res, 422);
        }

        $token = bin2hex(random_bytes(16));
        $valData = [
            'token' => $token,
            'serviceID' => $request->serviceID,
            'variation_code' => $request->variation_code,
            'meter_number' => $request->meter_number,
            'provider_id' => $request->input('provider_id'),
            'customer' => $res['customer'] ?? null,
            'at' => now()->timestamp,
        ];
        if ($request->hasSession()) {
            $request->session()->put('vtu_electricity_validation', $valData);
        }
        \Illuminate\Support\Facades\Cache::put('vtu_elec_val_' . $token, $valData, 900);

        return response()->json([
            'status' => true,
            'message' => $res['message'] ?? 'Meter validated.',
            'validation_token' => $token,
            'customer' => $res['customer'] ?? null,
        ]);
    }

    public function airtimeToCashIndex()
    {
        return view('services.vtu.airtime_to_cash');
    }

    public function submitAirtimeToCash(Request $request)
    {
        $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'network' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:200'],
            'phone' => ['required', 'string', 'digits:11'],
            'bank_code' => ['required', 'string'],
            'account_number' => ['required', 'string', 'digits:10'],
            'account_name' => ['nullable', 'string', 'max:120'],
        ]);

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_airtime_to_cash',
            'amount' => (float) $request->amount,
            'order_type' => 'Airtime to Cash',
            'tx_prefix' => 'A2C',
            'provider_id' => $request->input('provider_id'),
            'payload' => [
                'network' => $request->network,
                'amount' => (float) $request->amount,
                'phone' => $request->phone,
                'bank_code' => $request->bank_code,
                'account_number' => $request->account_number,
                'account_name' => $request->account_name,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function internetIndex()
    {
        return view('services.vtu.internet');
    }

    public function buyInternet(Request $request)
    {
        $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'serviceID' => ['required', 'string'],
            'variation_code' => ['required', 'string'],
            'customer_id' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:100'],
            'phone' => ['required', 'string', 'digits:11'],
        ]);

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_internet',
            'amount' => (float) $request->amount,
            'order_type' => 'Internet Subscription',
            'tx_prefix' => 'NET',
            'provider_id' => $request->input('provider_id'),
            'payload' => [
                'serviceID' => $request->serviceID,
                'variation_code' => $request->variation_code,
                'customer_id' => $request->customer_id,
                'amount' => (float) $request->amount,
                'phone' => $request->phone,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function bettingIndex()
    {
        return view('services.vtu.betting');
    }

    public function fundBetting(Request $request)
    {
        $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'serviceID' => ['required', 'string'],
            'customer_id' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:100'],
            'phone' => ['required', 'string', 'digits:11'],
        ]);

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_betting',
            'amount' => (float) $request->amount,
            'order_type' => 'Betting Funding',
            'tx_prefix' => 'BET',
            'provider_id' => $request->input('provider_id'),
            'payload' => [
                'serviceID' => $request->serviceID,
                'customer_id' => $request->customer_id,
                'amount' => (float) $request->amount,
                'phone' => $request->phone,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function rechargePrintingIndex()
    {
        return view('services.vtu.recharge_printing');
    }

    public function generateRechargePins(Request $request)
    {
        // Retired parent flow (P2-13): it priced data PINs from the
        // request. The live route uses VtuPurchaseController, which
        // prices from the server catalog through the VTU hub.
        return response()->json(['status' => false, 'message' => 'This purchase option is not available. Please use the recharge printing page.'], 410);
    }
    public function queryRechargeOrder(Request $request)
    {
        $request->validate([
            'order_id' => 'required|string',
        ]);

        $apiCenter = DB::table('api_centers')->first();
        $userId = $apiCenter->clubkonnect_userid ?? null;
        $apiKey = $apiCenter->clubkonnect_apikey ?? null;

        if (! $userId || ! $apiKey) {
            return response()->json(['status' => false, 'message' => 'PIN ordering is not available right now.']);
        }

        $response = Http::get('https://www.nellobytesystems.com/APIQueryV1.asp', [
            'UserID' => $userId,
            'APIKey' => $apiKey,
            'OrderID' => $request->order_id,
        ]);

        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $pins = $this->usablePinEntries($data['TXN_EPIN_DATABUNDLE'] ?? $data['TXN_EPIN'] ?? null);
        $providerStatus = strtoupper((string) ($data['status'] ?? ''));
        $failed = in_array($providerStatus, ['API_ERROR', 'INVALID_CREDENTIALS', 'MISSING_CREDENTIALS', 'ORDER_FAILED', 'FAILED', 'FAILURE'], true);

        // Settle the linked order so a later failure refunds the debit
        // and a short delivery refunds the difference.
        $vtuTx = VtuTransaction::where('provider_reference', $request->order_id)
            ->orWhere('transaction_id', $request->order_id)
            ->first();
        if ($vtuTx && Auth::id() && (int) $vtuTx->user_id === (int) Auth::id() && $vtuTx->status === 'pending') {
            $state = $pins ? 'success' : ($failed ? 'failed' : 'pending');
            $vtuTx = app(\App\Services\VtuSettlementService::class)->settle($vtuTx, $state, $data + ['pins' => $pins]);
            if ($vtuTx->status === 'failed') {
                return response()->json(['status' => false, 'message' => 'This PIN order could not be completed. Your wallet has been refunded.']);
            }
            if ($vtuTx->status === 'pending' && !$pins) {
                return response()->json(['status' => false, 'pending' => true, 'message' => 'This PIN order is still being processed. It is not complete yet.']);
            }
        }

        if ($pins) {
            return response()->json([
                'status' => true,
                'pins' => $pins,
            ]);
        }

        if ($failed) {
            return response()->json([
                'status' => false,
                'message' => 'This PIN order could not be completed.',
            ]);
        }

        return response()->json([
            'status' => false,
            'pending' => true,
            'message' => 'This PIN order is still being processed. It is not complete yet.',
        ]);
    }

    public function fetchDatabundlePlans()
    {
        $apiCenter = DB::table('api_centers')->first();
        $userId = $apiCenter->clubkonnect_userid ?? null;

        if (! $userId) {
            return response()->json(['status' => false, 'message' => 'Provider not configured']);
        }

        // Cache the plans for 1 hour to prevent hitting the provider too often
        $plans = Cache::remember('clubkonnect_databundle_plans', 3600, function () use ($userId) {
            $response = Http::get('https://www.nellobytesystems.com/APIDatabundlePlansV2.asp', [
                'UserID' => $userId,
            ]);

            return $response->json();
        });

        return response()->json([
            'status' => true,
            'data' => $plans,
        ]);
    }

    // ── Education Hub (WAEC/NECO/NABTEB/JAMB) ────────────────

    public function waecIndex()
    {
        $waecProviders = CustomApi::where('service_type', 'education_waec')->where('status', true)->get();
        $price = app(EpinCatalogService::class)->priceFor('waec_result_checker');

        return view('services.education.waec', compact('waecProviders', 'price'));
    }

    public function buyWaecPin(Request $request)
    {
        app(EducationEpinConsolidationService::class)->ensureConsolidated();

        $request->validate([
            'phone' => ['required', 'string', 'digits:11'],
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
        ]);

        $amount = app(EpinCatalogService::class)->priceFor('waec_result_checker');
        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_epin',
            'amount' => $amount,
            'order_type' => 'WAEC Result Checker',
            'tx_prefix' => 'WAEC',
            'provider_id' => $request->input('provider_id'),
            'provider_service_types' => ['vtu_epin', 'education_waec'],
            'payload' => [
                'serviceID' => 'waec',
                'variation_code' => 'waecdirect',
                'phone' => $request->phone,
                'quantity' => 1,
                'amount' => $amount,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function waecRegistrationIndex()
    {
        $waecProviders = CustomApi::where('service_type', 'education_waec_registration')->where('status', true)->get();
        $price = app(EpinCatalogService::class)->priceFor('waec_registration_pin');

        return view('services.education.waec_registration', compact('waecProviders', 'price'));
    }

    public function buyWaecRegistrationPin(Request $request)
    {
        app(EducationEpinConsolidationService::class)->ensureConsolidated();

        $request->validate([
            'phone' => ['required', 'string', 'digits:11'],
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
        ]);

        $amount = app(EpinCatalogService::class)->priceFor('waec_registration_pin');
        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_epin',
            'amount' => $amount,
            'order_type' => 'WAEC Registration PIN',
            'tx_prefix' => 'WAECREG',
            'provider_id' => $request->input('provider_id'),
            'provider_service_types' => ['vtu_epin', 'education_waec_registration'],
            'payload' => [
                'serviceID' => 'waec-registration',
                'variation_code' => 'waec-registration',
                'phone' => $request->phone,
                'quantity' => 1,
                'amount' => $amount,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function necoIndex()
    {
        $providers = CustomApi::where('service_type', 'education_neco')->where('status', true)->get();
        $price = app(EpinCatalogService::class)->priceFor('neco_result_checker');

        return view('services.education.neco', compact('providers', 'price'));
    }

    public function buyNecoPin(Request $request)
    {
        app(EducationEpinConsolidationService::class)->ensureConsolidated();

        $request->validate([
            'phone' => ['required', 'string', 'digits:11'],
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
        ]);

        $amount = app(EpinCatalogService::class)->priceFor('neco_result_checker');
        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_epin',
            'amount' => $amount,
            'order_type' => 'NECO Result Checker',
            'tx_prefix' => 'NECO',
            'provider_id' => $request->input('provider_id'),
            'provider_service_types' => ['vtu_epin', 'education_neco'],
            'payload' => [
                'serviceID' => 'neco',
                'variation_code' => 'neco-direct',
                'phone' => $request->phone,
                'quantity' => 1,
                'amount' => $amount,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function nabtebIndex()
    {
        $providers = CustomApi::where('service_type', 'education_nabteb')->where('status', true)->get();
        $price = app(EpinCatalogService::class)->priceFor('nabteb_result_checker');

        return view('services.education.nabteb', compact('providers', 'price'));
    }

    public function buyNabtebPin(Request $request)
    {
        app(EducationEpinConsolidationService::class)->ensureConsolidated();

        $request->validate([
            'phone' => ['required', 'string', 'digits:11'],
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
        ]);

        $amount = app(EpinCatalogService::class)->priceFor('nabteb_result_checker');
        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_epin',
            'amount' => $amount,
            'order_type' => 'NABTEB Result Checker',
            'tx_prefix' => 'NABTEB',
            'provider_id' => $request->input('provider_id'),
            'provider_service_types' => ['vtu_epin', 'education_nabteb'],
            'payload' => [
                'serviceID' => 'nabteb',
                'variation_code' => 'nabteb-direct',
                'phone' => $request->phone,
                'quantity' => 1,
                'amount' => $amount,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function jambIndex()
    {
        $providers = CustomApi::where('service_type', 'education_jamb')->where('status', true)->get();
        $price = app(EpinCatalogService::class)->priceFor('jamb_profile_pin');

        return view('services.education.jamb', compact('providers', 'price'));
    }

    public function buyJambPin(Request $request)
    {
        app(EducationEpinConsolidationService::class)->ensureConsolidated();

        $request->validate([
            'phone' => ['required', 'string', 'digits:11'],
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
        ]);

        $amount = app(EpinCatalogService::class)->priceFor('jamb_profile_pin');
        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_epin',
            'amount' => $amount,
            'order_type' => 'JAMB Profile/PIN',
            'tx_prefix' => 'JAMB',
            'provider_id' => $request->input('provider_id'),
            'provider_service_types' => ['vtu_epin', 'education_jamb'],
            'payload' => [
                'serviceID' => 'jamb',
                'variation_code' => 'utme',
                'phone' => $request->phone,
                'quantity' => 1,
                'amount' => $amount,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    // ── Regular VTU Methods ────────────────

    public function buyAirtime(Request $request)
    {
        $request->validate([
            'network' => 'required|string',
            'amount' => 'required|numeric|min:50',
            'phone' => 'required|string|digits:11',
        ]);

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_airtime',
            'amount' => (float) $request->amount,
            'order_type' => 'Airtime Purchase',
            'tx_prefix' => 'VTU',
            'payload' => [
                'network' => $request->network,
                'amount' => $request->amount,
                'phone' => $request->phone,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function buyData(Request $request)
    {
        $request->validate([
            'network' => 'required|string',
            'plan_id' => 'required|string',
            'amount' => 'required|numeric|min:50',
            'phone' => 'required|string|digits:11',
            'provider_id' => 'nullable|integer',
        ]);
        // Keep the local catalogue ID intact. Only VtuCatalogService translates it upstream.
        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_data',
            'amount' => (float) $request->amount,
            'provider_id' => $request->filled('provider_id') ? (int) $request->input('provider_id') : null,
            'order_type' => 'Data Purchase',
            'tx_prefix' => 'DATA',
            'payload' => [
                'network' => $request->network,
                'plan_id' => $request->plan_id,
                'amount' => (float) $request->amount,
                'phone' => $request->phone,
            ],
        ]);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($result, !empty($result['pending']) ? 202 : (!empty($result['status']) ? 200 : 422));
        }
        return $this->respondWithVtuResult($request, $result);
    }

    public function buyCable(Request $request)
    {
        $request->validate([
            'serviceID' => 'required|string', // e.g., dstv, gotv, startimes
            'variation_code' => 'required|string',
            'smart_card_number' => 'required|string',
            'amount' => 'required|numeric',
            'phone' => 'required|string|digits:11',
        ]);

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_cable_tv',
            'amount' => $request->amount,
            'order_type' => 'Cable TV Subscription',
            'tx_prefix' => 'CABLE',
            'payload' => [
                'serviceID' => $request->serviceID,
                'variation_code' => $request->variation_code,
                'smart_card_number' => $request->smart_card_number,
                'phone' => $request->phone,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function buyElectricity(Request $request)
    {
        $request->validate([
            'serviceID' => 'required|string', // e.g., ikeja-electric, eedc
            'variation_code' => 'required|string', // prepaid/postpaid
            'meter_number' => 'required|string',
            'amount' => 'required|numeric|min:500',
            'phone' => 'required|string|digits:11',
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'validation_token' => ['required', 'string'],
        ]);

        $v = $request->hasSession()
            ? (array) $request->session()->get('vtu_electricity_validation', [])
            : [];
        if (empty($v) && $request->filled('validation_token')) {
            $v = (array) \Illuminate\Support\Facades\Cache::get('vtu_elec_val_' . $request->validation_token, []);
        }

        if (
            ($v['token'] ?? null) !== $request->validation_token ||
            ($v['serviceID'] ?? null) !== $request->serviceID ||
            ($v['variation_code'] ?? null) !== $request->variation_code ||
            ($v['meter_number'] ?? null) !== $request->meter_number
        ) {
            return $this->respondWithVtuResult($request, ['status' => false, 'message' => 'Please verify meter before payment.'], null, 422);
        }

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_electricity',
            'amount' => $request->amount,
            'order_type' => 'Electricity Bill',
            'tx_prefix' => 'ELEC',
            'provider_id' => $request->input('provider_id'),
            'payload' => [
                'serviceID' => $request->serviceID,
                'variation_code' => $request->variation_code,
                'meter_number' => $request->meter_number,
                'phone' => $request->phone,
                'amount' => $request->amount,
            ],
        ]);

        if (($result['status'] ?? false) === true) {
            if ($request->hasSession()) {
                $request->session()->forget('vtu_electricity_validation');
            }
            \Illuminate\Support\Facades\Cache::forget('vtu_elec_val_' . $request->validation_token);
        }

        return $this->respondWithVtuResult($request, $result);
    }

    public function bulkSmsIndex()
    {
        $user = Auth::user();
        if ($user) {
            $user->load('balance');
        }
        $walletBalance = (float) (($user?->balance?->user_balance) ?? 0);

        return view('services.vtu.bulksms', compact('walletBalance'));
    }

    public function sendBulkSms(Request $request)
    {
        $request->validate([
            'provider_id' => ['nullable', 'integer', 'exists:custom_apis,id'],
            'sender' => ['required', 'string', 'max:11'],
            'recipients' => ['required', 'string'],
            'message' => ['required', 'string'],
        ]);

        $rawRecipients = preg_split('/[\r\n,]+/', (string) $request->recipients);
        $recipients = [];
        foreach ($rawRecipients as $r) {
            $cleaned = preg_replace('/[^0-9]/', '', trim((string) $r));
            if (strlen($cleaned) >= 10 && !in_array($cleaned, $recipients, true)) {
                $recipients[] = $cleaned;
            }
        }

        if (empty($recipients)) {
            return $this->respondWithVtuResult($request, ['status' => false, 'message' => 'Please provide at least one valid phone number.'], null, 422);
        }

        $msgLen = mb_strlen($request->message);
        $pages = $msgLen > 160 ? (int) ceil($msgLen / 153) : 1;
        $ratePerSms = (float) SystemSetting::get('vtu_bulk_sms_rate', config('vtu_services.bulk_sms_rate', 4.00));
        $totalAmount = count($recipients) * $pages * $ratePerSms;

        $result = $this->vtuHub->processRequest([
            'service_type' => 'vtu_bulksms',
            'amount' => $totalAmount,
            'order_type' => 'Bulk SMS (' . count($recipients) . ' recipients)',
            'tx_prefix' => 'SMS',
            'provider_id' => $request->input('provider_id'),
            'payload' => [
                'sender' => $request->sender,
                'recipients' => implode(',', $recipients),
                'message' => $request->message,
                'amount' => $totalAmount,
            ],
        ]);

        return $this->respondWithVtuResult($request, $result);
    }

    public function webhookDatasub(Request $request)
    {
        if (!\App\Support\DatasubWebhookAuth::valid($request)) {
            return response()->json(['status' => false, 'message' => 'Invalid webhook credentials.'], 401);
        }
        $res = app(\App\Services\Datasub247Service::class)->handleWebhook($request->json()->all());
        return response()->json($res, ($res['status'] ?? false) ? 200 : 400);
    }
}

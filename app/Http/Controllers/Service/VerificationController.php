<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CustomApi;
use App\Models\ApiCenter;
use App\Models\AccountBalance;
use App\Models\Transaction;
use App\Models\VerificationPrice;
use App\Services\WalletService;
use App\Services\VerificationResultService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

use App\Models\VerificationResult;

class VerificationController extends Controller
{
    /**
     * Generate PDF Report for a verification result
     */
    public function generateReport($id)
    {
        $result = VerificationResult::findOrFail($id);
        
        // Ensure user owns this result
        if ($result->user_id !== Auth::id()) {
            abort(403);
        }

        $result->response_data = $this->customerPayload(is_array($result->response_data) ? $result->response_data : []);
        $result->admin_note = $this->plainStatusNote($result->status, 'Completed successfully.', 'This request was not successful.', 'This request is being processed.');
        $result->forceFill(['provider_name' => '']);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.verification_report', compact('result'));
        
        return $pdf->download('Verification_Report_' . $result->reference_id . '.pdf');
    }

    /**
     * Helper to store verification results for persistence and PDF reporting
     */

    /** Speedmap plugged into existing CustomApi provider rows/flows. */
    private function speedmapDelegate(Request $request, $provider, string $slug, array $input, string $serviceType, string $identifier)
    {
        $isSpeedmap = $provider && strtolower((string)($provider->provider_identifier ?? '')) === 'speedmap';
        if (!$isSpeedmap && $provider) return null;
        if (!\App\Services\Speedmap\SpeedmapClient::isConfigured()) return null;
        $user = Auth::user();
        $price = \App\Services\Speedmap\SpeedmapCatalog::price($slug, $user);
        $out = app(\App\Services\PaidActionService::class)->run($user, $price, 'identity_'.$slug, 'IDV', function() use ($slug,$input,$user,$serviceType,$identifier){
            $res = (new \App\Services\Speedmap\SpeedmapClient())->verifyService($slug,$input);
            if (!$res['ok']) return $res;
            $record = $this->storeResult($user,$serviceType,$identifier,'speedmap',array_merge($res['data'],['summary'=>$res['summary'] ?? []]));
            return ['ok'=>true,'data'=>$res['data'],'result_id'=>$record->id];
        }, $request->input('idempotency_key') ?: null, ['service'=>$slug,'identifier'=>hash('sha256',$identifier)]);
        if (!$out['ok']) return response()->json(['status'=>false,'message'=>$out['message'] ?? 'Verification failed.']);
        return response()->json(['status'=>true,'message'=>'Verification Successful','data'=>$this->customerPayload($out['result']['data'] ?? []),'result_id'=>$out['result']['result_id'] ?? null]);
    }


    /** StackAPI plugged into existing TIN/plate/address flows. */
    private function stackapiDelegate(Request $request, $provider, string $slug, callable $call, string $serviceType, string $identifier)
    {
        $isStack = $provider && strtolower((string)($provider->provider_identifier ?? '')) === 'stackapi';
        if (!$isStack && $provider) return null;
        if (!\App\Services\StackApi\StackApiClient::isConfigured()) return null;
        $user = Auth::user();
        $price = \App\Services\StackApi\StackApiClient::price($slug);
        $out = app(\App\Services\PaidActionService::class)->run($user,$price,'identity_'.$slug,'IDV',function() use ($call,$user,$serviceType,$identifier){
            $res=$call(new \App\Services\StackApi\StackApiClient());
            if(!$res['ok']) return $res;
            $record=$this->storeResult($user,$serviceType,$identifier,'stackapi',$res['data'],!empty($res['pending'])?'pending':'successful');
            return ['ok'=>true,'pending'=>!empty($res['pending']),'status'=>!empty($res['pending'])?'pending':'successful','data'=>$res['data'],'result_id'=>$record->id];
        },$request->input('idempotency_key') ?: null,['service'=>$slug,'identifier'=>hash('sha256',$identifier)]);
        if(!$out['ok']) return response()->json(['status'=>false,'message'=>$out['message'] ?? 'Verification failed.']);
        return response()->json(['status'=>true,'message'=>!empty($out['pending'])?'Submitted successfully. Physical verification takes 24-48 hours.':'Verification Successful','data'=>$this->customerPayload($out['result']['data'] ?? []),'result_id'=>$out['result']['result_id'] ?? null]);
    }

    private function storeResult($user, $serviceType, $identifier, $providerName, $responseData, $status = 'successful')
    {
        return app(VerificationResultService::class)->create(
            $user,
            (string) $serviceType,
            (string) $identifier,
            (string) $providerName,
            $responseData,
            (string) $status
        );
    }

    /**
     * Duplicate-submit guard (P2-03): an in-flight record for the
     * same user, service and canonical identifier is returned
     * before any debit, so a double-click or retry never creates a
     * second debit or a second provider job. A client idempotency
     * key reused with a different identifier is refused.
     *
     * @return array{0: mixed, 1: mixed} [errorOrReplayResponse|null, claimRecord|null]
     */
    private function duplicateSubmitGuard(Request $request, $user, string $serviceType, string $identifier, bool $wantsJson): array
    {
        $canonical = \App\Services\IdempotencyService::canonicalIdentifier($identifier);
        $idemKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
        $claim = null;
        if ($idemKey !== '') {
            $idem = app(\App\Services\IdempotencyService::class);
            $verdict = $idem->claim('submit:' . $serviceType, (int) $user->id, $idemKey, ['identifier' => $canonical]);
            if ($verdict['state'] === 'conflict') {
                $msg = 'This request reference was already used for a different request. Please use a new reference.';
                return [$wantsJson ? response()->json(['status' => false, 'message' => $msg], 409) : back()->with('error', $msg), null];
            }
            if ($verdict['state'] === 'replay') {
                $stored = (array) ($verdict['record']->response ?? []);
                return [$wantsJson
                    ? response()->json($stored + ['replayed' => true])
                    : back()->with('success', 'This request was already submitted. Reference: ' . ($stored['reference_id'] ?? '')), null];
            }
            if ($verdict['state'] === 'processing') {
                $msg = 'This request is already processing. Please do not repeat it.';
                return [$wantsJson ? response()->json(['status' => false, 'message' => $msg, 'pending' => true], 409) : back()->with('error', $msg), null];
            }
            $claim = $verdict['record'] ?? null;
        }

        $pending = VerificationResult::where('user_id', $user->id)
            ->whereIn('service_type', $serviceType === 'validation' ? ['validation', 'nin_validation'] : [$serviceType])
            ->whereIn('status', ['pending', 'waiting_for_review', 'processing'])
            ->latest()
            ->get()
            ->first(fn ($record) => \App\Services\IdempotencyService::canonicalIdentifier((string) $record->identifier) === $canonical);

        if ($pending) {
            if ($claim) {
                app(\App\Services\IdempotencyService::class)->complete($claim, [
                    'status' => true, 'pending' => true,
                    'message' => 'This request is already in progress.',
                    'reference_id' => $pending->reference_id, 'result_id' => $pending->id,
                ], $pending->reference_id);
            }
            $msg = 'This request is already in progress. Please wait for its outcome instead of submitting again.';
            return [$wantsJson
                ? response()->json(['status' => true, 'pending' => true, 'message' => $msg,
                    'reference_id' => $pending->reference_id, 'result_id' => $pending->id])
                : back()->with('error', $msg), null];
        }

        return [null, $claim];
    }

    private function completeSubmitClaim($claim, ?string $referenceId): void
    {
        if ($claim && $referenceId) {
            app(\App\Services\IdempotencyService::class)->complete($claim, [
                'status' => true, 'pending' => true,
                'message' => 'Request submitted successfully.',
                'reference_id' => $referenceId,
            ], $referenceId);
        }
    }

    /** Plain customer wording for any provider or engine error. */
    private function customerSafeMessage(mixed $raw, string $fallback = 'Verification is temporarily unavailable. Please try again shortly.'): string
    {
        $switcher = app(\App\Services\Verification\SmartSwitcherService::class);
        return $switcher->customerSafeMessage($switcher->extractProviderMessage($raw, $fallback));
    }

    /** Strip supplier and internal keys from a customer payload. */
    private function customerPayload(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        $blocked = ['admin_note','provider','provider_name','provider_id','_provider','network_band','band','service_mode','api_response','provider_last_status','robosttech_last_status','dataverify_last_status','_meta','wallet_transaction_id','_transaction_id','transaction_id','amount_paid','balance','provider_balance','wallet_balance','units','wallet_units','validation_units','_billing_amount_kobo','billing','smart_failover','primary_attempted','failover_reason','failure_reason','primary_failure_reason','submit_failed','refunded_amount','user_email','user_phone'];
        $out = [];
        foreach ($data as $key => $value) {
            $k = strtolower((string) $key);
            if (in_array($k, $blocked, true) || str_starts_with($k, '_')) {
                continue;
            }
            if (is_string($value) && preg_match('/robosttech|dataverify|vuvaa|verifyme|prembly|qoreid/i', $value)) {
                continue;
            }
            $out[$key] = $this->customerPayload($value);
        }
        return $out;
    }

    private function plainStatusNote(?string $status, string $done, string $failed, string $pending): string
    {
        return match (VerificationResult::canonicalStatus($status)) {
            VerificationResult::STATUS_SUCCESSFUL => $done,
            VerificationResult::STATUS_FAILED => $failed,
            default => $pending,
        };
    }

    /**
     * Display the Unified Verification Hub
     */
    public function hubIndex(Request $request)
    {
        $serviceTypes = [
            'drivers_license', 'biometric_verification', 'cac_verification',
            'tin_verification', 'passport_verification', 'voters_card_verification',
            'plate_number_verification', 'address_verification', 'nin_face',
            'credit_bureau_advance', 'validation', 'clearance', 'ipe_clearance', 'personalization'
        ];

        $providers = CustomApi::whereIn('service_type', $serviceTypes)
            ->where('status', true)
            ->get()
            ->groupBy('service_type');

        $history = VerificationResult::where('user_id', Auth::id())
            ->whereIn('service_type', $serviceTypes)
            ->latest()
            ->get();

        $vPrice = class_exists(\App\Models\VerificationPrice::class) ? \App\Models\VerificationPrice::first() : null;

        $prices = [
            'drivers_license' => \App\Models\SystemSetting::get('drivers_license_price', 300),
            'cac_verification' => \App\Models\SystemSetting::get('cac_verification_price', 500),
            'tin_verification' => \App\Models\SystemSetting::get('tin_verification_price', 200),
            'passport_verification' => \App\Models\SystemSetting::get('passport_verification_price', 500),
            'voters_card_verification' => \App\Models\SystemSetting::get('voters_card_verification_price', 200),
            'plate_number_verification' => \App\Models\SystemSetting::get('plate_number_verification_price', 200),
            'address_verification' => \App\Models\SystemSetting::get('address_verification_price', 1000),
            'nin_face_verification' => \App\Models\SystemSetting::get('nin_face_verification_price', 500),
            'credit_bureau_advance' => \App\Models\SystemSetting::get('credit_bureau_price', 1000),
            'biometric_verification' => \App\Models\SystemSetting::get('biometric_verification_price', 500),
            'validation' => \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'validation_price', $vPrice->validation_price ?? 700),
            'clearance' => \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'ipe_clearance_price', $vPrice->ipe_clearance_price ?? 400),
            'personalization' => \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'personalization_price', $vPrice->personalization_price ?? 100),
        ];

        // Ensure we group all address verifications pending to show
        $pendingAddresses = Transaction::where('user_email', Auth::user()->email)
            ->where('order_type', 'like', '%Address Verification%')
            ->latest()
            ->take(10)
            ->get();

        $activeTab = 'drivers_license';
        if ($request->routeIs('services.cac_verify')) $activeTab = 'cac_verification';
        if ($request->routeIs('services.tin_verify')) $activeTab = 'tin_verification';
        if ($request->routeIs('services.passport')) $activeTab = 'passport_verification';
        if ($request->routeIs('services.voters_card')) $activeTab = 'voters_card_verification';
        if ($request->routeIs('services.plate_number')) $activeTab = 'plate_number_verification';
        if ($request->routeIs('services.address_verify')) $activeTab = 'address_verification';
        if ($request->routeIs('services.nin_face')) $activeTab = 'nin_face_verification';
        if ($request->routeIs('services.credit_bureau')) $activeTab = 'credit_bureau_advance';
        if ($request->routeIs('services.biometric')) $activeTab = 'biometric_verification';
        if ($request->routeIs('services.validation')) $activeTab = 'validation';
        if ($request->routeIs('services.clearance')) $activeTab = 'clearance';
        if ($request->routeIs('services.personalization')) $activeTab = 'personalization';

        // Override with query param if present
        if ($request->has('service')) {
            $activeTab = $request->input('service');
        }

        return view('services.identity.hub.index', compact('providers', 'history', 'prices', 'activeTab', 'pendingAddresses'));
    }

    /**
     * Display the Driver's License Index Page
     */
    public function driversLicenseIndex()
    {
        $dlProviders = CustomApi::where('service_type', 'drivers_license')
                            ->where('status', true)
                            ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
                        ->where('service_type', 'drivers_license')
                        ->latest()
                        ->get();

        $price = \App\Models\SystemSetting::get('drivers_license_price', 300);

        return view('services.identity.drivers_license', compact('dlProviders', 'myResults', 'price'));
    }

    /**
     * Handle Driver's License Verification
     */
    public function verifyDriversLicense(Request $request)
    {
        $request->validate([
            'license_no' => ['required', 'string'],
            'dob' => ['required', 'string'],
            'firstname' => ['required', 'string'],
            'lastname' => ['required', 'string'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
            'verification_type' => ['nullable', 'string', 'max:80']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('drivers_license_price', 300);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'drivers_license')->where('status', true)->first();
        }

        if ($r = $this->speedmapDelegate($request,$provider,'drivers-licence',['license_number'=>$request->license_no],'drivers_license',$request->license_no)) return $r;
        if (!$provider || !$provider->status || $provider->service_type !== 'drivers_license') {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Driver\'s License verification.');
        }
        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $typeKey = $request->input('verification_type');
        $type = null;
        if ($typeKey) {
            $type = $provider->verificationTypes()->where('status', true)->where('type_key', $typeKey)->first();
            if (!$type) {
                return response()->json(['status' => false, 'message' => 'Invalid verification type selected.'], 422);
            }
            $price = (float) $type->price;
        } else {
            $price = (float) ($provider->price ?? $price);
        }
        $payload = [];

        // Detect Provider and Setup Payload/Endpoint
        if (str_contains($endpoint, 'verifyme.ng')) {
            $endpoint = rtrim($endpoint, '/') . '/' . $request->license_no;
            $payload = [
                'dob' => $request->dob,
                'firstname' => $request->firstname,
                'lastname' => $request->lastname,
            ];
        } elseif (str_contains($endpoint, 'myidentitypay.com')) {
            $payload = [
                'number' => $request->license_no,
                'dob' => $request->dob,
            ];
        }
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Driver License Verification', 'DL');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $timeout = (int) ($provider->timeout_seconds ?? 45);
            $retryCount = (int) ($provider->retry_count ?? 0);
            $retryDelayMs = (int) ($provider->retry_delay_ms ?? 0);

            $http = Http::timeout($timeout);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            if ($type && is_array($type->meta)) {
                $payload = array_merge($payload, (array) ($type->meta['payload'] ?? []));
                $extraHeaders = (array) ($type->meta['headers'] ?? []);
                if (!empty($extraHeaders)) {
                    $http = $http->withHeaders($extraHeaders);
                }
                $pathSuffix = (string) ($type->meta['path_suffix'] ?? '');
                if ($pathSuffix !== '') {
                    $endpoint = rtrim($endpoint, '/') . '/' . ltrim($pathSuffix, '/');
                }
                $query = (array) ($type->meta['query'] ?? []);
                if (!empty($query)) {
                    $endpoint = $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query);
                }
            }

            $response = null;
            for ($attempt = 0; $attempt <= $retryCount; $attempt++) {
                $response = $http->post($endpoint, $payload);
                if ($response->successful()) {
                    break;
                }
                if ($attempt < $retryCount && $retryDelayMs > 0) {
                    usleep($retryDelayMs * 1000);
                }
            }

            if ($response->successful()) {
                $resData = $response->json();
                $unifiedData = null;

                // Map VerifyMe Response
                if (isset($resData['status']) && $resData['status'] === 'success') {
                    $unifiedData = $resData['data'];
                } 
                // Map IdentityPay Response
                elseif (isset($resData['status']) && $resData['status'] === true && isset($resData['frsc_data'])) {
                    $frsc = $resData['frsc_data'];
                    $unifiedData = [
                        'firstname' => $frsc['firstName'] ?? '',
                        'lastname' => $frsc['lastName'] ?? '',
                        'middlename' => $frsc['middleName'] ?? '',
                        'licenseNo' => $frsc['licenseNo'] ?? $request->license_no,
                        'gender' => $frsc['gender'] ?? '',
                        'expiryDate' => $frsc['expiryDate'] ?? '',
                        'stateOfIssue' => $frsc['stateOfIssue'] ?? '',
                        'birthdate' => $frsc['birthDate'] ?? '',
                        'photo' => $frsc['photo'] ?? null,
                    ];
                }

                $hasLicenceEvidence = is_array($unifiedData)
                    && trim((string) ($unifiedData['firstname'] ?? $unifiedData['first_name'] ?? '')) !== ''
                    && trim((string) ($unifiedData['lastname'] ?? $unifiedData['surname'] ?? $unifiedData['last_name'] ?? '')) !== '';
                if ($hasLicenceEvidence) {
                    $unifiedData['_meta'] = [
                        'provider_id' => $provider->id,
                        'verification_type' => $type?->type_key,
                        'verification_type_label' => $type?->label,
                        'price' => (float) $price,
                    ];
                    $result = $this->storeResult($user, 'drivers_license', $request->license_no, $provider->name, $unifiedData);
                    $wallet->markTransactionSuccess($debit['txId']);

                    return response()->json([
                        'status' => true,
                        'message' => 'Verification Successful',
                        'data' => $this->customerPayload($unifiedData),
                        'result_id' => $result->id
                    ]);
                } else {
                    throw new \Exception('Verification Failed: Data parsing error or provider mismatch.');
                }
            } else {
                throw new \Exception('Verification Failed: ' . ($response['message'] ?? $response['detail'] ?? 'Provider Error'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Driver License Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the Biometric Verification Index Page
     */
    public function biometricIndex()
    {
        $bioProviders = CustomApi::where('service_type', 'biometric_verification')
                             ->where('status', true)
                             ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
            ->where('service_type', 'biometric_verification')
            ->latest()
            ->get();

        return view('services.identity.biometric', compact('bioProviders', 'myResults'));
    }

    /**
     * Handle Biometric Identity Verification
     */
    public function verifyBiometric(Request $request)
    {
        $request->validate([
            'id_number' => ['required', 'string'],
            'id_type' => ['required', 'string', 'in:nin,bvn,frsc'],
            'photo' => ['required', 'image', 'max:1024'], // Max 1MB
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('biometric_verification_price', 1000);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'biometric_verification')->where('status', true)->first();
        }

        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Biometric verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Biometric Identity Verification', 'BIO');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            // Using multipart for photo upload
            $file = $request->file('photo');
            $response = $http->attach(
                'photo', file_get_contents($file->path()), $file->getClientOriginalName()
            )->post($endpoint, [
                'idNumber' => $request->id_number,
                'idType' => $request->id_type,
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === 'success' && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $result = $this->storeResult($user, 'biometric_verification', $request->id_number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Biometric Verification Successful',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                $errorMessage = $response['message'] ?? 'Identity not found or biometric mismatch.';
                throw new \Exception('Biometric Search Failed: ' . $errorMessage);
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Biometric Identity Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the Stamp Duty Verification Index Page
     */
    public function stampDutyIndex()
    {
        $stampProviders = CustomApi::where('service_type', 'stamp_duty')
                              ->where('status', true)
                              ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
            ->where('service_type', 'stamp_duty')
            ->latest()
            ->get();

        return view('services.identity.stamp_duty', compact('stampProviders', 'myResults'));
    }

    /**
     * Handle Stamp Duty Verification
     */
    public function verifyStampDuty(Request $request)
    {
        $request->validate([
            'number' => ['required', 'string'],
            'customer_name' => ['required', 'string'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('stamp_duty_verification_price', 200);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'stamp_duty')->where('status', true)->first();
        }

        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Stamp Duty verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Stamp Duty Verification', 'STAMP');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        $customerReference = 'SD-' . time() . '-' . rand(1000, 9999);

        try {
            $http = Http::timeout(45);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $response = $http->post($endpoint, [
                'number' => $request->number,
                'customer_name' => $request->customer_name,
                'customer_reference' => $customerReference,
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $result = $this->storeResult($user, 'stamp_duty', $request->number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Verification Successful',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['detail'] ?? 'Provider Error'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Stamp Duty Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the Plate Number Verification Index Page
     */
    public function plateNumberIndex()
    {
        $plateProviders = CustomApi::where('service_type', 'plate_number_verification')
                               ->where('status', true)
                               ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
            ->where('service_type', 'plate_number_verification')
            ->latest()
            ->get();

        return view('services.identity.plate_number', compact('plateProviders', 'myResults'));
    }

    /**
     * Handle Plate Number Verification
     */
    public function verifyPlateNumber(Request $request)
    {
        $request->validate([
            'vehicle_number' => ['required', 'string'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('plate_number_verification_price', 200);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'plate_number_verification')->where('status', true)->first();
        }

        if ($r=$this->stackapiDelegate($request,$provider,'plate',fn($c)=>$c->verifyPlate($request->vehicle_number),'plate_number_verification',$request->vehicle_number)) return $r;
        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Plate Number verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Plate Number Verification', 'PLATE');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(45);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $response = $http->post($endpoint, [
                'vehicle_number' => $request->vehicle_number,
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $result = $this->storeResult($user, 'plate_number_verification', $request->vehicle_number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Verification Successful',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['message'] ?? 'Provider Error'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Plate Number Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the CAC Verification Index Page
     */
    public function cacIndex()
    {
        $cacProviders = CustomApi::where('service_type', 'cac_verification')
                             ->where('status', true)
                             ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
                        ->where('service_type', 'cac_verification')
                        ->latest()
                        ->get();

        $price = \App\Models\SystemSetting::get('cac_verification_price', 500);

        return view('services.identity.cac', compact('cacProviders', 'myResults', 'price'));
    }

    /**
     * Handle CAC Verification
     */
    public function verifyCac(Request $request)
    {
        $request->validate([
            'rc_number' => ['required', 'string'],
            'company_type' => ['nullable', 'string', 'in:BN,RC,IT,LL,LLP'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id'],
            'verification_type' => ['nullable', 'string', 'max:80']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('cac_verification_price', 500);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'cac_verification')->where('status', true)->first();
        }

        if ($r = $this->speedmapDelegate($request,$provider,'business',['rc_number'=>$request->rc_number],'cac_verification',$request->rc_number)) return $r;
        if (!$provider || !$provider->status || $provider->service_type !== 'cac_verification') {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for CAC verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $typeKey = $request->input('verification_type');
        $type = null;
        if ($typeKey) {
            $type = $provider->verificationTypes()->where('status', true)->where('type_key', $typeKey)->first();
            if (!$type) {
                return response()->json(['status' => false, 'message' => 'Invalid verification type selected.'], 422);
            }
            $price = (float) $type->price;
        } else {
            $price = (float) ($provider->price ?? $price);
        }

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'CAC Business Verification', 'CAC');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $timeout = (int) ($provider->timeout_seconds ?? 60);
            $retryCount = (int) ($provider->retry_count ?? 0);
            $retryDelayMs = (int) ($provider->retry_delay_ms ?? 0);

            $http = Http::timeout($timeout);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $payload = [
                'rc_number' => $request->rc_number,
                'company_type' => $request->company_type ?? 'RC',
            ];

            if ($type && is_array($type->meta)) {
                $payload = array_merge($payload, (array) ($type->meta['payload'] ?? []));
                $extraHeaders = (array) ($type->meta['headers'] ?? []);
                if (!empty($extraHeaders)) {
                    $http = $http->withHeaders($extraHeaders);
                }
                $pathSuffix = (string) ($type->meta['path_suffix'] ?? '');
                if ($pathSuffix !== '') {
                    $endpoint = rtrim($endpoint, '/') . '/' . ltrim($pathSuffix, '/');
                }
                $query = (array) ($type->meta['query'] ?? []);
                if (!empty($query)) {
                    $endpoint = $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query);
                }
            }

            $response = null;
            for ($attempt = 0; $attempt <= $retryCount; $attempt++) {
                $response = $http->post($endpoint, $payload);
                if ($response->successful()) {
                    break;
                }
                if ($attempt < $retryCount && $retryDelayMs > 0) {
                    usleep($retryDelayMs * 1000);
                }
            }

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                if (is_array($data)) {
                    $data['_meta'] = [
                        'provider_id' => $provider->id,
                        'verification_type' => $type?->type_key,
                        'verification_type_label' => $type?->label,
                        'price' => (float) $price,
                    ];
                }
                $result = $this->storeResult($user, 'cac_verification', $request->rc_number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'CAC Record Verified',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['message'] ?? $response['detail'] ?? 'Company details not found.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'CAC Business Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the TIN Verification Index Page
     */
    public function tinIndex()
    {
        $tinProviders = CustomApi::where('service_type', 'tin_verification')
                             ->where('status', true)
                             ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
                        ->where('service_type', 'tin_verification')
                        ->latest()
                        ->get();

        return view('services.identity.tin', compact('tinProviders', 'myResults'));
    }

    /**
     * Handle TIN Verification
     */
    public function verifyTin(Request $request)
    {
        $request->validate([
            'number' => ['required', 'string'],
            'channel' => ['required', 'string', 'in:TIN,CAC,Phone'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('tin_verification_price', 200);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'tin_verification')->where('status', true)->first();
        }

        if ($r=$this->stackapiDelegate($request,$provider,'tin',fn($c)=>$c->verifyTin($request->number,strtolower($request->channel)),'tin_verification',$request->number)) return $r;
        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for TIN verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'TIN Identification Verification', 'TIN');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(45);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $response = $http->post($endpoint, [
                'number' => $request->number,
                'channel' => $request->channel,
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $result = $this->storeResult($user, 'tin_verification', $request->number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'TIN Record Verified',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['message'] ?? $response['detail'] ?? 'TIN details not found.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'TIN Identification Verification', $debit['txId']);
            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the NIN with Face Verification Index Page
     */
    public function ninFaceIndex()
    {
        $faceProviders = CustomApi::where('service_type', 'nin_face_verification')
                             ->where('status', true)
                             ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
            ->where('service_type', 'nin_face_verification')
            ->latest()
            ->get();

        return view('services.identity.nin_face', compact('faceProviders', 'myResults'));
    }

    /**
     * Handle NIN with Face Verification
     */
    public function verifyNinFace(Request $request)
    {
        $request->validate([
            'number' => ['required', 'string'],
            'image' => ['required', 'string'], // Expecting URL or base64
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('nin_face_verification_price', 500);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'nin_face_verification')->where('status', true)->first();
        }

        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for NIN Face verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'NIN with Face Verification', 'NINFACE');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $response = $http->post($endpoint, [
                'number' => $request->number,
                'image' => $request->image,
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json();

                $result = $this->storeResult($user, 'nin_face_verification', $request->number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Verification Successful',
                    'face_data' => $this->customerPayload($data['face_data'] ?? null),
                    'nin_data' => $this->customerPayload($data['nin_data'] ?? null),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['detail'] ?? $response['message'] ?? 'Identity not found or face mismatch.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'NIN with Face Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the Credit Bureau Verification Index Page
     */
    public function creditBureauIndex()
    {
        $bureauProviders = CustomApi::where('service_type', 'credit_bureau_advance')
                                ->where('status', true)
                                ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
            ->where('service_type', 'credit_bureau_advance')
            ->latest()
            ->get();

        return view('services.identity.credit_bureau', compact('bureauProviders', 'myResults'));
    }

    /**
     * Handle Credit Bureau Verification
     */
    public function verifyCreditBureau(Request $request)
    {
        $request->validate([
            'mode' => ['required', 'string', 'in:ID,BIO'],
            'number' => ['required_if:mode,ID', 'nullable', 'string'],
            'dob' => ['required_if:mode,BIO', 'nullable', 'string'],
            'customer_name' => ['required', 'string'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('credit_bureau_price', 1000);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'credit_bureau_advance')->where('status', true)->first();
        }

        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Credit Bureau verification.');
        }

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Credit Bureau Advance Report', 'CREDIT');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        $customerRef = 'REF-' . strtoupper(bin2hex(random_bytes(5)));

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $payload = [
                'mode' => $request->mode,
                'customer_name' => $request->customer_name,
                'customer_reference' => $customerRef,
            ];

            if ($request->mode === 'ID') {
                $payload['number'] = $request->number;
            } else {
                $payload['dob'] = $request->dob;
            }

            $response = $http->post($endpoint, $payload);

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];

                $identifier = $request->mode === 'ID' ? ($request->number ?? '') : ($request->dob ?? '');
                $result = $this->storeResult($user, 'credit_bureau_advance', $identifier, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Credit Check Successful',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['detail'] ?? $response['message'] ?? 'Unable to retrieve credit records.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Credit Bureau Advance Report', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * Display the International Passport Verification Index Page
     */
    public function passportIndex()
    {
        $passportProviders = CustomApi::where('service_type', 'passport_verification')
                                 ->where('status', true)
                                 ->get();

        $history = VerificationResult::where('user_id', Auth::id())
                        ->where('service_type', 'passport_verification')
                        ->latest()
                        ->get();

        return view('services.identity.passport', compact('passportProviders', 'history'));
    }

    /**
     * Display the Validation Index Page
     */
    public function validationIndex()
    {
        $history = VerificationResult::where('user_id', Auth::id())
                        ->whereIn('service_type', ['validation', 'nin_validation'])
                        ->latest()
                        ->get();

        $price = \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'validation_price', 700);
        $validationMode = \App\Models\SystemSetting::get('nin_validation_mode', 'auto');
        $activeProvider = $this->preferredValidationProvider();
        $providerLabel = $validationMode === 'manual' ? 'Manual Reporting' : 'Automated';

        return view('services.identity.validation', compact('history', 'price', 'providerLabel', 'validationMode'));
    }

    /**
     * Handle Validation Verification (Manual Admin Review or Robosttech API)
     */
    public function verifyValidation(Request $request)
    {
        $expectsJson = $request->expectsJson() || $request->ajax() || $request->wantsJson();

        $request->validate([
            'number' => ['required', 'string', 'max:120'],
            'mode' => ['nullable', 'string', 'in:submit,status'],
            'validation_reason' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $mode = $request->input('mode', 'submit');
        $user = Auth::user();
        $ninNumber = trim((string) $request->number);
        $reason = trim((string) $request->input('validation_reason', 'NIN Validation'));
        $validationMode = \App\Models\SystemSetting::get('nin_validation_mode', 'auto');

        // Status check mode
        if ($mode === 'status') {
            $existing = VerificationResult::where(function ($query) use ($ninNumber) {
                    $query->where('identifier', $ninNumber)
                          ->orWhere('reference_id', $ninNumber);
                })
                ->whereIn('service_type', ['validation', 'nin_validation'])
                // Owner only: records with no owner are never shown to a
                // regular user, and sync below must never refund a caller
                // who does not own the record (P0-28).
                ->where('user_id', $user->id)
                ->latest()
                ->first();

            $rawProvider = strtolower((string) ($existing ? ($existing->getRawOriginal('provider_name') ?? $existing->provider_name) : ''));
            $providerIdent = $rawProvider;
            $exData = $existing?->response_data ?? [];

            $dvProvider = CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->first();
            $robostProvider = CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();
            $hasDv = $this->hasDataVerifyCredentials($dvProvider);
            $hasRobost = $this->hasRobosttechCredentials($robostProvider);

            $isManualMode = ($validationMode === 'manual');
            $hasApiEngine = ($hasDv || $hasRobost);
            $recordIsExplicitlyManual = $existing && in_array($rawProvider, ['admin_manual', 'manual reporting', 'manual vetting', 'manual admin review'], true);

            // If system is explicitly in manual mode, OR if no API credentials exist and record was created for manual vetting
            $isManualRecord = $isManualMode || (!$hasApiEngine && $recordIsExplicitlyManual);

            if ($isManualRecord) {
                if (!$existing) {
                    return response()->json([
                        'status' => false,
                        'message' => 'No validation request found with NIN/Reference: ' . $ninNumber . '. Please check the number or submit a new request.'
                    ]);
                }

                $readableStatus = match($existing->canonical()) {
                    'successful' => 'Validated / Successful',
                    'failed' => 'Rejected / Failed',
                    default => 'Under Review / In Progress'
                };

                return response()->json([
                    'status' => true,
                    'message' => 'Validation status retrieved.',
                    'data' => [
                        'nin' => $existing->identifier,
                        'reference_id' => $existing->reference_id,
                        'status' => $existing->canonical() ?? $existing->status,
                        'status_label' => $readableStatus,
                        'can_print_slip' => $existing->isSuccessful(),
                        'slip_page_url' => route('services.nin', ['nin' => $existing->identifier]),
                        'validation_reason' => $exData['validation_reason'] ?? 'NIN Validation',
                        'note' => $this->plainStatusNote($existing->status, 'Validated successfully.', 'Validation was not successful.', 'Your application is currently being reviewed.'),
                        'submitted_at' => $existing->created_at->format('M d, Y H:i:s'),
                        'updated_at' => $existing->updated_at->format('M d, Y H:i:s'),
                    ],
                    'result_id' => $existing->id
                ]);
            }

            $dvProvider = CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->first();
            $robostProvider = CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();
            $hasDv = $this->hasDataVerifyCredentials($dvProvider);
            $hasRobost = $this->hasRobosttechCredentials($robostProvider);

            $isRobostRecord = str_contains($providerIdent, 'robosttech') 
                || str_contains(strtolower((string)($exData['service_mode'] ?? '')), 'robosttech') 
                || ($validationMode === 'robosttech' && !str_contains($providerIdent, 'dataverify'));

            $checkDv = function () use (&$existing, $dvProvider, $ninNumber, $user, &$exData): bool {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $txId = $exData['transaction_id'] ?? $exData['api_response']['transaction_id'] ?? null;
                    $ninToQuery = $existing->identifier ?: ($exData['nin'] ?? $ninNumber);

                    $statusRes = $dvClient->checkNinValidationStatus($ninToQuery, $txId);

                    if ($statusRes['ok'] || !empty($statusRes['data'])) {
                        $exData['dataverify_last_status'] = $statusRes['data'];
                        if ($statusRes['status'] === 'successful') {
                            $existing->status = 'successful';
                            $existing->admin_note = 'Validated successfully.';
                        } elseif ($statusRes['status'] === 'failed') {
                            $existing->status = 'failed';
                            $existing->admin_note = 'Validation was not successful.';
                            if (empty($exData['refunded']) && (int) $existing->user_id === (int) $user->id) {
                                $refundAmount = (float) ($exData['amount_paid'] ?? VerificationPrice::first()->validation_price ?? 700);
                                $wallet = app(WalletService::class);
                                $ref = $wallet->refundForVerification($user, $refundAmount, 'NIN Validation Failed: ' . $existing->admin_note, $existing);
                                if ($ref) {
                                    $exData['refunded'] = true;
                                    $exData['refunded_amount'] = $refundAmount;
                                    $exData['refunded_at'] = now()->toDateTimeString();
                                }
                            }
                        }
                        $existing->response_data = $exData;
                        $existing->save();
                        return in_array($existing->status, ['successful', 'failed'], true);
                    }
                } catch (\Throwable $e) {
                    Log::warning('DataVerify validation status check error: ' . $e->getMessage());
                }
                return false;
            };

            $checkRobost = function () use (&$existing, $robostProvider, $ninNumber, $user, &$exData): bool {
                try {
                    $robostKey = $this->getRobosttechApiKey($robostProvider);
                    $apiCenter = ApiCenter::first();
                    $endpoint = $this->resolveRobostEndpoint(
                        (string) ($apiCenter?->robosttech_endpoint_validation ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                        'validation_status'
                    );
                    $ninToQuery = $existing ? ($exData['nin'] ?? $existing->identifier) : $ninNumber;
                    $apiRes = Http::timeout(25)->withHeaders([
                        'api-key' => $robostKey,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json'
                    ])->post($endpoint, [
                        'nin' => $ninToQuery,
                    ]);

                    if ($apiRes->successful()) {
                        $apiData = $apiRes->json();
                        $classified = is_array($apiData)
                            ? \App\Services\Verification\EvidenceGate::classifyJob($apiData) : 'pending';
                        $isSuccess = $classified === 'successful';
                        $isInProgress = $classified === 'pending';
                        $isFailed = $classified === 'failed';

                        if ($existing) {
                            $exData['robosttech_last_status'] = $apiData;
                            if ($isSuccess) {
                                $existing->status = 'successful';
                                $existing->admin_note = 'Validated successfully.';
                            } elseif ($isFailed) {
                                $existing->admin_note = 'Validation was not successful.';
                                // Owner ruling 2026-12-08: switch to the
                                // alternate provider before calling it failed.
                                if (app(\App\Services\Verification\ProviderFailoverService::class)->tryFailover($existing)) {
                                    $existing->refresh();
                                    $exData = $existing->response_data ?? [];
                                    $exData['robosttech_last_status'] = $apiData;
                                } else {
                                    $existing->status = 'failed';
                                    if (empty($exData['refunded']) && (int) $existing->user_id === (int) $user->id) {
                                        $refundAmount = (float) ($exData['amount_paid'] ?? VerificationPrice::first()->validation_price ?? 700);
                                        $wallet = app(WalletService::class);
                                        $ref = $wallet->refundForVerification($user, $refundAmount, 'NIN Validation Rejected (API): ' . $existing->admin_note, $existing);
                                        if ($ref) {
                                            $exData['refunded'] = true;
                                            $exData['refunded_amount'] = $refundAmount;
                                            $exData['refunded_at'] = now()->toDateTimeString();
                                        }
                                    }
                                }
                            }
                            $existing->response_data = $exData;
                            $existing->save();
                            return in_array($existing->status, ['successful', 'failed'], true);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Robosttech validation status check error: ' . $e->getMessage());
                }
                return false;
            };

            // Poll only the provider that received the job (P1-35);
            // terminal records are never re-polled (P1-36).
            if ($existing && $existing->isPendingLike()) {
                if ($isRobostRecord) {
                    $hasRobost && $checkRobost();
                } elseif ($isDvRecord ?? false) {
                    $hasDv && $checkDv();
                }
            }

            if (!$existing) {
                return response()->json([
                    'status' => false,
                    'message' => 'No validation request found with NIN/Reference: ' . $ninNumber . '. Please check the number or submit a new request.'
                ]);
            }

            $readableStatus = match($existing->canonical()) {
                'successful' => 'Validated / Successful',
                'failed' => 'Rejected / Failed',
                default => 'Under Review / In Progress'
            };

            $existingData = $existing->response_data ?? [];

            return response()->json([
                'status' => true,
                'message' => 'Validation status retrieved.',
                'data' => [
                    'nin' => $existing->identifier,
                    'reference_id' => $existing->reference_id,
                    'status' => $existing->canonical() ?? $existing->status,
                    'status_label' => $readableStatus,
                    'can_print_slip' => $existing->isSuccessful(),
                    'slip_page_url' => route('services.nin', ['nin' => $existing->identifier]),
                    'validation_reason' => $existingData['validation_reason'] ?? 'NIN Validation',
                    'note' => $this->plainStatusNote($existing->status, 'Validated successfully.', 'Validation was not successful.', 'Your application is currently being processed. Check back in less than 24 hours.'),
                    'submitted_at' => $existing->created_at->format('M d, Y H:i:s'),
                    'updated_at' => $existing->updated_at->format('M d, Y H:i:s'),
                ],
                'result_id' => $existing->id
            ]);
        }

        // Mode: Submit new validation request
        [$duplicateResponse, $submitClaim] = $this->duplicateSubmitGuard($request, $user, 'validation', $ninNumber, $expectsJson);
        if ($duplicateResponse) {
            return $duplicateResponse;
        }
        $firstVPrice = VerificationPrice::first();
        $defaultValPrice = ($firstVPrice && (float) $firstVPrice->validation_price > 0)
            ? (float) $firstVPrice->validation_price
            : 500.0;
        $userPrice = $user ? (float) $user->getDeveloperApiPrice('developer_api_nin_validation_price', $defaultValPrice) : $defaultValPrice;
        $price = $userPrice > 0 ? $userPrice : $defaultValPrice;
        $price = \App\Services\Pricing\PriceResolverService::resolve($user, 'validation_price', $price);
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Document Validation (' . $ninNumber . ')', 'VAL');
        if (!$debit['ok']) {
            if ($expectsJson) {
                return response()->json(['status' => false, 'message' => $debit['message']]);
            }
            return back()->withErrors(['number' => $debit['message']])->withInput();
        }

        try {
            $referenceId = 'VAL-' . strtoupper(bin2hex(random_bytes(4)));
            $failedSubmitRecord = null;
            // Pending record first (P2-02): debit is never orphaned.
            $this->completeSubmitClaim($submitClaim ?? null, $referenceId);
            VerificationResult::create([
                'user_id' => $user->id, 'service_type' => 'validation',
                'identifier' => $ninNumber, 'provider_name' => 'Pending Submission',
                'status' => 'pending', 'reference_id' => $referenceId,
                'admin_note' => 'Submission in progress.',
                'response_data' => ['nin' => $ninNumber, 'validation_reason' => $reason, 'amount_paid' => (float) $price, 'wallet_transaction_id' => $debit['txId']],
            ]);

            if (in_array($validationMode, ['robosttech', 'api', 'dataverify', 'auto'], true)) {
                // Map reason to official validation categories
                $normalizedValidationType = match(strtolower($reason)) {
                    'sim_validation', 'sim', 'sim card', 'sim validation', 'sim card validation' => 'sim_validation',
                    'bank_validation', 'bank', 'bvn', 'bvn validation', 'bank validation' => 'bank_validation',
                    'modification_validation', 'modification', 'data modification', 'name modification' => 'modification_validation',
                    'photographic_error', 'photo', 'photo error', 'photographic error' => 'photographic_error',
                    default => 'no_record_found'
                };

                $dvProvider = CustomApi::query()->whereIn('service_type', ['validation', 'nin_validation', 'nin_verification'])->where('status', true)->where(function ($q) {
                    $q->where('provider_identifier', 'dataverify')->orWhere('endpoint', 'like', '%dataverify%');
                })->first();

                $robostProvider = CustomApi::query()->whereIn('service_type', ['validation', 'nin_validation', 'nin_verification'])->where('status', true)->where(function ($q) {
                    $q->where('provider_identifier', 'robosttech')->orWhere('endpoint', 'like', '%robosttech%');
                })->first();

                $hasDv = $this->providerEnabledForNewSubmissions('dataverify', $this->hasDataVerifyCredentials($dvProvider));
                $hasRobost = $this->providerEnabledForNewSubmissions('robosttech', $this->hasRobosttechCredentials($robostProvider));

                $executeDataVerify = function () use ($dvProvider, $ninNumber, $normalizedValidationType, $reason, $user, $price, $request) {
                    $client = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $subRes = $client->submitNinValidation($ninNumber, $normalizedValidationType);
                    if (!$subRes['ok']) {
                        return [
                            'ok' => false,
                            'message' => $subRes['message'] ?: 'Validation submission failed.',
                            'data' => $subRes['data'] ?? [],
                        ];
                    }
                    $data = $subRes['data'];
                    $providerName = $dvProvider?->name ?: 'DataVerify';
                    return [
                        'ok' => true,
                        'provider_name' => $providerName,
                        'status' => 'waiting_for_review',
                        'admin_note' => 'Validation submitted and being processed.',
                        'data' => $data,
                        'response_data' => [
                            'nin' => $ninNumber,
                            'validation_reason' => $reason,
                            'validation_type' => $normalizedValidationType,
                            'transaction_id' => $subRes['transaction_id'] ?? null,
                            'user_name' => $user->fullname,
                            'user_email' => $user->email,
                            'user_phone' => $user->phone,
                            'remarks' => $request->input('remarks'),
                            'service_mode' => 'DataVerify API',
                            'amount_paid' => (float) $price,
                            'api_response' => $data,
                        ],
                    ];
                };

                $executeRobosttech = function () use ($robostProvider, $ninNumber, $reason, $user, $price, $request) {
                    $robostKey = $this->getRobosttechApiKey($robostProvider);
                    if ($robostKey === '') {
                        return [
                            'ok' => false,
                            'message' => 'Verification service is not configured.',
                            'data' => [],
                        ];
                    }

                    $apiCenter = ApiCenter::first();
                    $providerName = $robostProvider?->name ?: 'Robosttech';
                    $endpoint = $this->resolveRobostEndpoint(
                        (string) ($apiCenter?->robosttech_endpoint_validation ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                        'validation'
                    );

                    $headers = [
                        'api-key' => $robostKey,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json'
                    ];
                    // Follow Robosttech documentation: strictly 'nin'
                    $payload = [
                        'nin' => $ninNumber,
                    ];
                    if (!empty($reason)) {
                        $payload['validation_reason'] = $reason;
                    }

                    $response = Http::timeout(45)->withHeaders($headers)->post($endpoint, $payload);
                    $data = $response->json();
                    if (!$response->successful() || (is_array($data) && isset($data['success']) && $data['success'] === false)) {
                        $msg = (is_array($data) ? ($data['message'] ?? $data['detail'] ?? null) : null);
                        if (!is_string($msg) || $msg === '') {
                            // Some error payloads carry a nested array
                            // message; stripos() below needs a string.
                            $msg = 'Robosttech validation failed (HTTP ' . $response->status() . ')';
                        }

                        // Check duplicate / already exists
                        $isAlreadyExists = is_array($data) && (
                            stripos($msg, 'already exist') !== false ||
                            stripos($msg, 'already submit') !== false ||
                            stripos($msg, 'duplicate') !== false
                        );

                        if ($isAlreadyExists) {
                            return [
                                'ok' => true,
                                'provider_name' => $providerName,
                                'status' => 'waiting_for_review',
                                'admin_note' => 'Validation already submitted and being processed.',
                                'data' => $data ?: [],
                                'response_data' => [
                                    'nin' => $ninNumber,
                                    'validation_reason' => $reason,
                                    'user_name' => $user->fullname,
                                    'user_email' => $user->email,
                                    'user_phone' => $user->phone,
                                    'remarks' => $request->input('remarks'),
                                    'service_mode' => 'Automated Processing (Robosttech)',
                                    'amount_paid' => (float) $price,
                                    'api_response' => $data ?: ['message' => $msg],
                                ],
                            ];
                        }

                        return [
                            'ok' => false,
                            'message' => $msg,
                            'data' => is_array($data) ? $data : [],
                        ];
                    }

                    // Profile presence is not validation. Only a
                    // terminal job state at submit completes it.
                    $isCompleted = is_array($data)
                        && \App\Services\Verification\EvidenceGate::classifyJob($data) === 'successful';
                    $initialStatus = $isCompleted ? 'successful' : 'waiting_for_review';

                    return [
                        'ok' => true,
                        'provider_name' => $providerName,
                        'status' => $initialStatus,
                        'admin_note' => 'Validation submitted and being processed.',
                        'data' => $data,
                        'response_data' => [
                            'nin' => $ninNumber,
                            'validation_reason' => $reason,
                            'user_name' => $user->fullname,
                            'user_email' => $user->email,
                            'user_phone' => $user->phone,
                            'remarks' => $request->input('remarks'),
                            'service_mode' => 'Robosttech API',
                            'amount_paid' => (float) $price,
                            'api_response' => $data,
                        ],
                    ];
                };

                // Determine primary engine based on configuration and active credentials
                // Robosttech is the first choice for validation
                $primary = 'robosttech';
                if ($validationMode === 'robosttech') {
                    $primary = $hasRobost ? 'robosttech' : ($hasDv ? 'dataverify' : 'robosttech');
                } elseif ($validationMode === 'dataverify') {
                    $primary = $hasDv ? 'dataverify' : ($hasRobost ? 'robosttech' : 'dataverify');
                } else { // auto or api
                    if ($hasRobost) {
                        $primary = 'robosttech';
                    } elseif ($hasDv) {
                        $primary = 'dataverify';
                    } else {
                        $primary = 'robosttech';
                    }
                }

                $attempt = null;
                $primaryFailure = null;
                if ($primary === 'dataverify') {
                    if ($hasDv) {
                        $attempt = $executeDataVerify();
                    }
                    if ((!$attempt || !$attempt['ok']) && $hasRobost) {
                        Log::warning('DataVerify validation submission unsuccessful or missing key; failing over to Robosttech', [
                            'error' => $attempt['message'] ?? 'No credentials',
                            'nin' => $ninNumber,
                        ]);
                        $primaryFailure = $attempt['message'] ?? null;
                        $attempt = $executeRobosttech();
                    }
                } else { // primary === 'robosttech'
                    if ($hasRobost) {
                        $attempt = $executeRobosttech();
                    }
                    if ((!$attempt || !$attempt['ok']) && $hasDv) {
                        Log::warning('Robosttech validation submission unsuccessful or missing key; failing over to DataVerify', [
                            'error' => $attempt['message'] ?? 'No credentials',
                            'nin' => $ninNumber,
                        ]);
                        $primaryFailure = $attempt['message'] ?? null;
                        $attempt = $executeDataVerify();
                    }
                }

                if (!$attempt || !$attempt['ok']) {
                    $errorMsg = $attempt['message'] ?? 'Validation service is temporarily unavailable. Please try again shortly.';
                    // Owner ruling 2026-12-08: a paid submission that
                    // never reached a provider (for example because
                    // the provider balance is low) must still be
                    // visible to the admin as a failed transaction.
                    // The refund happens in the catch block, which
                    // also stamps this record once the money is back.
                    $failedSubmitRecord = VerificationResult::updateOrCreate(['reference_id' => $referenceId], [
                        'user_id' => $user->id,
                        'service_type' => 'validation',
                        'identifier' => $ninNumber,
                        'provider_name' => 'Failed Submission',
                        'status' => 'failed',
                        'reference_id' => $referenceId,
                        'admin_note' => 'Submission failed before processing.',
                        'response_data' => [
                            'nin' => $ninNumber,
                            'validation_reason' => $reason,
                            'service_mode' => 'Submission Failed',
                            'amount_paid' => (float) $price,
                            'wallet_transaction_id' => $debit['txId'],
                            'submit_failed' => true,
                            'failure_reason' => $errorMsg,
                            'primary_failure_reason' => $primaryFailure,
                            'failed_at' => now()->toDateTimeString(),
                        ],
                    ]);
                    throw new \Exception($errorMsg);
                }

                $providerName = $attempt['provider_name'];
                $initialStatus = $attempt['status'];
                $resPayload = $attempt['response_data'];
                $resPayload['wallet_transaction_id'] = $debit['txId'];
                $data = $attempt['data'];

                $result = VerificationResult::updateOrCreate(['reference_id' => $referenceId], [
                    'user_id' => $user->id,
                    'service_type' => 'validation',
                    'identifier' => $ninNumber,
                    'provider_name' => $providerName,
                    'status' => $initialStatus,
                    'reference_id' => $referenceId,
                    'admin_note' => $attempt['admin_note'],
                    'response_data' => $resPayload,
                ]);

                $wallet->markTransactionSuccess($debit['txId']);

                if ($expectsJson) {
                    return response()->json([
                        'status' => true,
                        'message' => 'Validation request submitted successfully. Your validation is now being processed.',
                        'data' => [
                            'nin' => $ninNumber,
                            'reference_id' => $referenceId,
                            'status' => $initialStatus,
                            'status_label' => $initialStatus === 'successful' ? 'Validated / Successful' : 'Processing',
                            'note' => $this->plainStatusNote($initialStatus, 'Validated successfully.', 'Validation was not successful.', 'Your validation is being processed.'),
                        ],
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                    ]);
                }

                return redirect()
                    ->route('services.validation')
                    ->with('status', 'Validation Submitted Successfully')
                    ->with('validation_result', $this->customerPayload($data))
                    ->with('validation_result_id', $result->id)
                    ->with('validation_reference_id', $result->reference_id);
            } else {
                // Manual Review Mode
                $resPayload = [
                    'nin' => $ninNumber,
                    'validation_reason' => $reason,
                    'user_name' => $user->fullname,
                    'user_email' => $user->email,
                    'user_phone' => $user->phone,
                    'remarks' => $request->input('remarks'),
                    'service_mode' => 'Manual Vetting',
                    'amount_paid' => (float) $price,
                    'wallet_transaction_id' => $debit['txId'],
                ];

                $result = VerificationResult::updateOrCreate(['reference_id' => $referenceId], [
                    'user_id' => $user->id,
                    'service_type' => 'validation',
                    'identifier' => $ninNumber,
                    'provider_name' => 'ADMIN_MANUAL',
                    'status' => 'waiting_for_review',
                    'reference_id' => $referenceId,
                    'admin_note' => 'Validation submitted and being processed.',
                    'response_data' => $resPayload,
                ]);

                $wallet->markTransactionSuccess($debit['txId']);

                if ($expectsJson) {
                    return response()->json([
                        'status' => true,
                        'message' => 'Validation request submitted successfully. You will see results under Validation Vault in less than 24 hours.',
                                                'data' => [
                            'nin' => $ninNumber,
                            'reference_id' => $referenceId,
                            'status' => 'waiting_for_review',
                            'status_label' => 'Under Review',
                            'note' => 'Your validation is being processed. Results are typically available in less than 24 hours.',
                        ],
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                    ]);
                }

                return redirect()
                    ->route('services.validation')
                    ->with('status', 'Validation request submitted successfully. Check Validation Vault in less than 24 hours.')
                    ->with('validation_result_id', $result->id)
                    ->with('validation_reference_id', $result->reference_id);
            }
        } catch (\Throwable $e) {
            $submitRefunded = $wallet->failAndRefund($user, (float) $price, 'Document Validation Failure', $debit['txId']);
            if ($submitRefunded && !empty($failedSubmitRecord)) {
                $failedData = $failedSubmitRecord->response_data ?? [];
                $failedData['refunded'] = true;
                $failedData['refunded_amount'] = (float) $price;
                $failedData['refunded_at'] = now()->toDateTimeString();
                $failedSubmitRecord->response_data = $failedData;
                $failedSubmitRecord->save();
            }
            if ($expectsJson) {
                return response()->json([
                    'status' => false,
                    'message' => $this->customerSafeMessage($e->getMessage(), 'We could not process this validation. Please try again shortly.'),
                ]);
            }

            return back()->withErrors(['number' => $this->customerSafeMessage($e->getMessage(), 'We could not process this validation. Please try again shortly.')])->withInput();
        }
    }

    /**
     * Display the IPE Clearance Index Page
     */
    public function clearanceIndex()
    {
        $history = VerificationResult::where('user_id', Auth::id())
                        ->whereIn('service_type', ['clearance', 'ipe_clearance', 'clearance_request', 'clearance_status'])
                        ->latest()
                        ->get();

        $price = \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'ipe_clearance_price', 700);
        $ipeMode = \App\Models\SystemSetting::get('ipe_clearance_mode', 'auto');

        $dvProvider = CustomApi::query()
            ->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])
            ->where('status', true)
            ->where(function ($q) {
                $q->where('provider_identifier', 'dataverify')->orWhere('endpoint', 'like', '%dataverify%');
            })
            ->first();

        $robostProvider = CustomApi::query()
            ->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])
            ->where('status', true)
            ->where(function ($q) {
                $q->where('provider_identifier', 'robosttech')->orWhere('endpoint', 'like', '%robosttech%');
            })
            ->first();

        // Band 1: DataVerify, Band 2: RobostTech
        $ipeProviders = collect();
        if ($dvProvider) {
            $ipeProviders->push($dvProvider);
        }
        if ($robostProvider) {
            $ipeProviders->push($robostProvider);
        }

        return view('services.identity.clearance', compact('history', 'price', 'ipeMode', 'ipeProviders', 'dvProvider', 'robostProvider'));
    }

    /**
     * Handle IPE Clearance Submission & Status Query (Manual Admin Processing, DataVerify API, or Robosttech API)
     */
    public function verifyClearance(Request $request)
    {
        $request->validate([
            'number' => ['required', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:150'],
            'mode' => ['nullable', 'string', 'in:submit,status'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'network_band' => ['nullable', 'string', 'max:50'],
            'api_provider_id' => ['nullable', 'string', 'max:50'],
            'band' => ['nullable', 'string', 'max:50'],
        ]);

        $mode = $request->input('mode', 'submit');
        $user = Auth::user();
        $trackingId = trim((string) ($request->input('tracking_id') ?: $request->input('number')));
        $category = trim((string) $request->input('category', 'In-processing Error'));
        $ipeClearanceMode = \App\Models\SystemSetting::get('ipe_clearance_mode', 'auto');
        if ($ipeClearanceMode === 'api') {
            $ipeClearanceMode = 'auto';
        }
        $wantsJson = $request->expectsJson() || $request->ajax() || $request->wantsJson();

        $dvProvider = CustomApi::query()->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])->where('status', true)->where(function ($q) {
            $q->where('provider_identifier', 'dataverify')->orWhere('endpoint', 'like', '%dataverify%');
        })->first();

        $robostProvider = CustomApi::query()->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])->where('status', true)->where(function ($q) {
            $q->where('provider_identifier', 'robosttech')->orWhere('endpoint', 'like', '%robosttech%');
        })->first();

        $hasDv = $this->hasDataVerifyCredentials($dvProvider);
        $hasRobost = $this->hasRobosttechCredentials($robostProvider);

        // Status check mode: retrieve existing review record and optionally sync from API
        if ($mode === 'status') {
            $existing = VerificationResult::where(function ($query) use ($trackingId) {
                    $query->where('identifier', $trackingId)
                          ->orWhere('reference_id', $trackingId);
                })
                ->whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request', 'clearance_status'])
                // Owner only: records with no owner are never shown to a
                // regular user, and sync below must never refund a caller
                // who does not own the record (P0-28).
                ->where('user_id', $user->id)
                ->latest()
                ->first();

            $rawProvider = strtolower((string) ($existing ? ($existing->getRawOriginal('provider_name') ?? $existing->provider_name) : ''));

            $checkDv = function () use (&$existing, $dvProvider, $trackingId, $user): bool {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $exData = $existing ? ($existing->response_data ?? []) : [];
                    $txId = $exData['transaction_id'] ?? null;
                    $dvRes = $dvClient->checkIpeClearanceStatus((string) ($existing->identifier ?: $trackingId), $txId);

                    if ($dvRes['ok'] ?? false) {
                        $apiData = $dvRes['data'] ?? [];
                        $newTid = \App\Models\VerificationResult::extractNewTrackingId($apiData, $trackingId)
                            ?: ($dvRes['new_tracking_id'] ?? null);

                        if ($existing) {
                            $exData['provider_last_status'] = $apiData;
                            if ($dvRes['status'] === 'successful') {
                                $existing->status = 'successful';
                                if ($newTid) {
                                    $exData['new_tracking_id'] = $newTid;
                                }
                                if (!empty($dvRes['new_nin'])) {
                                    $exData['new_nin'] = $dvRes['new_nin'];
                                }
                                $existing->admin_note = 'Cleared successfully.';
                            } elseif ($dvRes['status'] === 'failed') {
                                $existing->status = 'failed';
                                $existing->admin_note = 'Clearance was not successful.';
                                if (empty($exData['refunded']) && (int) $existing->user_id === (int) $user->id) {
                                    $refundAmount = (float) ($exData['amount_paid'] ?? VerificationPrice::first()->ipe_clearance_price ?? 700);
                                    $wallet = app(WalletService::class);
                                    $ref = $wallet->refundForVerification($user, $refundAmount, 'IPE Clearance Rejected: ' . $existing->admin_note, $existing);
                                    if ($ref) {
                                        $exData['refunded'] = true;
                                        $exData['refunded_amount'] = $refundAmount;
                                        $exData['refunded_at'] = now()->toDateTimeString();
                                    }
                                }
                            }
                            $existing->response_data = $exData;
                            $existing->save();
                            return in_array($existing->status, ['successful', 'failed'], true);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('DataVerify clearance status check error: ' . $e->getMessage());
                }
                return false;
            };

            $checkRobost = function () use (&$existing, $trackingId, $user): bool {
                $apiKey = $this->getRobosttechApiKey();
                if (!$apiKey) {
                    return false;
                }

                $apiCenter = ApiCenter::first();
                $customRobost = CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();

                try {
                    $endpoint = $this->resolveRobostEndpoint(
                        (string) ($apiCenter?->robosttech_endpoint_clearance_status ?: $customRobost?->endpoint ?: 'https://robosttech.com/api'),
                        'clearance_status'
                    );
                    // Strictly follow Robosttech clearance_status API documentation: payload {"tracking_id": "..."}
                    $apiRes = Http::timeout(25)->withHeaders([
                        'api-key' => $apiKey,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json'
                    ])->post($endpoint, [
                        'tracking_id' => (string) ($existing->identifier ?: $trackingId),
                    ]);

                    if ($apiRes->successful()) {
                        $apiData = $apiRes->json();
                        if (!is_array($apiData)) {
                            return false;
                        }
                        $apiStatus = strtolower((string) ($apiData['status'] ?? $apiData['data']['status'] ?? ''));
                        $newTid = \App\Models\VerificationResult::extractNewTrackingId($apiData, $trackingId);

                        if ($existing) {
                            $exData = $existing->response_data ?? [];
                            $exData['provider_last_status'] = $apiData;
                            // Cleared means a NEW tracking ID was issued.
                            // A bare status:true only means the API call
                            // worked; the original ID echoed back is not
                            // a clearance (2026-12-10, CLR-0FA45A74).
                            if (!empty($newTid)) {
                                $existing->status = 'successful';
                                $exData['new_tracking_id'] = $newTid;
                                $existing->admin_note = 'Cleared successfully.';
                            } elseif (in_array($apiStatus, ['failed', 'rejected'])) {
                                $existing->admin_note = 'Clearance was not successful.';
                                if (app(\App\Services\Verification\ProviderFailoverService::class)->tryFailover($existing)) {
                                    $existing->refresh();
                                    $exData = $existing->response_data ?? [];
                                } else {
                                    $existing->status = 'failed';
                                    if (empty($exData['refunded']) && (int) $existing->user_id === (int) $user->id) {
                                        $refundAmount = (float) ($exData['amount_paid'] ?? VerificationPrice::first()->ipe_clearance_price ?? 700);
                                        $wallet = app(WalletService::class);
                                        $ref = $wallet->refundForVerification($user, $refundAmount, 'IPE Clearance Rejected: ' . $existing->admin_note, $existing);
                                        if ($ref) {
                                            $exData['refunded'] = true;
                                            $exData['refunded_amount'] = $refundAmount;
                                            $exData['refunded_at'] = now()->toDateTimeString();
                                        }
                                    }
                                }
                            }
                            $existing->response_data = $exData;
                            $existing->save();
                            return in_array($existing->status, ['successful', 'failed'], true);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Clearance status check error: ' . $e->getMessage());
                }
                return false;
            };

            if ($existing && $existing->isPendingLike()) {
                $exData = $existing->response_data ?? [];
                $isDvRecord = str_contains($rawProvider, 'dataverify')
                    || str_contains(strtolower((string)($exData['service_mode'] ?? '')), 'dataverify');
                $isRobostRecord = str_contains($rawProvider, 'robosttech')
                    || str_contains(strtolower((string)($exData['service_mode'] ?? '')), 'robosttech');
                if ($isDvRecord) { $hasDv && $checkDv(); }
                elseif ($isRobostRecord) { $hasRobost && $checkRobost(); }
            }

            if (!$existing) {
                if ($wantsJson) {
                    return response()->json([
                        'status' => false,
                        'message' => 'No clearance request found with Tracking ID: ' . $trackingId . '. Please verify the ID or submit a new request.'
                    ]);
                }
                return back()->with('error', 'No clearance request found with Tracking ID: ' . $trackingId . '. Please verify the ID or submit a new request.')->withInput();
            }

            $readableStatus = match($existing->canonical()) {
                'successful' => 'Cleared / Successful',
                'failed' => 'Rejected / Failed',
                default => 'Processing Application'
            };

            $existingData = $existing->response_data ?? [];
            $resolvedNewTid = $existing->resolved_new_tracking_id ?? ($existingData['new_tracking_id'] ?? null);

            if (!$wantsJson) {
                return redirect()->route('services.clearance.report', $existing->id);
            }

            return response()->json([
                'status' => true,
                'message' => 'Clearance status retrieved.',
                'report_url' => route('services.clearance.report', $existing->id),
                'data' => [
                    'tracking_id' => $existing->identifier,
                    'new_tracking_id' => $resolvedNewTid,
                    'nin' => $existingData['nin'] ?? null,
                    'reference_id' => $existing->reference_id,
                    'status' => $existing->canonical() ?? $existing->status,
                    'status_label' => $readableStatus,
                    'category' => $existingData['category'] ?? 'In-processing Error',
                    'note' => $this->plainStatusNote($existing->status, 'Cleared successfully.', 'Clearance was not successful.', 'Your application is currently being processed. Check back in less than 24 hours.'),
                    'submitted_at' => $existing->created_at->format('M d, Y H:i:s'),
                    'updated_at' => $existing->updated_at->format('M d, Y H:i:s'),
                    'report_url' => route('services.clearance.report', $existing->id),
                ],
                'result_id' => $existing->id
            ]);
        }

        // Mode: Submit new clearance request
        [$duplicateResponse, $submitClaim] = $this->duplicateSubmitGuard($request, $user, 'ipe_clearance', $trackingId, $wantsJson);
        if ($duplicateResponse) {
            return $duplicateResponse;
        }
        $firstVPrice = VerificationPrice::first();
        $defaultClearPrice = ($firstVPrice && (float) $firstVPrice->ipe_clearance_price > 0)
            ? (float) $firstVPrice->ipe_clearance_price
            : 700.0;
        $userPrice = $user ? (float) $user->getDeveloperApiPrice('developer_api_ipe_clearance_price', $defaultClearPrice) : $defaultClearPrice;
        $price = $userPrice > 0 ? $userPrice : $defaultClearPrice;
        $price = \App\Services\Pricing\PriceResolverService::resolve($user, 'ipe_clearance_price', $price);
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'IPE Clearance Submission (' . $trackingId . ')', 'CLEAR');
        if (!$debit['ok']) {
            if ($wantsJson) {
                return response()->json(['status' => false, 'message' => $debit['message']]);
            }
            return back()->with('error', $debit['message'])->withInput();
        }

        try {
            $referenceId = 'CLR-' . strtoupper(bin2hex(random_bytes(4)));
            $failedSubmitRecord = null;
            $this->completeSubmitClaim($submitClaim ?? null, $referenceId);
            VerificationResult::create([
                'user_id' => $user->id, 'service_type' => 'ipe_clearance',
                'identifier' => $trackingId, 'provider_name' => 'Pending Submission',
                'status' => 'pending', 'reference_id' => $referenceId,
                'admin_note' => 'Submission in progress.',
                'response_data' => ['tracking_id' => $trackingId, 'category' => $category, 'amount_paid' => (float) $price, 'wallet_transaction_id' => $debit['txId']],
            ]);

            $executeDataVerify = function () use ($dvProvider, $trackingId, $category, $user, $price, $request) {
                $client = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                $subRes = $client->submitIpeClearance($trackingId);
                if (!($subRes['ok'] ?? false)) {
                    return [
                        'ok' => false,
                        'message' => $subRes['message'] ?: 'Clearance submission failed.',
                        'data' => $subRes['data'] ?? [],
                    ];
                }
                $data = $subRes['data'] ?? [];
                $newTid = \App\Models\VerificationResult::extractNewTrackingId($data, $trackingId);
                $isSuccess = !empty($newTid);
                $initialStatus = $isSuccess ? 'successful' : 'waiting_for_review';
                $providerName = $dvProvider?->name ?: 'DataVerify';

                return [
                    'ok' => true,
                    'provider_name' => $providerName,
                    'status' => $initialStatus,
                    'new_tracking_id' => $newTid,
                    'admin_note' => 'Clearance submitted and being processed.',
                    'data' => $data,
                    'response_data' => [
                        'tracking_id' => $trackingId,
                        'new_tracking_id' => $newTid,
                        'transaction_id' => $subRes['transaction_id'] ?? null,
                        'category' => $category,
                        'user_name' => $user->fullname,
                        'user_email' => $user->email,
                        'user_phone' => $user->phone,
                        'remarks' => $request->input('remarks'),
                        'service_mode' => 'Automated Processing (DataVerify)',
                        'amount_paid' => (float) $price,
                        'api_response' => $data,
                    ],
                ];
            };

            $executeRobosttech = function () use ($robostProvider, $trackingId, $category, $user, $price, $request) {
                $apiKey = $this->getRobosttechApiKey($robostProvider);
                if (!$apiKey) {
                    return [
                        'ok' => false,
                        'message' => 'Verification service is not configured.',
                        'data' => [],
                    ];
                }
                $apiCenter = ApiCenter::first();
                $endpoint = $this->resolveRobostEndpoint(
                    (string) ($apiCenter?->robosttech_endpoint_clearance ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                    'clearance'
                );
                try {
                    $headers = [
                        'api-key' => $apiKey,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ];
                    // Follow Robosttech IPE Clearance API documentation: strictly {"tracking_id": "..."}
                    $payload = [
                        'tracking_id' => $trackingId,
                    ];
                    $response = Http::timeout(30)->withHeaders($headers)->post($endpoint, $payload);
                    $apiData = $response->json();

                    if (!$response->successful()) {
                        $rawErr = (is_array($apiData) ? ($apiData['message'] ?? $apiData['detail'] ?? $apiData['error'] ?? null) : null)
                            ?: ('Robosttech clearance failed (HTTP ' . $response->status() . ')');

                        // Gracefully handle duplicate / already exists scenario per Robosttech Postman docs
                        $isAlreadyExists = is_array($apiData) && (
                            stripos($rawErr, 'already exist') !== false ||
                            stripos($rawErr, 'already submit') !== false ||
                            stripos($rawErr, 'duplicate') !== false
                        );

                        if ($isAlreadyExists) {
                            return [
                                'ok' => true,
                                'provider_name' => $robostProvider?->name ?: 'Robosttech',
                                'status' => 'waiting_for_review',
                                'new_tracking_id' => \App\Models\VerificationResult::extractNewTrackingId($apiData, $trackingId),
                                'admin_note' => 'Clearance already submitted and being processed.',
                                'data' => $apiData ?: [],
                                'response_data' => [
                                    'tracking_id' => $trackingId,
                                    'category' => $category,
                                    'user_name' => $user->fullname,
                                    'user_email' => $user->email,
                                    'user_phone' => $user->phone,
                                    'remarks' => $request->input('remarks'),
                                    'service_mode' => 'Automated Processing (Robosttech)',
                                    'amount_paid' => (float) $price,
                                    'api_response' => $apiData ?: ['message' => $rawErr],
                                ],
                            ];
                        }

                        return [
                            'ok' => false,
                            'message' => $rawErr,
                            'data' => is_array($apiData) ? $apiData : [],
                        ];
                    }

                    $newTid = \App\Models\VerificationResult::extractNewTrackingId($apiData, $trackingId);
                    $isSuccess = !empty($newTid);
                    $initialStatus = $isSuccess ? 'successful' : 'waiting_for_review';
                    $providerName = $robostProvider?->name ?: 'Robosttech';

                    return [
                        'ok' => true,
                        'provider_name' => $providerName,
                        'status' => $initialStatus,
                        'new_tracking_id' => $newTid,
                        'admin_note' => 'Clearance submitted and being processed.',
                        'data' => $apiData,
                        'response_data' => [
                            'tracking_id' => $trackingId,
                            'new_tracking_id' => $newTid,
                            'category' => $category,
                            'user_name' => $user->fullname,
                            'user_email' => $user->email,
                            'user_phone' => $user->phone,
                            'remarks' => $request->input('remarks'),
                            'service_mode' => 'Automated Processing (Robosttech)',
                            'amount_paid' => (float) $price,
                            'api_response' => $apiData,
                        ],
                    ];
                } catch (\Throwable $e) {
                    return [
                        'ok' => false,
                        'message' => 'Connection error while submitting your request. Please try again.',
                        'data' => [],
                    ];
                }
            };

            // New submissions respect the admin provider switch; the
            // status-check path above keeps fallback credentials so
            // existing jobs can still be polled.
            $hasDv = $this->providerEnabledForNewSubmissions('dataverify', $hasDv);
            $hasRobost = $this->providerEnabledForNewSubmissions('robosttech', $hasRobost);

            if (in_array($ipeClearanceMode, ['robosttech', 'api', 'dataverify', 'auto'], true)) {
                $chosenBandInput = strtolower(trim((string) (
                    $request->input('network_band') 
                    ?: $request->input('api_provider_id') 
                    ?: $request->input('band') 
                    ?: ''
                )));

                // Resolve requested primary: Band 1 = DataVerify, Band 2 = RobostTech
                $requestedPrimary = null;
                if (in_array($chosenBandInput, ['dataverify', 'band_1', 'band 1', '1'], true)) {
                    $requestedPrimary = 'dataverify';
                } elseif (in_array($chosenBandInput, ['robosttech', 'robost', 'band_2', 'band 2', '2'], true)) {
                    $requestedPrimary = 'robosttech';
                } elseif ($dvProvider && (string) $dvProvider->id === $chosenBandInput) {
                    $requestedPrimary = 'dataverify';
                } elseif ($robostProvider && (string) $robostProvider->id === $chosenBandInput) {
                    $requestedPrimary = 'robosttech';
                }

                if ($requestedPrimary === 'dataverify') {
                    $primary = 'dataverify';
                    $secondary = 'robosttech';
                } elseif ($requestedPrimary === 'robosttech') {
                    $primary = 'robosttech';
                    $secondary = 'dataverify';
                } else {
                    // Smart Routing & Automatic Failover (default)
                    if ($ipeClearanceMode === 'robosttech') {
                        $primary = $hasRobost ? 'robosttech' : ($hasDv ? 'dataverify' : 'robosttech');
                        $secondary = ($primary === 'robosttech') ? 'dataverify' : 'robosttech';
                    } elseif ($ipeClearanceMode === 'dataverify') {
                        $primary = $hasDv ? 'dataverify' : ($hasRobost ? 'robosttech' : 'dataverify');
                        $secondary = ($primary === 'dataverify') ? 'robosttech' : 'dataverify';
                    } else { // auto or api
                        $dvPriority = (int) ($dvProvider?->priority ?? 999);
                        $robostPriority = (int) ($robostProvider?->priority ?? 999);
                        if ($dvPriority < $robostPriority) {
                            $primary = $hasDv ? 'dataverify' : ($hasRobost ? 'robosttech' : 'dataverify');
                            $secondary = ($primary === 'dataverify') ? 'robosttech' : 'dataverify';
                        } else {
                            $primary = $hasRobost ? 'robosttech' : ($hasDv ? 'dataverify' : 'robosttech');
                            $secondary = ($primary === 'robosttech') ? 'dataverify' : 'robosttech';
                        }
                    }
                }

                $attempt = null;
                $failedOver = false;
                $failoverReason = null;

                $executeAttempt = function (string $providerKey) use ($executeDataVerify, $executeRobosttech, $hasDv, $hasRobost) {
                    if ($providerKey === 'dataverify') {
                        if (!$hasDv) {
                            return ['ok' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
                        }
                        return $executeDataVerify();
                    } else {
                        if (!$hasRobost) {
                            return ['ok' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.'];
                        }
                        return $executeRobosttech();
                    }
                };

                // 1. Primary Attempt
                try {
                    $attempt = $executeAttempt($primary);
                } catch (\Throwable $e) {
                    Log::warning("Primary IPE clearance provider ({$primary}) attempt threw exception: " . $e->getMessage());
                    $attempt = ['ok' => false, 'message' => $this->customerSafeMessage($e->getMessage())];
                }

                // 2. Smart Failover: If primary failed, seamlessly try secondary
                if (!$attempt || !($attempt['ok'] ?? false)) {
                    $failoverReason = $attempt['message'] ?? 'Primary gateway connection timeout or rejection';
                    Log::warning("Primary IPE clearance gateway ({$primary}) failed; executing smart failover to ({$secondary})", [
                        'primary' => $primary,
                        'secondary' => $secondary,
                        'tracking_id' => $trackingId,
                        'reason' => $failoverReason,
                    ]);

                    try {
                        $secondaryAttempt = $executeAttempt($secondary);
                        if ($secondaryAttempt && ($secondaryAttempt['ok'] ?? false)) {
                            $attempt = $secondaryAttempt;
                            $failedOver = true;
                        } elseif ($secondaryAttempt && !empty($secondaryAttempt['message'])) {
                            $attempt = $secondaryAttempt;
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Secondary IPE failover provider ({$secondary}) threw exception: " . $e->getMessage());
                    }
                }

                if (!$attempt || !($attempt['ok'] ?? false)) {
                    $errorMsg = $attempt['message'] ?? 'Clearance service is temporarily unavailable. Please try again later.';
                    $cleanErr = preg_replace('/robosttech|dataverify|vuvaa/i', 'Gateway', (string) $errorMsg);
                    // Owner ruling 2026-12-08: same admin visibility
                    // for clearance submissions that never reached a
                    // provider. Raw reasons stay internal (admin
                    // only); the customer sees the cleaned message.
                    $failedSubmitRecord = VerificationResult::updateOrCreate(['reference_id' => $referenceId], [
                        'user_id' => $user->id,
                        'service_type' => 'ipe_clearance',
                        'identifier' => $trackingId,
                        'provider_name' => 'Failed Submission',
                        'status' => 'failed',
                        'reference_id' => $referenceId,
                        'admin_note' => 'Submission failed before processing.',
                        'response_data' => [
                            'tracking_id' => $trackingId,
                            'category' => $category,
                            'service_mode' => 'Submission Failed',
                            'amount_paid' => (float) $price,
                            'wallet_transaction_id' => $debit['txId'],
                            'submit_failed' => true,
                            'failure_reason' => $errorMsg,
                            'primary_failure_reason' => $failoverReason,
                            'failed_at' => now()->toDateTimeString(),
                        ],
                    ]);
                    throw new \Exception($cleanErr);
                }

                $providerName = $attempt['provider_name'];
                $initialStatus = $attempt['status'];
                $newTid = $attempt['new_tracking_id'];
                $resPayload = $attempt['response_data'];
                $resPayload['wallet_transaction_id'] = $debit['txId'];

                // Annotate user-facing Network Band
                $isDv = str_contains(strtolower($providerName), 'dataverify');
                $resPayload['network_band'] = $isDv ? 'Band 1' : 'Band 2';
                if ($failedOver) {
                    $resPayload['smart_failover'] = true;
                    $resPayload['primary_attempted'] = ($primary === 'dataverify') ? 'Band 1' : 'Band 2';
                    $resPayload['failover_reason'] = preg_replace('/robosttech|dataverify|vuvaa/i', 'Gateway', (string) $failoverReason);
                }

                $result = VerificationResult::updateOrCreate(['reference_id' => $referenceId], [
                    'user_id' => $user->id,
                    'service_type' => 'ipe_clearance',
                    'identifier' => $trackingId,
                    'provider_name' => $providerName,
                    'status' => $initialStatus,
                    'reference_id' => $referenceId,
                    'admin_note' => $attempt['admin_note'],
                    'response_data' => $resPayload,
                ]);

                $wallet->markTransactionSuccess($debit['txId']);

                if (!$wantsJson) {
                    return redirect()->route('services.clearance.report', $result->id)
                        ->with('status', 'Clearance request submitted successfully.');
                }

                return response()->json([
                    'status' => true,
                    'message' => 'Clearance request submitted successfully. Please check status under IPE Results in a few minutes.',
                    'report_url' => route('services.clearance.report', $result->id),
                    'data' => [
                        'tracking_id' => $trackingId,
                        'reference_id' => $referenceId,
                        'category' => $category,
                        'status' => $initialStatus,
                        'status_label' => ($initialStatus === 'successful') ? 'Cleared / Successful' : 'Processing Application',
                        'note' => $this->plainStatusNote($initialStatus, 'Cleared successfully.', 'Clearance was not successful.', 'Your clearance is being processed.'),
                        'new_tracking_id' => $newTid,
                        'report_url' => route('services.clearance.report', $result->id),
                    ],
                    'result_id' => $result->id
                ]);
            } else {
                // Manual Review Mode
                $payload = [
                    'tracking_id' => $trackingId,
                    'new_tracking_id' => null,
                    'category' => $category,
                    'user_name' => $user->fullname,
                    'user_email' => $user->email,
                    'user_phone' => $user->phone,
                    'remarks' => $request->input('remarks'),
                    'service_mode' => 'Verification Desk Review',
                    'amount_paid' => (float) $price,
                    'wallet_transaction_id' => $debit['txId'],
                ];

                $result = VerificationResult::updateOrCreate(['reference_id' => $referenceId], [
                    'user_id' => $user->id,
                    'service_type' => 'ipe_clearance',
                    'identifier' => $trackingId,
                    'provider_name' => 'ADMIN_MANUAL',
                    'status' => 'waiting_for_review',
                    'reference_id' => $referenceId,
                    'admin_note' => 'Clearance submitted and being processed.',
                    'response_data' => $payload,
                ]);

                $wallet->markTransactionSuccess($debit['txId']);

                if (!$wantsJson) {
                    return redirect()->route('services.clearance.report', $result->id)
                        ->with('status', 'Clearance request submitted successfully. You will see results under IPE Results in less than 24 hours.');
                }

                return response()->json([
                    'status' => true,
                    'message' => 'Clearance request submitted successfully. You will see results under IPE Results in less than 24 hours.',
                    'report_url' => route('services.clearance.report', $result->id),
                    'data' => [
                        'tracking_id' => $trackingId,
                        'reference_id' => $referenceId,
                        'category' => $category,
                        'status' => 'waiting_for_review',
                        'status_label' => 'Under Review',
                        'note' => 'Your clearance is being processed. Results are typically available in less than 24 hours.',
                    ],
                    'result_id' => $result->id
                ]);
            }
        } catch (\Throwable $e) {
            $submitRefunded = $wallet->failAndRefund($user, (float) $price, 'IPE Clearance Submission Failure', $debit['txId']);
            if ($submitRefunded && !empty($failedSubmitRecord)) {
                $failedData = $failedSubmitRecord->response_data ?? [];
                $failedData['refunded'] = true;
                $failedData['refunded_amount'] = (float) $price;
                $failedData['refunded_at'] = now()->toDateTimeString();
                $failedSubmitRecord->response_data = $failedData;
                $failedSubmitRecord->save();
            }
            $msg = $this->customerSafeMessage($e->getMessage(), 'We could not process this submission. Please try again shortly.');
            if ($wantsJson) {
                return response()->json(['status' => false, 'message' => $msg]);
            }
            return back()->with('error', $msg)->withInput();
        }
    }

    /**
     * Display the Personalization Index Page
     */
    public function personalizationIndex()
    {
        $history = VerificationResult::where('user_id', Auth::id())
                        ->where('service_type', 'personalization')
                        ->latest()
                        ->get();

        $price = \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'personalization_price', 100);

        return view('services.identity.personalization', compact('history', 'price'));
    }

    /**
     * Handle Personalization Verification (SmartSwitch, Band 1 / RobostTech, Band 2 / DataVerify)
     */
    public function verifyPersonalization(Request $request)
    {
        $request->validate([
            'tracking_id' => ['required_without:number', 'string', 'max:50', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'number' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9\-_]+$/'],
            'mode' => ['nullable', 'string', 'in:submit,status'],
            'band' => ['nullable', 'string', 'in:auto,smartswitch,band_1,band_2,robosttech,dataverify'],
            'network_band' => ['nullable', 'string', 'in:auto,smartswitch,band_1,band_2,robosttech,dataverify'],
            'api_provider_id' => ['nullable', 'integer'],
            'result_id' => ['nullable', 'integer'],
        ]);

        $user = Auth::user();
        $apiCenter = ApiCenter::first();

        $dvProvider = CustomApi::query()->whereIn('service_type', ['personalization', 'nin_verification'])->where('status', true)->where(function ($q) {
            $q->where('provider_identifier', 'dataverify')->orWhere('endpoint', 'like', '%dataverify%');
        })->first();

        $robostProvider = CustomApi::query()->whereIn('service_type', ['personalization', 'nin_verification'])->where('status', true)->where(function ($q) {
            $q->where('provider_identifier', 'robosttech')->orWhere('endpoint', 'like', '%robosttech%');
        })->first();

        $hasDv = $this->hasDataVerifyCredentials($dvProvider);
        $hasRobost = $this->hasRobosttechCredentials($robostProvider);

        if (!$hasRobost && !$hasDv) {
            throw new \App\Exceptions\ServiceNotConfiguredException('Personalization service is currently unavailable. Please configure API credentials in Admin Settings.');
        }

        $trackingId = trim((string) ($request->tracking_id ?: $request->number));
        $isStatusCheck = $request->input('mode') === 'status' || $request->input('action') === 'status';

        // Resolve chosen network band
        $rawBand = strtolower(trim((string) ($request->input('network_band') ?: $request->input('band') ?: $request->input('provider') ?: 'auto')));
        if ($request->filled('api_provider_id')) {
            $chosenProv = CustomApi::find($request->input('api_provider_id'));
            if ($chosenProv) {
                $ident = strtolower((string) ($chosenProv->provider_identifier ?: $chosenProv->name));
                $rawBand = str_contains($ident, 'dataverify') ? 'band_2' : 'band_1';
            }
        }

        // STATUS CHECK / POLLING MODE (Free - does not debit wallet)
        if ($isStatusCheck) {
            $result = null;
            if ($request->filled('result_id')) {
                // The record named by result_id must be this user's own
                // personalization record for this exact tracking ID. A
                // mismatched record is refused outright, never synced with
                // another tracking ID's result (P0-27).
                $result = VerificationResult::where('user_id', $user->id)
                    ->where('id', $request->result_id)
                    ->where('service_type', 'personalization')
                    ->first();
                if ($result && strtoupper(trim((string) $result->identifier)) !== strtoupper($trackingId)) {
                    $result = null;
                }
                if (!$result) {
                    return response()->json([
                        'status' => false,
                        'message' => 'No personalization submission found for Tracking ID ' . $trackingId,
                    ], 404);
                }
            } else {
                $result = VerificationResult::where('user_id', $user->id)
                    ->where('service_type', 'personalization')
                    ->where('identifier', $trackingId)
                    ->latest()
                    ->first();
            }

            if (!$result) {
                return response()->json([
                    'status' => false,
                    'message' => 'No personalization submission found for Tracking ID ' . $trackingId,
                ], 404);
            }

            $trackingId = (string) $result->identifier;
            $currentData = is_array($result->response_data) ? $result->response_data : [];
            $rawProvider = strtolower((string) ($result->getRawOriginal('provider_name') ?? $result->provider_name ?? ''));
            $isDvRecord = str_contains($rawProvider, 'dataverify') 
                || str_contains(strtolower((string)($currentData['provider_name'] ?? '')), 'dataverify') 
                || strtolower((string)($currentData['network_band'] ?? '')) === 'band 2';

            $checkDv = function () use (&$result, $dvProvider, $trackingId, &$currentData): bool {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $txId = $currentData['transaction_id'] ?? null;
                    $dvRes = $dvClient->checkPersonalizationStatus($trackingId, $txId);
                    if ($dvRes['ok'] ?? false) {
                        $apiData = $dvRes['data'] ?? [];
                        $mergedData = array_merge($currentData, is_array($apiData) ? $apiData : []);
                        if (!empty($dvRes['nin'])) {
                            $mergedData['nin'] = $dvRes['nin'];
                        }
                        if (!empty($dvRes['user_data'])) {
                            $mergedData['user_data'] = $dvRes['user_data'];
                            foreach (['firstname', 'first_name', 'lastname', 'last_name', 'middlename', 'middle_name', 'dob', 'birthdate', 'gender', 'sex', 'photo', 'image', 'photo_base64', 'photoBase64', 'nin', 'phone', 'telephoneno'] as $f) {
                                if (isset($dvRes['user_data'][$f]) && (!isset($mergedData[$f]) || $mergedData[$f] === '')) {
                                    $mergedData[$f] = $dvRes['user_data'][$f];
                                }
                            }
                        }
                        if (!empty($dvRes['pdf_base64'])) {
                            $mergedData['pdf_base64'] = $dvRes['pdf_base64'];
                        }

                        if ($dvRes['status'] === 'successful') {
                            $result->status = 'successful';
                            $result->admin_note = 'Personalization completed.';
                        } elseif ($dvRes['status'] === 'failed') {
                            $result->status = 'failed';
                            $result->admin_note = 'Personalization was not successful.';
                        } else {
                            $result->status = 'pending';
                            $result->admin_note = 'Personalization is in progress.';
                        }
                        $result->response_data = $mergedData;
                        $result->save();
                        return true;
                    }
                } catch (\Throwable $e) {
                    Log::warning('DataVerify personalization status check error: ' . $e->getMessage());
                }
                return false;
            };

            $checkRobost = function () use (&$result, $robostProvider, $apiCenter, $trackingId, &$currentData): bool {
                try {
                    $apiKey = $this->getRobosttechApiKey($robostProvider);
                    if ($apiKey === '') {
                        return false;
                    }
                    $endpoint = $this->resolveRobostEndpoint(
                        (string) ($apiCenter?->robosttech_endpoint_personalization ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                        'personalization_status'
                    );
                    $headers = [
                        'api-key' => $apiKey,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ];
                    $response = Http::timeout(35)->withHeaders($headers)->post($endpoint, [
                        'tracking_id' => $trackingId,
                        'number' => $trackingId,
                    ]);

                    if ($response->successful()) {
                        $apiData = $response->json();
                        $rawReqStatus = $apiData['request_status'] ?? $apiData['data']['request_status'] ?? null;
                        if (!$rawReqStatus && is_string($apiData['status'] ?? null)) {
                            $rawReqStatus = $apiData['status'];
                        }
                        if (!$rawReqStatus && is_string($apiData['data']['status'] ?? null)) {
                            $rawReqStatus = $apiData['data']['status'];
                        }
                        $resStatus = strtolower(trim((string) $rawReqStatus));

                        // Personalisation keeps the same tracking ID
                        // and returns a printable NIN slip. Done on
                        // terminal success plus slip evidence only.
                        $classification = \App\Services\Verification\EvidenceGate::classifyPersonalization(is_array($apiData) ? $apiData : []);
                        $isFailed = $classification === 'failed';
                        $isCompleted = $classification === 'successful';

                        $mergedData = array_merge($currentData, is_array($apiData) ? $apiData : []);

                        $userData = $apiData['user_data'] ?? $apiData['data']['user_data'] ?? $apiData['data'] ?? [];
                        if (is_array($userData)) {
                            $mergedData['user_data'] = $userData;
                            foreach (['firstname', 'first_name', 'lastname', 'last_name', 'middlename', 'middle_name', 'dob', 'birthdate', 'gender', 'sex', 'photo', 'image', 'photo_base64', 'photoBase64', 'nin', 'phone', 'telephoneno'] as $f) {
                                if (isset($userData[$f]) && (!isset($mergedData[$f]) || $mergedData[$f] === '')) {
                                    $mergedData[$f] = $userData[$f];
                                }
                            }
                        }

                        $nin = $apiData['nin'] ?? $apiData['data']['nin'] ?? ($userData['nin'] ?? null);
                        if ($nin) {
                            $mergedData['nin'] = $nin;
                        }

                        $pdfBase64 = $apiData['pdf_base64'] ?? $apiData['data']['pdf_base64'] ?? ($userData['pdf_base64'] ?? null);
                        if (!empty($pdfBase64)) {
                            $mergedData['pdf_base64'] = $pdfBase64;
                        }

                        if ($isCompleted) {
                            $result->status = 'successful';
                            $result->admin_note = 'Personalization completed.';
                        } elseif ($isFailed) {
                            $result->status = 'failed';
                            $result->admin_note = 'Personalization was not successful.';
                        } else {
                            $result->status = 'pending';
                            $result->admin_note = 'Personalization is in progress.';
                        }

                        $result->response_data = $mergedData;
                        $result->save();
                        return true;
                    }
                } catch (\Throwable $e) {
                    Log::warning('Robosttech personalization status check error: ' . $e->getMessage());
                }
                return false;
            };

            // Poll only the submitting provider; terminal records
            // are never re-polled or flipped (P1-35/P1-36).
            if ($result->isPendingLike()) {
                $isRobostRecord = str_contains($rawProvider, 'robosttech')
                    || str_contains(strtolower((string)($currentData['service_mode'] ?? '')), 'robosttech');
                if ($isDvRecord) { $hasDv && $checkDv(); }
                elseif ($isRobostRecord) { $hasRobost && $checkRobost(); }
            }

            // Terminal failure refunds the exact debit (D5: no
            // provider terms on file keep the money). Exactly once:
            // the wallet refund path is idempotent and the record is
            // stamped only after a verified credit (P1-12).
            $refundNote = '';
            $result->refresh();
            $currentData = is_array($result->response_data) ? $result->response_data : [];
            if ($result->status === 'failed' && empty($currentData['refunded'])) {
                $refundAmount = (float) ($currentData['amount_paid'] ?? 0);
                if ($refundAmount <= 0 && !empty($currentData['wallet_transaction_id'])) {
                    $debitTx = \App\Models\Transaction::where('transaction_id', $currentData['wallet_transaction_id'])->first();
                    if ($debitTx) {
                        $refundAmount = round((float) $debitTx->balance_before - (float) $debitTx->balance_after, 2);
                    }
                }
                if ($refundAmount > 0) {
                    $refunded = app(WalletService::class)->refundForVerification($user, $refundAmount, 'Personalization Failed', $result);
                    if ($refunded) {
                        $currentData['refunded'] = true;
                        $currentData['refunded_amount'] = $refundAmount;
                        $currentData['refunded_at'] = now()->toDateTimeString();
                        $result->response_data = $currentData;
                        $result->save();
                        $refundNote = ' Your wallet has been refunded.';
                    } else {
                        $refundNote = ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.';
                    }
                }
            }

            $currentData = is_array($result->response_data) ? $result->response_data : [];
            $cleanMsg = $this->plainStatusNote($result->status, 'Personalization completed.', 'Personalization was not successful.', 'Personalization is in progress.') . $refundNote;

            return response()->json([
                'status' => true,
                'request_status' => $result->isSuccessful() ? 'completed' : ($result->isFailed() ? 'failed' : 'pending'),
                'is_completed' => $result->isSuccessful(),
                'is_pending' => in_array($result->status, ['pending', 'waiting_for_review', 'processing']),
                'is_failed' => $result->isFailed(),
                'message' => $cleanMsg,
                'nin' => $currentData['nin'] ?? null,
                'user_data' => $this->customerPayload($currentData['user_data'] ?? null),
                'data' => $this->customerPayload($currentData),
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'tracking_id' => $trackingId,
                'report_url' => route('services.personalization.report', $result->id),
                'slips' => [
                    'regular' => route('services.nin.slip', ['id' => $result->id, 'type' => 'regular_slip', 'print' => 1]),
                    'premium' => route('services.nin.slip', ['id' => $result->id, 'type' => 'premium_slip', 'print' => 1]),
                    'standard' => route('services.nin.slip', ['id' => $result->id, 'type' => 'standard_slip', 'print' => 1]),
                    'pdf_download' => route('services.nin.slip', ['id' => $result->id, 'type' => 'regular_slip', 'download' => 1]),
                ]
            ]);
        }

        // SUBMIT MODE (charged on submission; terminal failure refunds, D5)
        [$duplicateResponse, $submitClaim] = $this->duplicateSubmitGuard($request, $user, 'personalization', $trackingId, true);
        if ($duplicateResponse) {
            return $duplicateResponse;
        }
        $price = \App\Services\Pricing\PriceResolverService::resolve(Auth::user(), 'personalization_price', 100);

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Personalization', 'PERS');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $executeRobosttech = function () use ($robostProvider, $apiCenter, $trackingId, $debit) {
                $apiKey = $this->getRobosttechApiKey($robostProvider);
                if ($apiKey === '') {
                    return ['ok' => false, 'message' => 'Verification service is not configured.'];
                }
                $endpoint = $this->resolveRobostEndpoint(
                    (string) ($apiCenter?->robosttech_endpoint_personalization ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
                    'personalization'
                );
                $headers = [
                    'api-key' => $apiKey,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ];
                $response = Http::timeout(45)->withHeaders($headers)->post($endpoint, [
                    'tracking_id' => $trackingId,
                    'number' => $trackingId,
                ]);

                $payload = $response->json();
                // Provider error payloads sometimes carry the message as a
                // nested array; stripos() needs a string (2026-12-10).
                $payloadMessage = is_array($payload) && is_string($payload['message'] ?? null) ? $payload['message'] : '';
                $isAlreadyExists = !$response->successful() && is_array($payload) && (
                    ($payload['exist'] ?? false) === true
                    || stripos($payloadMessage, 'already exist') !== false
                    || stripos($payloadMessage, 'already submit') !== false
                    || stripos($payloadMessage, 'duplicate') !== false
                    || stripos($payloadMessage, 'in progress') !== false
                );

                if ($response->successful() || $isAlreadyExists) {
                    $data = is_array($payload) ? $payload : [];
                    $data['_transaction_id'] = $debit['txId'];
                    $data['network_band'] = 'Band 1';
                    $data['provider_name'] = 'Robosttech';

                    $rawReqStatus = $data['request_status'] ?? $data['data']['request_status'] ?? null;
                    if (!$rawReqStatus && is_string($data['status'] ?? null)) {
                        $rawReqStatus = $data['status'];
                    }
                    if (!$rawReqStatus && is_string($data['data']['status'] ?? null)) {
                        $rawReqStatus = $data['data']['status'];
                    }
                    $resStatus = strtolower(trim((string) $rawReqStatus));

                    // Same slip-evidence gate as status checks:
                    // echoed NIN/name alone never completes.
                    $classification = \App\Services\Verification\EvidenceGate::classifyPersonalization($data);
                    $isCompleted = $classification === 'successful';
                    $isFailed = $classification === 'failed' && !$isAlreadyExists;
                    $initialStatus = $isCompleted ? 'successful' : ($isFailed ? 'failed' : 'pending');

                    return [
                        'ok' => true,
                        'provider_name' => 'Robosttech',
                        'network_band' => 'Band 1',
                        'status' => $initialStatus,
                        'is_completed' => $isCompleted,
                        'is_pending' => $initialStatus === 'pending',
                        'is_failed' => $initialStatus === 'failed',
                        'data' => $data,
                        'admin_note' => $isCompleted ? 'Personalization completed.' : 'Personalization submitted and being processed.',
                    ];
                }

                $rawMsg = (is_array($payload) ? ($payload['message'] ?? $payload['detail'] ?? null) : null);
                if (!is_string($rawMsg) || $rawMsg === '') {
                    $rawMsg = 'Robosttech submission failed (HTTP ' . $response->status() . ')';
                }
                return ['ok' => false, 'message' => $rawMsg];
            };

            $executeDataVerify = function () use ($dvProvider, $trackingId, $debit) {
                $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                $subRes = $dvClient->submitPersonalization($trackingId);
                if (!($subRes['ok'] ?? false)) {
                    return [
                        'ok' => false,
                        'message' => $subRes['message'] ?: 'Personalization submission failed.',
                    ];
                }

                $data = is_array($subRes['data']) ? $subRes['data'] : [];
                $data['_transaction_id'] = $debit['txId'];
                $data['transaction_id'] = $subRes['transaction_id'] ?? null;
                $data['network_band'] = 'Band 2';
                $data['provider_name'] = 'DataVerify';

                return [
                    'ok' => true,
                    'provider_name' => 'DataVerify',
                    'network_band' => 'Band 2',
                    'status' => 'pending',
                    'is_completed' => false,
                    'is_pending' => true,
                    'is_failed' => false,
                    'data' => $data,
                    'admin_note' => 'Personalization submitted and being processed.',
                ];
            };

            // SmartSwitch Routing between Band 1 and Band 2. A provider
            // the admin switched off takes no new submissions, even if
            // fallback credentials still exist or its band was picked;
            // status checks above keep polling existing jobs.
            $canRobost = $this->providerEnabledForNewSubmissions('robosttech', $hasRobost);
            $canDv = $this->providerEnabledForNewSubmissions('dataverify', $hasDv);
            $attempt = null;
            if (($rawBand === 'band_1' || $rawBand === 'robosttech') && $canRobost) {
                $attempt = $executeRobosttech();
            } elseif (($rawBand === 'band_2' || $rawBand === 'dataverify') && $canDv) {
                $attempt = $executeDataVerify();
            } else {
                // SmartSwitch (Auto): Try Band 1 (Robosttech) first, fail over to Band 2 (DataVerify)
                if ($canRobost) {
                    $attempt = $executeRobosttech();
                }
                if ((!$attempt || !$attempt['ok']) && $canDv) {
                    Log::warning('Personalization Band 1 (Robosttech) unsuccessful or missing credentials; SmartSwitch failing over to Band 2 (DataVerify)', [
                        'error' => $attempt['message'] ?? 'No credentials',
                        'tracking_id' => $trackingId,
                    ]);
                    $attempt = $executeDataVerify();
                }
            }

            if ($attempt && $attempt['ok']) {
                $data = $attempt['data'] ?? [];
                $initialStatus = $attempt['status'] ?? 'pending';
                $providerName = $attempt['provider_name'] ?? 'Robosttech';

                $userData = $data['user_data'] ?? $data['data']['user_data'] ?? $data['data'] ?? [];
                if (is_array($userData)) {
                    $data['user_data'] = $userData;
                    foreach (['firstname', 'first_name', 'lastname', 'last_name', 'middlename', 'middle_name', 'dob', 'birthdate', 'gender', 'sex', 'photo', 'image', 'photo_base64', 'photoBase64', 'nin', 'phone', 'telephoneno'] as $f) {
                        if (isset($userData[$f]) && (!isset($data[$f]) || $data[$f] === '')) {
                            $data[$f] = $userData[$f];
                        }
                    }
                }

                $nin = $data['nin'] ?? $data['data']['nin'] ?? ($userData['nin'] ?? null);
                if ($nin) {
                    $data['nin'] = $nin;
                }

                $pdfBase64 = $data['pdf_base64'] ?? $data['data']['pdf_base64'] ?? ($userData['pdf_base64'] ?? null);
                if (!empty($pdfBase64)) {
                    $data['pdf_base64'] = $pdfBase64;
                }

                $data['wallet_transaction_id'] = $debit['txId'];
                $data['amount_paid'] = (float) $price;
                $result = $this->storeResult($user, 'personalization', $trackingId, $providerName, $data);
                $result->status = $initialStatus;
                $result->admin_note = $attempt['admin_note'] ?? 'Personalization request submitted.';
                $result->save();

                if ($initialStatus === 'failed') {
                    $refund = $wallet->failAndRefundDetailed($user, (float) $price, 'Personalization Failed', $debit['txId']);
                    if ($refund['ok']) {
                        $data['refunded'] = true;
                        $data['refunded_amount'] = (float) $price;
                        $data['refunded_at'] = now()->toDateTimeString();
                        $result->response_data = $data;
                        $result->save();
                    }
                    $failNote = $refund['ok']
                        ? ' Your wallet has been refunded.'
                        : ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.';
                    return response()->json([
                        'status' => false,
                        'request_status' => 'failed',
                        'is_completed' => false,
                        'is_pending' => false,
                        'is_failed' => true,
                        'refunded' => $refund['ok'],
                        'message' => 'Personalization could not be completed for this Tracking ID.' . $failNote,
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                        'tracking_id' => $trackingId,
                    ]);
                }

                $wallet->markTransactionSuccess($debit['txId']);

                $reportUrl = route('services.personalization.report', $result->id);
                $cleanMsg = $this->plainStatusNote($initialStatus, 'Personalization completed.', 'Personalization was not successful.', 'Personalization request submitted successfully. It is now being processed.');

                return response()->json([
                    'status' => true,
                    'request_status' => $initialStatus === 'successful' ? 'completed' : ($initialStatus === 'failed' ? 'failed' : 'pending'),
                    'is_completed' => $initialStatus === 'successful',
                    'is_pending' => $initialStatus === 'pending',
                    'is_failed' => $initialStatus === 'failed',
                    'message' => $cleanMsg,
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id,
                    'reference_id' => $result->reference_id,
                    'tracking_id' => $trackingId,
                    'report_url' => $reportUrl,
                    'slips' => [
                        'regular' => route('services.nin.slip', ['id' => $result->id, 'type' => 'regular_slip', 'print' => 1]),
                        'premium' => route('services.nin.slip', ['id' => $result->id, 'type' => 'premium_slip', 'print' => 1]),
                        'standard' => route('services.nin.slip', ['id' => $result->id, 'type' => 'standard_slip', 'print' => 1]),
                        'pdf_download' => route('services.nin.slip', ['id' => $result->id, 'type' => 'regular_slip', 'download' => 1]),
                    ]
                ]);
            }

            $failMsg = $attempt['message'] ?? null;
            throw new \Exception($this->customerSafeMessage(is_string($failMsg) ? $failMsg : '', 'Personalization submission failed. Please try again shortly.'));
        } catch (\Throwable $e) {
            $refund = $wallet->failAndRefundDetailed($user, (float) $price, 'Personalization', $debit['txId']);
            Log::warning('Personalization submission failed', ['error' => $e->getMessage()]);
            $msg = $this->customerSafeMessage($e->getMessage(), 'Personalization submission failed. Please try again shortly.');
            $msg .= $refund['ok']
                ? ' Your wallet has been refunded; please try again or contact support.'
                : ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.';
            return response()->json(['status' => false, 'refunded' => $refund['ok'], 'message' => $msg]);
        }
    }

    /**
     * Handle International Passport Verification
     */
    public function verifyPassport(Request $request)
    {
        $request->validate([
            'mode' => ['required', 'string', 'in:sync,image'],
            'number' => ['required_if:mode,sync', 'nullable', 'string'],
            'last_name' => ['required_if:mode,sync', 'nullable', 'string'],
            'image' => ['required_if:mode,image', 'nullable', 'string'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('passport_verification_price', 500);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'passport_verification')->where('status', true)->first();
        }

        if ($request->mode === 'sync' && ($r = $this->speedmapDelegate($request,$provider,'passport',['passport_number'=>$request->number],'passport_verification',(string)$request->number))) return $r;
        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Passport verification.');
        }

        $headers = is_array($provider->headers) ? $provider->headers : [];
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'International Passport Verification', 'PASSPORT');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            if ($request->mode === 'sync') {
                $endpoint = $provider->endpoint; // Default or Sync endpoint
                $response = $http->post($endpoint, [
                    'number' => $request->number,
                    'last_name' => $request->last_name,
                ]);
            } else {
                // Image mode uses a different endpoint usually, but we'll try to deduce or use a variation
                // Based on user docs, it's /national_passport_image
                $endpoint = str_replace('national_passport', 'national_passport_image', $provider->endpoint);
                $response = $http->post($endpoint, [
                    'image' => $request->image,
                    'customer_reference' => 'PASS-REF-' . time(),
                    'customer_name' => $user->fullname ?? $user->username ?? 'Customer',
                ]);
            }

            if ($response->successful() && isset($response['status']) && $response['status'] === true && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $result = $this->storeResult($user, 'passport_verification', $request->number ?? 'IMAGE_OCR', $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Passport Record Verified',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['detail'] ?? $response['message'] ?? 'Passport details not found.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'International Passport Verification', $debit['txId']);

            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    public function resolveRobostEndpoint(string $configured, string $path): string
    {
        $configured = trim($configured);
        $path = ltrim(trim($path), '/');

        if ($configured === '') {
            return 'https://robosttech.com/api/' . $path;
        }

        $trimmed = rtrim($configured, '/');

        if (str_ends_with(strtolower($trimmed), '/' . strtolower($path))) {
            return $trimmed;
        }

        $knownActions = [
            'nin_verify',
            'nin_phone',
            'nin_demo',
            'validation_status',
            'validation',
            'clearance_status',
            'clearance',
            'personalization_status',
            'personalization',
            'balance',
        ];

        foreach ($knownActions as $action) {
            if (str_ends_with(strtolower($trimmed), '/' . $action)) {
                $trimmed = substr($trimmed, 0, -strlen('/' . $action));
                break;
            }
        }

        return rtrim($trimmed, '/') . '/' . $path;
    }

    public function getRobosttechApiKey(?CustomApi $provider = null): string
    {
        $key = trim((string) ($provider?->api_key ?? ''));
        if ($key !== '') {
            return $key;
        }

        $customRobost = CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();
        if ($customRobost && !empty($customRobost->api_key)) {
            return trim((string) $customRobost->api_key);
        }

        $apiCenter = ApiCenter::first();
        $acKey = trim((string) ($apiCenter?->robosttech_api_key ?? ''));
        if ($acKey !== '') {
            return $acKey;
        }

        $envKey = trim((string) (env('ROBOSTTECH_API_KEY') ?: config('services.robosttech.api_key') ?: ''));
        if ($envKey !== '') {
            return $envKey;
        }

        $settingKey = trim((string) (\App\Models\SystemSetting::get('robosttech_api_key', '')));
        if ($settingKey !== '') {
            return $settingKey;
        }

        $robostKey = trim((string) (\App\Models\SystemSetting::get('robost_api_key', '')));
        if ($robostKey !== '') {
            return $robostKey;
        }

        // No baked-in fallback: unconfigured means not configured.
        return '';
    }

    public function hasRobosttechCredentials(?CustomApi $provider = null): bool
    {
        return $this->getRobosttechApiKey($provider) !== '';
    }

    public function hasDataVerifyCredentials(?CustomApi $provider = null): bool
    {
        $key = trim((string) ($provider?->api_key ?? ''));
        if ($key !== '') {
            return true;
        }

        $customKey = trim((string) (CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->value('api_key') ?? ''));
        if ($customKey !== '') {
            return true;
        }

        $apiCenter = ApiCenter::first();
        $acKey = trim((string) ($apiCenter?->dataverify_api_key ?? ''));
        if ($acKey !== '') {
            return true;
        }

        $envKey = trim((string) (env('DATAVERIFY_API_KEY') ?: ''));
        if ($envKey !== '') {
            return true;
        }

        $settingKey = trim((string) (\App\Models\SystemSetting::get('dataverify_api_key', '')));
        return $settingKey !== '';
    }

    /**
     * Whether a provider may take NEW submissions.
     *
     * Credentials alone are not enablement: the fallback keys in
     * ApiCenter / system settings / env survive an admin switching the
     * provider row off, and new submissions must respect that switch
     * (2026-12-21: RobostTech row off for low balance, yet validation,
     * IPE and personalisation still tried it first). Status checks for
     * existing records deliberately do not use this guard, so jobs
     * already submitted to a switched-off provider can still be polled.
     * A provider with no row at all is a legacy settings-only setup and
     * stays enabled while it has credentials.
     */
    public function providerEnabledForNewSubmissions(string $identifier, bool $hasCredentials): bool
    {
        if (\App\Support\DeprecatedProviders::isDeprecatedIdentifier($identifier)) {
            return false;
        }
        if (!$hasCredentials) {
            return false;
        }
        $rows = CustomApi::where('provider_identifier', $identifier)->get(['status']);
        if ($rows->isEmpty()) {
            return true;
        }
        return $rows->contains(fn ($row) => (bool) $row->status);
    }

    public function preferredValidationProvider(): ?CustomApi
    {
        $mode = \App\Models\SystemSetting::get('nin_validation_mode', 'auto');
        if ($mode === 'api') {
            $mode = 'auto';
        }

        $valTypes = ['validation', 'nin_validation', 'nin_verification', 'nin', 'identity'];

        $dvProvider = CustomApi::query()
            ->whereIn('service_type', $valTypes)
            ->where('status', true)
            ->where(function ($q) {
                $q->where('provider_identifier', 'dataverify')
                  ->orWhere('endpoint', 'like', '%dataverify%');
            })
            ->orderBy('priority', 'asc')
            ->first();

        $robostProvider = CustomApi::query()
            ->whereIn('service_type', $valTypes)
            ->where('status', true)
            ->where(function ($q) {
                $q->where('provider_identifier', 'robosttech')
                  ->orWhere('endpoint', 'like', '%robosttech%');
            })
            ->orderBy('priority', 'asc')
            ->first();

        $hasDv = $this->hasDataVerifyCredentials($dvProvider);
        $hasRobost = $this->hasRobosttechCredentials($robostProvider);

        if ($mode === 'dataverify') {
            if ($dvProvider && $hasDv) {
                return $dvProvider;
            }
            if ($robostProvider && $hasRobost) {
                return $robostProvider;
            }
            return $dvProvider ?: $robostProvider;
        }

        if ($mode === 'robosttech') {
            if ($robostProvider && $hasRobost) {
                return $robostProvider;
            }
            if ($dvProvider && $hasDv) {
                return $dvProvider;
            }
            return $robostProvider ?: $dvProvider;
        }

        // Auto / API mode: prioritize Robosttech as first choice
        if ($hasRobost) {
            return $robostProvider ?: $dvProvider;
        }
        if ($hasDv) {
            return $dvProvider ?: $robostProvider;
        }

        return $dvProvider ?: $robostProvider ?: CustomApi::query()
            ->whereIn('service_type', $valTypes)
            ->where('status', true)
            ->orderBy('priority', 'asc')
            ->first();
    }


    /**
     * Display the Voters Card Verification Index Page
     */
    public function votersCardIndex()
    {
        $voterProviders = CustomApi::where('service_type', 'voters_card_verification')
                                ->where('status', true)
                                ->get();

        $history = VerificationResult::where('user_id', Auth::id())
                        ->where('service_type', 'voters_card_verification')
                        ->latest()
                        ->get();

        return view('services.identity.voters_card', compact('voterProviders', 'history'));
    }

    /**
     * Handle Voters Card Verification
     */
    public function verifyVotersCard(Request $request)
    {
        $request->validate([
            'number' => ['required', 'string'], // VIN
            'firstname' => ['required', 'string'],
            'lastname' => ['required', 'string'],
            'dob' => ['required', 'string', 'date_format:Y-m-d'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();
        $price = \App\Models\SystemSetting::get('voters_card_verification_price', 200);

        // Determine Provider
        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'voters_card_verification')->where('status', true)->first();
        }

        if ($r = $this->speedmapDelegate($request,$provider,'voters-card',['vin'=>$request->number],'voters_card_verification',$request->number)) return $r;
        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Voters Card verification.');
        }

        $endpoint = $provider->endpoint;
        // VerifyMe uses Path Params for VIN
        $url = rtrim($endpoint, '/') . '/' . $request->number;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Voters Card Verification', 'VOTER');
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) {
                $http = $http->withHeaders($headers);
            }

            $response = $http->post($url, [
                'firstname' => $request->firstname,
                'lastname' => $request->lastname,
                'dob' => $request->dob,
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === 'success' && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $result = $this->storeResult($user, 'voters_card_verification', $request->number, $provider->name, $data);
                $wallet->markTransactionSuccess($debit['txId']);

                return response()->json([
                    'status' => true,
                    'message' => 'Voters Card Verified',
                    'data' => $this->customerPayload($data),
                    'result_id' => $result->id
                ]);
            } else {
                throw new \Exception('Verification Failed: ' . ($response['message'] ?? 'Unable to retrieve voter record.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Voters Card Verification', $debit['txId']);
            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }



    // NIN verification methods consolidated into NINController




    /**
     * Display the Address Verification Index Page
     */
    public function addressIndex()
    {
        $addressProviders = CustomApi::where('service_type', 'address_verification')
                                    ->where('status', true)
                                    ->get();

        // Fetch recent requests for this user (using Transactions as proxy if no specific model exists)
        $recentRequests = Transaction::where('user_email', Auth::user()->email)
                                    ->where('order_type', 'like', '%Address Verification%')
                                    ->latest()
                                    ->take(10)
                                    ->get();

        $myResults = VerificationResult::where('user_id', Auth::id())
            ->where('service_type', 'address_verification')
            ->latest()
            ->get();

        return view('services.identity.address', compact('addressProviders', 'recentRequests', 'myResults'));
    }

    /**
     * Submit Address for Verification (VerifyMe)
     */
    public function submitAddressVerification(Request $request)
    {
        $request->validate([
            'street' => ['required', 'string'],
            'lga' => ['required', 'string'],
            'state' => ['required', 'string'],
            'landmark' => ['required', 'string'],
            'firstname' => ['required', 'string'],
            'lastname' => ['required', 'string'],
            'dob' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'idType' => ['required', 'in:BVN,NIN,KYC'],
            'idNumber' => ['required', 'string'],
            'api_provider_id' => ['nullable', 'exists:custom_apis,id']
        ]);

        $user = Auth::user();

        if ($request->filled('api_provider_id')) {
            $provider = CustomApi::find($request->api_provider_id);
        } else {
            $provider = CustomApi::where('service_type', 'address_verification')->where('status', true)->first();
        }

        if ($r=$this->stackapiDelegate($request,$provider,'address',fn($c)=>$c->submitAddress($request->all(),'ADDR-'.strtoupper(bin2hex(random_bytes(5)))),'address_verification',$request->phone)) return $r;
        if (!$provider || !$provider->status) {
            throw new \App\Exceptions\ServiceNotConfiguredException('No active provider for Address verification.');
        }

        $price = $provider->price ?? \App\Models\SystemSetting::get('address_verification_price', 1000);

        $endpoint = $provider->endpoint;
        $headers = is_array($provider->headers) ? $provider->headers : [];
        $reference = 'VMN_' . strtoupper(bin2hex(random_bytes(6)));
        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, (float) $price, 'Address Verification (Submitted)', 'ADDR', $reference);
        if (!$debit['ok']) {
            return response()->json(['status' => false, 'message' => $debit['message']]);
        }

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) { $http = $http->withHeaders($headers); }

            $response = $http->post($endpoint, [
                'reference' => $reference,
                'street' => $request->street,
                'lga' => $request->lga,
                'state' => $request->state,
                'landmark' => $request->landmark,
                'applicant' => [
                    'firstname' => $request->firstname,
                    'lastname' => $request->lastname,
                    'dob' => $request->dob,
                    'phone' => $request->phone,
                    'idType' => $request->idType,
                    'idNumber' => $request->idNumber,
                ]
            ]);

            if ($response->successful() && isset($response['status']) && $response['status'] === 'success' && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $result = $this->storeResult($user, 'address_verification', $reference, $provider->name, $response->json()['data'] ?? $response->json(), 'pending');

                return response()->json(['status' => true, 'message' => 'Address verification submitted. Reference: ' . $reference, 'result_id' => $result->id]);
            } else {
                throw new \Exception('Submission Failed: ' . ($response['message'] ?? 'Service unavailable.'));
            }
        } catch (\Exception $e) {
            $wallet->failAndRefund($user, (float) $price, 'Address Verification (Submitted)', $reference);
            return response()->json(['status' => false, 'message' => $this->customerSafeMessage($e->getMessage())]);
        }
    }

    /**
     * View Detailed Address Verification Status
     */
    public function viewAddressDetails($id)
    {
        $provider = CustomApi::where('service_type', 'address_verification')->where('status', true)->first();
        
        if (!$provider) {
            return redirect()->back()->with('error', 'Address verification is temporarily unavailable. Please try again shortly.');
        }

        $endpoint = rtrim($provider->endpoint, '/');
        // If the endpoint is the submission endpoint, we might need to adjust it to get the details endpoint
        // VerifyMe Details endpoint is usually https://vapi.verifyme.ng/v1/verifications/addresses/:id
        $baseUrl = str_replace('/addresses', '', $endpoint); 
        $url = $endpoint . '/' . $id;
        
        $headers = is_array($provider->headers) ? $provider->headers : [];

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) { $http = $http->withHeaders($headers); }

            $response = $http->get($url);

            if ($response->successful() && isset($response['status']) && $response['status'] === 'success' && \App\Services\Verification\EvidenceGate::lookupEvidence(is_array($response->json()) ? $response->json() : [])) {
                $data = $response->json()['data'];
                $data = $this->customerPayload($data);
                return view('services.identity.address_details', compact('data'));
            } else {
                return redirect()->back()->with('error', 'Could not retrieve verification details.');
            }
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gateway timeout.');
        }
    }

    /**
     * Get All Address Verifications
     */
    public function getAllAddressVerifications(Request $request)
    {
        $limit = $request->query('limit', 10);
        $offset = $request->query('offset', 0);

        $provider = CustomApi::where('service_type', 'address_verification')->where('status', true)->first();
        if (!$provider) {
            throw new \App\Exceptions\ServiceNotConfiguredException('Verification is temporarily unavailable. Please try again shortly.');
        }

        $endpoint = rtrim($provider->endpoint, '/');
        $url = $endpoint . "?limit={$limit}&offset={$offset}";
        $headers = is_array($provider->headers) ? $provider->headers : [];

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) { $http = $http->withHeaders($headers); }

            $response = $http->get($url);

            if ($response->successful()) {
                return response()->json($this->customerPayload($response->json()));
            } else {
                return response()->json(['status' => false, 'message' => 'Failed to fetch verifications.']);
            }
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Gateway timeout.']);
        }
    }

    /**
     * Cancel Address Verification
     */
    public function cancelAddressVerification($id)
    {
        $provider = CustomApi::where('service_type', 'address_verification')->where('status', true)->first();
        if (!$provider) {
            throw new \App\Exceptions\ServiceNotConfiguredException('Verification is temporarily unavailable. Please try again shortly.');
        }

        $endpoint = rtrim($provider->endpoint, '/');
        $url = $endpoint . '/' . $id;
        $headers = is_array($provider->headers) ? $provider->headers : [];

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) { $http = $http->withHeaders($headers); }

            $response = $http->delete($url);

            if ($response->successful()) {
                // Update local transaction status if exists
                Transaction::where('transaction_id', $id)->update(['status' => 'cancelled']);
                return response()->json(['status' => true, 'message' => 'Verification cancelled successfully.']);
            } else {
                return response()->json(['status' => false, 'message' => 'Failed to cancel verification or verification not found.'], 422);
            }
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'The cancellation could not be confirmed. Please check the status before trying again.'], 502);
        }
    }

    /**
     * Fetch Address By Identity (Marketplace)
     */
    public function fetchAddressByIdentity(Request $request)
    {
        $request->validate([
            'maxAddressAge' => 'required|string',
            'lastname'      => 'required|string',
            'firstname'     => 'required|string',
            'idNumber'      => 'required|string',
            'idType'        => 'required|string|in:FRSC,NIN',
        ]);

        $provider = CustomApi::where('service_type', 'address_verification')->where('status', true)->first();
        if (!$provider) {
            return response()->json(['status' => false, 'message' => 'Verification is temporarily unavailable. Please try again shortly.']);
        }

        $endpoint = rtrim($provider->endpoint, '/') . '/marketplace';
        $headers = is_array($provider->headers) ? $provider->headers : [];

        try {
            $http = Http::timeout(60);
            if (!empty($headers)) { $http = $http->withHeaders($headers); }

            $response = $http->post($endpoint, $request->only(['maxAddressAge', 'lastname', 'firstname', 'idNumber', 'idType']));

            if ($response->successful()) {
                return response()->json($this->customerPayload($response->json()));
            } else {
                return response()->json(['status' => false, 'message' => 'Address not found for this identity within specified period.']);
            }
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Gateway timeout.']);
        }
    }

    /**
     * Handle Address Verification Webhook
     */
    public function handleAddressWebhook(Request $request)
    {
        $raw = (string) $request->getContent();
        $ip = (string) $request->ip();

        $secret = \App\Models\SystemSetting::get('verifyme_webhook_secret', null);

        if (!$secret) {
            \Log::error('VerifyMe webhook secret not configured', ['ip' => $ip]);
            return response()->json(['status' => 'misconfigured'], 503);
        }

        $signature = $request->header('X-VerifyMe-Signature')
            ?? $request->header('X-Signature')
            ?? $request->header('VERIFYME_SIGNATURE')
            ?? $request->header('WEBHOOK_SIGNATURE');

        if (!$signature) {
            \Log::warning('VerifyMe webhook missing signature', ['ip' => $ip]);
            return response()->json(['status' => 'forbidden'], 403);
        }

        $sig = trim((string) $signature);
        $sig = str_contains($sig, '=') ? trim(explode('=', $sig, 2)[1]) : $sig;
        $h256 = hash_hmac('sha256', $raw, (string) $secret);
        $h512 = hash_hmac('sha512', $raw, (string) $secret);
        $sigAllowed = hash_equals($h256, $sig) || hash_equals($h512, $sig);

        if (!$sigAllowed) {
            \Log::warning('VerifyMe webhook invalid signature', ['ip' => $ip]);
            return response()->json(['status' => 'forbidden'], 403);
        }

        $ref = $request->input('data.reference');
        $status = (string) ($request->input('data.status.status') ?? 'unknown');

        if (!$ref) {
            return response()->json(['status' => 'received'], 200);
        }

        \Log::info('VerifyMe Address Webhook Received', [
            'reference' => $ref,
            'status' => $status,
            'ip' => $ip,
        ]);

        $normalized = strtolower($status);
        $txStatus = $normalized === 'completed' ? 'success' : 'pending';

        $transaction = Transaction::where('transaction_id', $ref)->first();
        if ($transaction) {
            $transaction->update([
                'status' => $txStatus,
            ]);
        }

        $result = VerificationResult::where('service_type', 'address_verification')
            ->where('identifier', $ref)
            ->latest()
            ->first();

        if ($result) {
            $payload = $request->input('data') ?? $request->all();
            $result->update([
                'status' => $txStatus === 'success' ? 'successful' : 'pending',
                'response_data' => $payload,
            ]);
        }

        return response()->json(['status' => 'received'], 200);
    }
}

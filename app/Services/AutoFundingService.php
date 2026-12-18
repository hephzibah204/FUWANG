<?php

namespace App\Services;

use App\Models\ApiCenter;
use App\Models\BankDetail;
use App\Models\User;
use App\Support\PaymentProviderCredentials;
use App\Support\PayvesselVirtualAccountPayload;
use App\Support\UserKycIdentifiers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AutoFundingService
{
    public function ensureAccounts(User $user, bool $force = false): array
    {
        $bankDetail = BankDetail::firstOrNew(['email' => $user->email]);
        $bankDetail->email = $user->email;

        $apiCenter = ApiCenter::first();

        if ($force) {
            $bankDetail->palmpay = null;
            $bankDetail->psb9 = null;
            $bankDetail->GTBank_account = null;
            $bankDetail->Moniepoint_account = null;
            $bankDetail->Wema_account = null;
            $bankDetail->Sterling_account = null;
            $bankDetail->account_reference = null;
        }

        $monnify = $this->ensureMonnifyAccounts($user, $bankDetail, $apiCenter);
        $payvessel = $this->ensurePayvesselAccount($user, $bankDetail, $apiCenter);
        $palmpay = $this->ensurePalmPayAccount($user, $bankDetail, $apiCenter);

        if ($bankDetail->isDirty()) {
            $bankDetail->save();
        }

        $accounts = $this->extractAccounts($bankDetail);
        $pending = (bool) (($monnify['pending'] ?? false) || ($payvessel['pending'] ?? false) || ($palmpay['pending'] ?? false));
        // Success only when an account can receive transfers now.
        return [
            'status' => $accounts !== [],
            'pending' => $pending,
            'message' => $accounts !== []
                ? 'Your bank transfer accounts are ready.'
                : ($pending
                    ? 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'
                    : 'Bank transfer accounts are not ready yet. Please try again later or use another funding method.'),
            'accounts' => $accounts,
            'providers' => [
                'monnify' => $monnify,
                'payvessel' => $payvessel,
                'palmpay' => $palmpay,
            ],
        ];
    }

    private function extractAccounts(BankDetail $detail): array
    {
        $map = [
            'palmpay' => ['label' => 'PalmPay', 'account' => $detail->palmpay, 'group' => 'palmpay', 'group_label' => 'PalmPay'],
            'psb9' => ['label' => '9PSB', 'account' => $detail->psb9, 'group' => 'payvessel', 'group_label' => '9PSB'],
            'GTBank_account' => ['label' => 'GTBank', 'account' => $detail->GTBank_account, 'group' => 'monnify', 'group_label' => 'GTBank'],
            'Moniepoint_account' => ['label' => 'Moniepoint', 'account' => $detail->Moniepoint_account, 'group' => 'monnify', 'group_label' => 'Moniepoint'],
            'Wema_account' => ['label' => 'Wema', 'account' => $detail->Wema_account, 'group' => 'monnify', 'group_label' => 'Wema'],
            'Sterling_account' => ['label' => 'Sterling', 'account' => $detail->Sterling_account, 'group' => 'monnify', 'group_label' => 'Sterling'],
        ];

        $accounts = [];
        foreach ($map as $key => $row) {
            if (! empty($row['account'])) {
                $accounts[] = [
                    'provider' => $key,
                    'provider_group' => $row['group'],
                    'provider_group_label' => $row['group_label'],
                    'bank' => $row['label'],
                    'accountNumber' => (string) $row['account'],
                    'accountName' => $detail->account_name ?: null,
                ];
            }
        }

        return $accounts;
    }

    private function ensurePayvesselAccount(User $user, BankDetail $detail, ?ApiCenter $apiCenter): array
    {
        if (! empty($detail->psb9)) {
            return ['ok' => true, 'skipped' => true];
        }

        $pv = PaymentProviderCredentials::payvessel($apiCenter);
        $endpoint = $pv['endpoint'];
        $apiKey = $pv['api_key'];
        $businessId = $pv['business_id'];

        if (! $endpoint || ! $apiKey) {
            return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
        }

        // PayVessel requires the verified NIN/BVN in the payload.
        $payload = PayvesselVirtualAccountPayload::build($user, $businessId);
        if ($payload === null) {
            return ['ok' => false, 'message' => 'Complete identity verification (BVN or NIN) first.'];
        }

        try {
            $res = Http::timeout(60)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'api-key' => $apiKey,
                    'api-secret' => $pv['secret_key'],
                ])
                ->post($endpoint, $payload);

            $data = $res->json();

            if (! $res->successful()) {
                Log::warning('PayVessel reserve account failed', ['status' => $res->status(), 'body' => $res->body()]);

                return ['ok' => false, 'message' => 'Your bank transfer account could not be created. Please try again later.'];
            }

            $acct = $data['data']['accountNumber']
                ?? $data['data']['account_number']
                ?? $data['accountNumber']
                ?? $data['account_number']
                ?? $data['bankAccounts'][0]['accountNumber']
                ?? null;

            $acctName = $data['data']['accountName']
                ?? $data['data']['account_name']
                ?? $data['accountName']
                ?? $data['account_name']
                ?? null;

            $explicitStatus = $data['data']['accountStatus'] ?? $data['data']['status'] ?? $data['bankAccounts'][0]['status'] ?? $data['accountStatus'] ?? null;
            $bodyStatus = $data['status'] ?? null;
            if ($explicitStatus === null && is_string($bodyStatus) && !in_array(strtolower($bodyStatus), ['success', 'successful', 'active', 'true'], true)) {
                $explicitStatus = $bodyStatus;
            }
            if ($acct && is_string($explicitStatus) && trim($explicitStatus) !== '' && !in_array(strtolower(trim($explicitStatus)), ['active', 'enabled', 'approved', 'live'], true)) {
                return ['ok' => false, 'pending' => true, 'message' => 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'];
            }

            if ($acct && trim((string) $acct) !== '') {
                $detail->psb9 = (string) $acct;
                if ($acctName && ! $detail->account_name) {
                    $detail->account_name = (string) $acctName;
                }

                return ['ok' => true];
            }

            return ['ok' => false, 'message' => 'Your bank transfer account is not ready yet. Please try again later.'];
        } catch (\Throwable $e) {
            Log::error('PayVessel reserve account exception', ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
        }
    }

    private function ensureMonnifyAccounts(User $user, BankDetail $detail, ?ApiCenter $apiCenter): array
    {
        if (! empty($detail->GTBank_account) || ! empty($detail->Wema_account) || ! empty($detail->Sterling_account) || ! empty($detail->Moniepoint_account)) {
            return ['ok' => true, 'skipped' => true];
        }

        $m = PaymentProviderCredentials::monnify($apiCenter);
        $apiKey = $m['api_key'];
        $secretKey = $m['secret_key'];
        $contractCode = $m['contract_code'];
        $authEndpoint = $m['endpoint_auth'];
        $reserveEndpoint = $m['endpoint_reserve'];

        if (! $apiKey || ! $secretKey || ! $contractCode) {
            return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
        }

        $kyc = UserKycIdentifiers::forPaymentKyc($user);
        if ($kyc['bvn'] === null && $kyc['nin'] === null) {
            return ['ok' => false, 'message' => 'Complete identity verification (BVN or NIN) first.'];
        }

        $accountReference = $detail->account_reference ?: ('FUWA-'.strtoupper(bin2hex(random_bytes(6))));
        $detail->account_reference = $accountReference;
        $detail->contract_code = $contractCode;
        $detail->currency_code = $detail->currency_code ?: 'NGN';

        try {
            $basic = base64_encode($apiKey.':'.$secretKey);
            $authRes = Http::timeout(45)->acceptJson()->withHeaders([
                'Authorization' => 'Basic '.$basic,
            ])->post($authEndpoint);

            $authData = $authRes->json();
            if (! $authRes->successful() || (isset($authData['requestSuccessful']) && $authData['requestSuccessful'] === false)) {
                Log::warning('Bank transfer accounts are not available right now.', ['status' => $authRes->status(), 'body' => $authRes->body()]);

                return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
            }

            $token = $authData['responseBody']['accessToken'] ?? $authData['responseBody']['token'] ?? null;
            if (! $token) {
                return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
            }

            $payload = [
                'accountReference' => $accountReference,
                'accountName' => $detail->account_name ?: ($user->fullname ?? $user->username ?? 'Fuwa Wallet'),
                'currencyCode' => 'NGN',
                'contractCode' => $contractCode,
                'customerEmail' => $user->email,
                'customerName' => $user->fullname ?? $user->username ?? $user->email,
                'getAllAvailableBanks' => true,
                'bvn' => $kyc['bvn'],
            ]; 

            $reserveRes = Http::timeout(60)
                ->acceptJson()
                ->asJson()
                ->withToken($token)
                ->post($reserveEndpoint, $payload);
            $reserveData = $reserveRes->json();

            if (! $reserveRes->successful() || (isset($reserveData['requestSuccessful']) && $reserveData['requestSuccessful'] === false)) {
                Log::warning('Your bank transfer account could not be created. Please try again later.', ['status' => $reserveRes->status(), 'body' => $reserveRes->body()]);
                $msg = is_array($reserveData) ? (string) ($reserveData['responseMessage'] ?? $reserveData['message'] ?? '') : '';
                $msg = trim($msg);

                return ['ok' => false, 'message' => $msg !== '' ? $msg : 'Your bank transfer account could not be created. Please try again later.'];
            }

            $responseBody = $reserveData['responseBody'] ?? $reserveData['data'] ?? $reserveData;
            $accounts = $responseBody['accounts'] ?? $responseBody['bankAccounts'] ?? $responseBody['reservedAccounts'] ?? [];

            $detail->account_name = $detail->account_name ?: ($responseBody['accountName'] ?? $payload['accountName']);
            $bodyStatus = strtolower(trim((string) ($responseBody['status'] ?? $responseBody['accountStatus'] ?? '')));
            $detail->status = $bodyStatus !== '' ? $bodyStatus : 'pending';

            $stored = 0;
            foreach ((array) $accounts as $acc) {
                if (!is_array($acc)) {
                    continue;
                }
                $bank = trim((string) ($acc['bankName'] ?? $acc['bank'] ?? ''));
                $acct = trim((string) ($acc['accountNumber'] ?? $acc['account_number'] ?? ''));
                $accountStatus = strtolower(trim((string) ($acc['status'] ?? $acc['accountStatus'] ?? $bodyStatus)));
                if ($acct === '' || $bank === '' || !in_array($accountStatus, ['active', 'enabled', 'approved', 'live'], true)) {
                    continue;
                }
                if (stripos($bank, 'GT') !== false) {
                    $detail->GTBank_account = $acct;
                    $stored++;
                } elseif (stripos($bank, 'WEMA') !== false) {
                    $detail->Wema_account = $acct;
                    $stored++;
                } elseif (stripos($bank, 'STERLING') !== false) {
                    $detail->Sterling_account = $acct;
                    $stored++;
                } elseif (stripos($bank, 'MONIEPOINT') !== false) {
                    $detail->Moniepoint_account = $acct;
                    $stored++;
                }
            }

            if ($stored === 0) {
                return ['ok' => false, 'pending' => $accounts !== [], 'message' => 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'];
            }

            return ['ok' => true];
        } catch (\Throwable $e) {
            Log::error('Monnify reserve exception', ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
        }
    }

    private function ensurePalmPayAccount(User $user, BankDetail $detail, ?ApiCenter $apiCenter): array
    {
        if (! empty($detail->palmpay)) {
            return ['ok' => true, 'skipped' => true];
        }

        $number = $user->number;
        if (! $number || ! preg_match('/^\d{11}$/', (string) $number)) {
            return ['ok' => false, 'message' => 'A valid phone number is required for a bank transfer account.'];
        }

        $apiKey = $apiCenter->paypoint_api_key ?? null;
        $secretKey = $apiCenter->paypoint_secret_key ?? null;
        $businessId = $apiCenter->paypoint_businessid ?? null;
        $endpoint = $apiCenter->paypoint_endpoint ?? null;

        if ((! $apiKey || ! $secretKey || ! $businessId || ! $endpoint) && Schema::hasTable('paypoint_details')) {
            $row = DB::table('paypoint_details')->first();
            if ($row) {
                $apiKey = $apiKey ?: ($row->paypoint_api_key ?? null);
                $secretKey = $secretKey ?: ($row->paypoint_secret_key ?? null);
                $businessId = $businessId ?: ($row->paypoint_businessid ?? null);
                $endpoint = $endpoint ?: ($row->paypoint_endpoint ?? null);
            }
        }

        if (! $apiKey || ! $secretKey || ! $businessId || ! $endpoint) {
            return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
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
                'Authorization' => 'Bearer '.$secretKey,
                'Content-Type' => 'application/json',
                'api-key' => $apiKey,
                    'api-secret' => $pv['secret_key'],
            ])->timeout(60)->post($endpoint, $payload);

            $data = $res->json();

            if (! $res->successful()) {
                Log::warning('PalmPay reserve account failed', ['status' => $res->status(), 'body' => $res->body()]);

                return ['ok' => false, 'message' => 'Your bank transfer account could not be created. Please try again later.'];
            }

            if (($data['status'] ?? null) !== 'success') {
                return ['ok' => false, 'message' => $data['message'] ?? 'Your bank transfer account could not be created. Please try again later.'];
            }

            $accountNumber = $data['bankAccounts'][0]['accountNumber'] ?? null;
            $accountStatus = strtolower(trim((string) ($data['bankAccounts'][0]['accountStatus'] ?? $data['bankAccounts'][0]['status'] ?? '')));
            if ($accountNumber && $accountStatus !== '' && !in_array($accountStatus, ['active', 'enabled', 'approved', 'live'], true)) {
                return ['ok' => false, 'pending' => true, 'message' => 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'];
            }
            if ($accountNumber && trim((string) $accountNumber) !== '') {
                $detail->palmpay = (string) $accountNumber;

                return ['ok' => true];
            }

            return ['ok' => false, 'message' => 'Your bank transfer account is not ready yet. Please try again later.'];
        } catch (\Throwable $e) {
            Log::error('PalmPay reserve account exception', ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
        }
    }
}

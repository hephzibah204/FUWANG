<?php

namespace App\Services\VirtualAccounts\Providers;

use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\VirtualAccounts\Dto\VirtualAccountCreationResult;
use App\Support\PaymentProviderCredentials;
use App\Support\PayvesselVirtualAccountPayload;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PayvesselVirtualAccountProvider extends AbstractHttpProvider
{
    public function name(): string
    {
        return 'payvessel';
    }

    public function supportsVirtualAccounts(): bool
    {
        $p = PaymentProviderCredentials::payvessel($this->getGatewayConfig('payvessel')['apiCenter']);

        return (bool) ($p['endpoint'] && $p['api_key']);
    }

    public function create(User $user): VirtualAccountCreationResult
    {
        $p = PaymentProviderCredentials::payvessel($this->getGatewayConfig('payvessel')['apiCenter']);
        $endpoint = $p['endpoint'];
        $apiKey = $p['api_key'];
        $businessId = $p['business_id'];

        if (!$endpoint || !$apiKey) {
            return new VirtualAccountCreationResult(false, gateway: 'payvessel', message: 'Bank transfer accounts are not available right now.');
        }

        // PayVessel requires the verified NIN/BVN in the payload.
        $payload = PayvesselVirtualAccountPayload::build($user, $businessId);
        if ($payload === null) {
            return new VirtualAccountCreationResult(false, gateway: 'payvessel', message: 'Complete identity verification (BVN or NIN) and try Load Accounts again.');
        }

        try {
            $res = Http::timeout(60)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'api-key' => $apiKey,
                    'api-secret' => $p['secret_key'],
                    'Accept' => 'application/json',
                ])
                ->post($endpoint, $payload);

            $json = $res->json();
            if (!$res->successful()) {
                Log::warning('PayVessel reserve account failed', ['status' => $res->status(), 'body' => $res->body()]);
                return new VirtualAccountCreationResult(false, gateway: 'payvessel', message: 'Your bank transfer account could not be created. Please try again later.');
            }

            $acct = $json['data']['accountNumber']
                ?? $json['data']['account_number']
                ?? $json['accountNumber']
                ?? $json['account_number']
                ?? $json['bankAccounts'][0]['accountNumber']
                ?? null;

            $acctName = $json['data']['accountName']
                ?? $json['data']['account_name']
                ?? $json['accountName']
                ?? $json['account_name']
                ?? null;

            if (!$acct || trim((string) $acct) === '') {
                return new VirtualAccountCreationResult(false, gateway: 'payvessel', message: 'Your bank transfer account is not ready yet. Please try again later.');
            }

            $bankName = trim((string) ($json['data']['bankName'] ?? $json['data']['bank_name'] ?? $json['bankAccounts'][0]['bankName'] ?? '9PSB'));
            $explicitStatus = $json['data']['accountStatus'] ?? $json['data']['status'] ?? $json['bankAccounts'][0]['status'] ?? $json['accountStatus'] ?? null;
            $bodyStatus = $json['status'] ?? null;
            if ($explicitStatus === null && is_string($bodyStatus) && !in_array(strtolower($bodyStatus), ['success', 'successful', 'active', 'true'], true)) {
                // A non-success body status is the provider status:
                // pending stays pending, failure is not an account.
                $explicitStatus = $bodyStatus;
            }
            $status = $this->accountStatus($explicitStatus, true, (string) $acct, $bankName);
            if ($status === 'failed') {
                return new VirtualAccountCreationResult(false, gateway: 'payvessel', message: 'Your bank transfer account could not be created. Please try again later.');
            }

            if ($status === 'active') {
                $detail = \App\Models\BankDetail::firstOrCreate(['email' => $user->email], [
                    'account_name' => $acctName ? (string) $acctName : ($user->fullname ?? $user->email),
                ]);
                $detail->psb9 = (string) $acct;
                $detail->save();
            }

            return new VirtualAccountCreationResult(
                true,
                gateway: 'payvessel',
                accountNumber: (string) $acct,
                bankName: $bankName !== '' ? $bankName : null,
                accountName: $acctName ? (string) $acctName : null,
                status: $status,
                meta: [
                    'business_id' => $businessId,
                ],
            );
        } catch (\Throwable $e) {
            Log::error('PayVessel virtual account exception', ['error' => $e->getMessage()]);
            return new VirtualAccountCreationResult(false, gateway: 'payvessel', message: 'Bank transfer accounts are not available right now.');
        }
    }

    public function syncStatus(VirtualAccount $virtualAccount): ?VirtualAccountCreationResult
    {
        return null;
    }
}


<?php

namespace App\Services\VirtualAccounts\Providers;

use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\VirtualAccounts\Dto\VirtualAccountCreationResult;
use App\Support\PaymentApiUserMessage;
use App\Support\PaymentProviderCredentials;
use App\Support\UserKycIdentifiers;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MonnifyVirtualAccountProvider extends AbstractHttpProvider
{
    public function name(): string
    {
        return 'monnify';
    }

    public function supportsVirtualAccounts(): bool
    {
        $m = PaymentProviderCredentials::monnify($this->getGatewayConfig('monnify')['apiCenter']);

        return (bool) ($m['api_key'] && $m['secret_key'] && $m['contract_code']);
    }

    public function create(User $user): VirtualAccountCreationResult
    {
        $cfg = $this->getGatewayConfig('monnify');
        $m = PaymentProviderCredentials::monnify($cfg['apiCenter']);
        $apiKey = $m['api_key'];
        $secretKey = $m['secret_key'];
        $contractCode = $m['contract_code'];
        $authEndpoint = $m['endpoint_auth'];
        $reserveEndpoint = $m['endpoint_reserve'];

        if (! $apiKey || ! $secretKey || ! $contractCode) {
            return new VirtualAccountCreationResult(false, gateway: 'monnify', message: 'Bank transfer accounts are not available right now.');
        }

        $identity = UserKycIdentifiers::preferredPaymentIdentity($user);
        if ($identity === null) {
            return new VirtualAccountCreationResult(
                false,
                gateway: 'monnify',
                message: 'Complete identity verification (BVN or NIN) and try Load Accounts again.'
            );
        }

        $accountReference = 'FUWA-'.strtoupper(bin2hex(random_bytes(6)));

        try {
            $basic = base64_encode($apiKey.':'.$secretKey);
            $authRes = Http::timeout(45)->acceptJson()->withHeaders([
                'Authorization' => 'Basic '.$basic,
            ])->post($authEndpoint);

            $authJson = $authRes->json();
            if (! $authRes->successful() || (isset($authJson['requestSuccessful']) && $authJson['requestSuccessful'] === false)) {
                Log::warning('Monnify auth failed', ['status' => $authRes->status(), 'body' => $authRes->body()]);
                $msg = PaymentApiUserMessage::monnify(is_array($authJson) ? $authJson : null, 'Bank transfer accounts are not available right now.');

                return new VirtualAccountCreationResult(false, gateway: 'monnify', message: $msg);
            }

            $token = is_array($authJson)
                ? ($authJson['responseBody']['accessToken'] ?? $authJson['responseBody']['token'] ?? null)
                : null;
            if (! $token) {
                return new VirtualAccountCreationResult(false, gateway: 'monnify', message: 'Bank transfer accounts are not available right now.');
            }

            $payload = [
                'accountReference' => $accountReference,
                'accountName' => $user->fullname ?? $user->username ?? 'Fuwa Wallet',
                'currencyCode' => 'NGN',
                'contractCode' => $contractCode,
                'customerEmail' => $user->email,
                'customerName' => $user->fullname ?? $user->username ?? $user->email,
                'getAllAvailableBanks' => true, 
            ]; 
            $payload[$identity['type']] = $identity['value'];

            $reserveRes = Http::timeout(60)
                ->acceptJson()
                ->asJson()
                ->withToken($token)
                ->post($reserveEndpoint, $payload);

            $reserveJson = $reserveRes->json();
            if (! $reserveRes->successful() || (isset($reserveJson['requestSuccessful']) && $reserveJson['requestSuccessful'] === false)) {
                Log::warning('Monnify reserve failed', ['status' => $reserveRes->status(), 'body' => $reserveRes->body()]);
                $msg = PaymentApiUserMessage::monnify(is_array($reserveJson) ? $reserveJson : null, 'Your bank transfer account could not be created. Please try again later.');

                return new VirtualAccountCreationResult(false, gateway: 'monnify', message: $msg);
            }

            if (! is_array($reserveJson)) {
                return new VirtualAccountCreationResult(false, gateway: 'monnify', message: 'Your bank transfer account could not be created. Please try again later.');
            }
            $body = $reserveJson['responseBody'] ?? $reserveJson['data'] ?? $reserveJson;
            $accounts = $body['accounts'] ?? $body['bankAccounts'] ?? $body['reservedAccounts'] ?? [];
            // The provider-reported status decides usability. An
            // account the provider still calls pending is stored as
            // pending and never presented as ready to pay into.
            $bodyStatus = $body['status'] ?? $body['accountStatus'] ?? null;
            $chosen = null;

            foreach ((array) $accounts as $acc) {
                if (!is_array($acc)) {
                    continue;
                }
                $acctNumber = trim((string) ($acc['accountNumber'] ?? $acc['account_number'] ?? ''));
                $bankName = trim((string) ($acc['bankName'] ?? $acc['bank'] ?? ''));
                $acctName = (string) ($body['accountName'] ?? $payload['accountName']);
                if ($acctNumber === '') {
                    continue;
                }
                $status = $this->accountStatus($acc['status'] ?? $acc['accountStatus'] ?? $bodyStatus, true, $acctNumber, $bankName);

                VirtualAccount::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'gateway' => 'monnify',
                        'account_number' => $acctNumber,
                    ],
                    [
                        'bank_name' => $bankName !== '' ? $bankName : null,
                        'account_name' => $acctName,
                        'currency' => 'NGN',
                        'status' => $status,
                        'reference' => $accountReference,
                        'provider_account_reference' => $body['accountReference'] ?? $accountReference,
                        'activated_at' => $status === 'active' ? now() : null,
                        'last_synced_at' => now(),
                    ]
                );

                if ($status === 'active') {
                    $detail = \App\Models\BankDetail::firstOrCreate(['email' => $user->email], [
                        'account_name' => $acctName,
                        'account_reference' => $accountReference,
                    ]);
                    if (str_contains(strtolower($bankName), 'wema')) {
                        $detail->Wema_account = $acctNumber;
                    } elseif (str_contains(strtolower($bankName), 'gtb') || str_contains(strtolower($bankName), 'guaranty')) {
                        $detail->GTBank_account = $acctNumber;
                    } elseif (str_contains(strtolower($bankName), 'monie')) {
                        $detail->Moniepoint_account = $acctNumber;
                    } elseif (str_contains(strtolower($bankName), 'sterl')) {
                        $detail->Sterling_account = $acctNumber;
                    }
                    $detail->account_reference = $accountReference;
                    $detail->save();
                }

                $candidate = [
                    'accountNumber' => $acctNumber,
                    'bankName' => $bankName !== '' ? $bankName : null,
                    'accountName' => $acctName,
                    'status' => $status,
                ];
                // Prefer the first usable account for the result.
                if ($chosen === null || ($chosen['status'] !== 'active' && $status === 'active')) {
                    $chosen = $candidate;
                }
            }

            if ($chosen === null) {
                return new VirtualAccountCreationResult(false, gateway: 'monnify', message: 'Your bank transfer account is not ready yet. Please try again later.');
            }

            return new VirtualAccountCreationResult(
                true,
                gateway: 'monnify',
                accountNumber: $chosen['accountNumber'],
                bankName: $chosen['bankName'],
                accountName: $chosen['accountName'],
                status: $chosen['status'],
                reference: $accountReference,
                providerAccountReference: $body['accountReference'] ?? $accountReference,
                meta: [
                    'raw' => [
                        'accountReference' => $accountReference,
                    ],
                ],
            );
        } catch (\Throwable $e) {
            Log::error('Monnify virtual account exception', ['error' => $e->getMessage()]);

            return new VirtualAccountCreationResult(false, gateway: 'monnify', message: 'Bank transfer accounts are not available right now.');
        }
    }

    public function syncStatus(VirtualAccount $virtualAccount): ?VirtualAccountCreationResult
    {
        return null;
    }
}

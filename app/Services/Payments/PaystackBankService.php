<?php

namespace App\Services\Payments;

use App\Support\PaymentProviderCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Bank list and account-name resolution for agent commission
 * accounts (owner ruling 2026-12-08). The account name stored for
 * an agent always comes from the bank's records, never from what
 * was typed, so commission payments are not sent to wrong names.
 */
class PaystackBankService
{
    /**
     * Nigerian banks as [['name' => ..., 'code' => ...], ...].
     * Cached for a day; empty array when the list cannot be loaded.
     */
    public function banks(): array
    {
        return Cache::remember('paystack_banks_ng', 86400, function () {
            try {
                $secret = PaymentProviderCredentials::paystack()['secret_key'];
                if (empty($secret)) {
                    return [];
                }

                $response = Http::withToken($secret)
                    ->timeout(20)
                    ->get('https://api.paystack.co/bank', ['country' => 'nigeria', 'perPage' => 100]);

                if (!$response->successful() || !$response->json('status')) {
                    Log::warning('Paystack bank list failed', ['body' => $response->body()]);
                    return [];
                }

                return collect($response->json('data') ?? [])
                    ->map(fn ($bank) => ['name' => $bank['name'] ?? '', 'code' => (string) ($bank['code'] ?? '')])
                    ->filter(fn ($bank) => $bank['name'] !== '' && $bank['code'] !== '')
                    ->values()
                    ->all();
            } catch (\Throwable $e) {
                Log::warning('Paystack bank list exception: ' . $e->getMessage());
                return [];
            }
        });
    }

    public function bankName(string $code): ?string
    {
        foreach ($this->banks() as $bank) {
            if ($bank['code'] === $code) {
                return $bank['name'];
            }
        }

        return null;
    }

    /**
     * Resolve an account number at a bank to the name on the
     * account. Returns ['account_name' => ..., 'account_number' => ...]
     * or null when the account cannot be confirmed.
     */
    public function resolve(string $bankCode, string $accountNumber): ?array
    {
        try {
            $secret = PaymentProviderCredentials::paystack()['secret_key'];
            if (empty($secret)) {
                return null;
            }

            $response = Http::withToken($secret)
                ->timeout(20)
                ->get('https://api.paystack.co/bank/resolve', [
                    'account_number' => $accountNumber,
                    'bank_code' => $bankCode,
                ]);

            if (!$response->successful() || !$response->json('status')) {
                Log::info('Bank account resolution failed', [
                    'bank_code' => $bankCode,
                    'body' => $response->body(),
                ]);
                return null;
            }

            $name = trim((string) $response->json('data.account_name'));
            if ($name === '') {
                return null;
            }

            return [
                'account_name' => $name,
                'account_number' => (string) $response->json('data.account_number', $accountNumber),
            ];
        } catch (\Throwable $e) {
            Log::warning('Bank account resolution exception: ' . $e->getMessage());
            return null;
        }
    }
}

<?php

namespace App\Services\VirtualAccounts\Providers;

use App\Models\ApiCenter;
use App\Models\PaymentGateway;

abstract class AbstractHttpProvider implements VirtualAccountProvider
{
    protected function getGatewayConfig(string $gatewayName): array
    {
        $apiCenter = ApiCenter::first();
        $gw = PaymentGateway::where('name', $gatewayName)->first();
        return [
            'apiCenter' => $apiCenter,
            'gateway' => $gw,
            'config' => $gw?->config ?? [],
        ];
    }

    /**
     * Account status from provider evidence.
     *
     * An explicit provider account status always wins: pending,
     * inactive or unknown is never shown as active. Where a provider
     * returns no account status field, its creation-success signal
     * plus a real account number and bank name is the evidence.
     * A blank number or bank is never active.
     */
    protected function accountStatus(mixed $explicitStatus, bool $creationSucceeded, ?string $accountNumber, ?string $bankName): string
    {
        if (trim((string) $accountNumber) === '' || trim((string) $bankName) === '') {
            return 'pending';
        }
        if (is_bool($explicitStatus)) {
            return $explicitStatus ? 'active' : 'pending';
        }
        if (is_string($explicitStatus) && trim($explicitStatus) !== '') {
            return match (strtolower(trim($explicitStatus))) {
                'active', 'enabled', 'approved', 'live' => 'active',
                'failed', 'rejected', 'closed', 'cancelled', 'canceled' => 'failed',
                default => 'pending',
            };
        }
        return $creationSucceeded ? 'active' : 'pending';
    }
}

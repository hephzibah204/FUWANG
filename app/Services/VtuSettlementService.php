<?php

namespace App\Services;

use App\Models\VtuTransaction;
use Illuminate\Support\Facades\DB;

class VtuSettlementService
{
    private const PIN_SERVICES = ['vtu_epin', 'vtu_data_card', 'vtu_recharge_card'];

    public function settle(VtuTransaction $transaction, string $state, array $response = [], ?string $providerReference = null): VtuTransaction
    {
        return DB::transaction(function () use ($transaction, $state, $response, $providerReference) {
            $tx = VtuTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            // Final states never move backwards, even when callbacks arrive out of order.
            if (in_array($tx->status, ['success', 'failed'], true)) {
                if ($state !== 'pending' && $state !== $tx->status) {
                    \Illuminate\Support\Facades\Log::warning('Conflicting final VTU provider status', ['reference' => $tx->transaction_id, 'stored' => $tx->status, 'received' => $state]);
                }
                return $tx;
            }
            $tx->response_payload = array_merge((array) $tx->response_payload, $response);
            $tx->provider_reference = $providerReference ?: $tx->provider_reference;
            $wallet = app(WalletService::class);
            $isPinService = in_array($tx->service_type, self::PIN_SERVICES, true);
            $quantity = max(1, (int) (($tx->request_payload['quantity'] ?? null) ?: 1));
            $delivered = $isPinService ? count(self::deliveredPins((array) $tx->response_payload)) : 0;

            if ($state === 'success') {
                if ($isPinService && $delivered === 0) {
                    // A success word with no usable PIN (blank exam PIN
                    // included) is not delivery. Stay pending so a later
                    // delivery can complete it and a later failure refunds.
                    $state = 'pending';
                }
                $token = $tx->response_payload['token'] ?? data_get($tx->response_payload, 'data.token');
                if ($tx->service_type === 'vtu_electricity' && ($tx->request_payload['variation_code'] ?? '') === 'prepaid' && empty($token)) {
                    $state = 'pending';
                }
            }

            if ($isPinService && $delivered > 0 && $delivered < $quantity && in_array($state, ['success', 'failed'], true)) {
                // Partial delivery is final only once the shortfall is
                // back in the wallet. If the refund cannot be applied,
                // stay pending so reconciliation retries it instead of
                // recording a success the customer overpaid for.
                if ($tx->direction === 'debit' && $tx->user && $this->refundPinShortfall($tx, $quantity, $delivered)) {
                    $state = 'success';
                } else {
                    $state = 'pending';
                }
            } elseif ($isPinService && $state === 'failed' && $delivered >= $quantity) {
                // The PINs are in hand even though a later status word
                // says failed. Delivery wins; no refund is due.
                $state = 'success';
            }

            if ($state === 'success') {
                if ($tx->direction === 'credit') {
                    $amount = (float) data_get($response, 'data.amount', $response['amount'] ?? 0);
                    if ($amount <= 0 || $amount > $tx->total || !$tx->user) {
                        $state = 'pending';
                    } elseif (!($wallet->credit($tx->user, $amount, 'Airtime to Cash', $tx->transaction_id)['ok'] ?? false)) {
                        $state = 'pending';
                    } else {
                        $tx->total = $amount;
                        $tx->fee = round($tx->amount - $amount, 2);
                    }
                } else {
                    $wallet->markTransactionSuccess($tx->transaction_id);
                }
            } elseif ($state === 'failed' && $tx->direction === 'debit') {
                if (!$tx->user || !$wallet->failAndRefund($tx->user, $tx->total, $tx->service_type, $tx->transaction_id)) {
                    $state = 'pending';
                }
            }
            $tx->status = $state;
            $balanceLow = \App\Support\VtuCustomerMessages::balanceLow((array) $tx->response_payload);
            $tx->error_message = $state === 'pending'
                ? ($balanceLow ? \App\Support\VtuCustomerMessages::LOW_BALANCE : \App\Support\VtuCustomerMessages::PENDING)
                : ($state === 'failed' ? ($balanceLow ? \App\Support\VtuCustomerMessages::LOW_BALANCE : 'Transaction failed.'.($tx->direction === 'debit' ? ' Your wallet has been refunded.' : '')) : null);
            $tx->save();
            return $tx;
        });
    }

    /**
     * Refund the undelivered share of a PIN order exactly once.
     * The credit reference carries the shortfall count, and the wallet
     * credit itself is idempotent for a repeated identical credit.
     */
    private function refundPinShortfall(VtuTransaction $tx, int $quantity, int $delivered): bool
    {
        $shortfall = $quantity - $delivered;
        $refundAmount = round(((float) $tx->total / $quantity) * $shortfall, 2);
        if ($refundAmount <= 0) {
            return false;
        }
        $reference = $tx->transaction_id.'-PIN-SHORTFALL-'.$shortfall;
        $result = app(WalletService::class)->credit($tx->user, $refundAmount, 'Refund for undelivered PINs', $reference);
        if (!($result['ok'] ?? false)) {
            \Illuminate\Support\Facades\Log::warning('PIN shortfall refund could not be applied', [
                'reference' => $tx->transaction_id,
                'quantity' => $quantity,
                'delivered' => $delivered,
                'refund_amount' => $refundAmount,
            ]);
            return false;
        }
        $payload = (array) $tx->response_payload;
        $payload['_pin_shortfall'] = [
            'paid_quantity' => $quantity,
            'delivered_quantity' => $delivered,
            'refund_amount' => $refundAmount,
            'refund_reference' => $reference,
        ];
        $tx->response_payload = $payload;
        return true;
    }

    /**
     * Usable PIN values in a provider payload, de-duplicated.
     * Blank entries and serial-only entries never count as delivery,
     * and the same PIN echoed under two keys counts once.
     *
     * @return array<int, string>
     */
    public static function deliveredPins(array $data): array
    {
        $values = [];
        $collect = function ($value) use (&$values, &$collect) {
            if (is_string($value) || is_numeric($value)) {
                foreach (explode(',', (string) $value) as $part) {
                    $part = trim($part);
                    if ($part !== '' && $part !== '-') {
                        $values[$part] = true;
                    }
                }
                return;
            }
            if (!is_array($value)) {
                return;
            }
            $isEntry = false;
            foreach (['pin', 'epin', 'token'] as $key) {
                if (array_key_exists($key, $value)) {
                    $isEntry = true;
                    $collect($value[$key]);
                }
            }
            if ($isEntry) {
                return;
            }
            foreach ($value as $item) {
                if (is_array($item) || is_string($item) || is_numeric($item)) {
                    $collect($item);
                }
            }
        };

        foreach (['pins', 'pin', 'token', 'TXN_EPIN', 'TXN_EPIN_DATABUNDLE'] as $key) {
            if (array_key_exists($key, $data)) {
                $collect($data[$key]);
            }
            $nested = data_get($data, 'data.'.$key);
            if ($nested !== null) {
                $collect($nested);
            }
        }

        return array_keys($values);
    }
}

<?php

namespace App\Services;

use App\Models\User;
use App\Services\Referrals\ReferralService;

class PaidActionService
{
    public function run(User $user, float $amount, string $orderType, string $txIdPrefix, callable $action): array
    {
        $amount = (float) $amount;

        // Free action (e.g., status check, requery): execute directly without generating a ₦0.00 wallet debit
        if ($amount <= 0.0) {
            $syntheticTxId = $txIdPrefix . '-' . strtoupper(bin2hex(random_bytes(4)));
            try {
                $result = $action($syntheticTxId);
                return [
                    'ok' => true,
                    'txId' => $syntheticTxId,
                    'result' => $result,
                ];
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'txId' => $syntheticTxId,
                    'message' => $e->getMessage(),
                ];
            }
        }

        $wallet = app(WalletService::class);
        $debit = $wallet->debit($user, $amount, $orderType, $txIdPrefix);
        if (!$debit['ok']) {
            return [
                'ok' => false,
                'message' => $debit['message'] ?? 'Unable to debit wallet.',
            ];
        }

        try {
            $result = $action($debit['txId']);

            // A closure that returns failure without throwing is still
            // a failure: refund the exact debit, pay no commission,
            // and never report success (P1-13). An explicitly pending
            // job keeps its debit until its terminal outcome, where
            // the status paths refund on failure.
            if (is_array($result) && (($result['ok'] ?? null) === false || ($result['status'] ?? null) === false)) {
                $refund = $wallet->failAndRefundDetailed($user, $amount, $orderType, $debit['txId']);
                $message = is_string($result['message'] ?? null) && $result['message'] !== ''
                    ? $result['message']
                    : 'The request could not be completed.';
                return [
                    'ok' => false,
                    'txId' => $debit['txId'],
                    'result' => $result,
                    'refunded' => $refund['ok'],
                    'message' => $message . ($refund['ok']
                        ? ' Your wallet has been refunded.'
                        : ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.'),
                ];
            }

            $wallet->markTransactionSuccess($debit['txId']);

            // Process matrix commission if the action was successful
            try {
                app(ReferralService::class)->processTransaction($user, $amount);
            } catch (\Throwable $re) {
                \Illuminate\Support\Facades\Log::warning('Matrix commission non-fatal failure', ['error' => $re->getMessage()]);
            }

            return [
                'ok' => true,
                'txId' => $debit['txId'],
                'result' => $result,
            ];
        } catch (\Throwable $e) {
            $refund = $wallet->failAndRefundDetailed($user, $amount, $orderType, $debit['txId']);
            return [
                'ok' => false,
                'txId' => $debit['txId'],
                'refunded' => $refund['ok'],
                'message' => $refund['ok']
                    ? $e->getMessage()
                    : $e->getMessage() . ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.',
            ];
        }
    }
}

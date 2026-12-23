<?php

namespace App\Services;

use App\Models\User;
use App\Services\Referrals\ReferralService;

class PaidActionService
{
    /** Plain customer wording; the real error stays in operator logs. */
    private function customerMessage(mixed $raw, string $fallback = 'The request could not be completed. Please try again shortly.'): string
    {
        $switcher = app(\App\Services\Verification\SmartSwitcherService::class);
        return $switcher->customerSafeMessage($switcher->extractProviderMessage($raw, $fallback));
    }

    /** Keep charge + consent attestation on the result row itself. */
    private function stampVerificationResult(mixed $result, int $amountKobo): void
    {
        try {
            if (! is_array($result) || empty($result['result_id'])) return;
            $vr = \App\Models\VerificationResult::find((int) $result['result_id']);
            if (! $vr) return;
            $fill = ['amount_charged_kobo' => $amountKobo];
            foreach (\App\Services\DeveloperApi\DeveloperApiGuard::attestationColumns(request()) as $k => $v) {
                if (empty($vr->{$k})) $fill[$k] = $v;
            }
            $vr->forceFill($fill)->save();
        } catch (\Throwable) {
        }
    }

    public function run(User $user, float $amount, string $orderType, string $txIdPrefix, callable $action, ?string $idempotencyKey = null, ?array $payload = null): array
    {
        $amountKobo = \App\Support\Money::toKobo($amount); $amount = \App\Support\Money::fromKobo($amountKobo);

        // Client idempotency (P2-03): same key + same payload replays
        // the original result with no second debit; same key with a
        // different payload is refused. No key keeps legacy behaviour.
        // Callers that do not pass a key explicitly still honour a
        // client Idempotency-Key header / idempotency_key field, so
        // developer API retries never re-debit (P2-03).
        if ($idempotencyKey === null) {
            $idempotencyKey = trim((string) (request()->header('Idempotency-Key') ?: request()->input('idempotency_key', ''))) ?: null;
            if ($idempotencyKey !== null && $payload === null) {
                $payload = ['order_type' => $orderType, 'amount' => round($amount, 2)];
                foreach (['number', 'tracking_id', 'nin', 'bvn', 'phone', 'mode', 'validation_reason', 'firstname', 'lastname', 'first_name', 'last_name', 'dob', 'date_of_birth', 'type', 'share_code', 'category'] as $field) {
                    if (request()->filled($field)) {
                        $payload[$field] = IdempotencyService::canonicalIdentifier((string) request()->input($field));
                    }
                }
            }
        }
        $idem = app(IdempotencyService::class);
        $claim = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '' && $amount > 0) {
            $verdict = $idem->claim('paid_action:' . $txIdPrefix, $user->id, trim($idempotencyKey),
                $payload ?? ['order_type' => $orderType, 'amount' => round($amount, 2)]);
            if ($verdict['state'] === 'conflict') {
                return ['ok' => false, 'conflict' => true, 'message' => 'This request reference was already used for a different request. Please use a new reference.'];
            }
            if ($verdict['state'] === 'replay') {
                $stored = (array) ($verdict['record']->response ?? []);
                $stored['replayed'] = true;
                return $stored;
            }
            if ($verdict['state'] === 'processing') {
                return ['ok' => false, 'pending' => true, 'message' => 'This request is already processing. Please do not repeat it.'];
            }
            if ($verdict['state'] === 'processing_stale') {
                $verdict = $idem->claim('paid_action:' . $txIdPrefix, $user->id, trim($idempotencyKey),
                    $payload ?? ['order_type' => $orderType, 'amount' => round($amount, 2)]);
            }
            $claim = $verdict['record'] ?? null;
        }
        $finish = function (array $out) use ($idem, $claim) {
            // Only terminal outcomes are replayable. A debit failure
            // (insufficient balance) releases the key for a real retry.
            // Never throws: a bookkeeping failure after a delivered
            // result must not fall into the refund path.
            try {
                if (($out['ok'] ?? false) || !empty($out['txId'])) {
                    $idem->complete($claim, $out, $out['txId'] ?? null);
                } else {
                    $idem->release($claim);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Idempotency finish non-fatal failure', ['error' => $e->getMessage()]);
            }
            return $out;
        };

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
                \Illuminate\Support\Facades\Log::warning('Paid action failed', ['error' => $e->getMessage()]);
                return [
                    'ok' => false,
                    'txId' => $syntheticTxId,
                    'message' => $this->customerMessage($e->getMessage()),
                ];
            }
        }

        // Developer API per-key daily spend cap, enforced before debit.
        $guard = app(\App\Services\DeveloperApi\DeveloperApiGuard::class);
        if (request()->attributes->get('api_token')) {
            $capError = $guard->checkSpendCap(request(), $amountKobo);
            if ($capError) {
                return $finish($capError);
            }
        }

        $wallet = app(WalletService::class);
        $deterministicTxId = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? $txIdPrefix . '-' . strtoupper(substr(hash('sha256', $user->id . '|' . trim($idempotencyKey)), 0, 16))
            : null;
        $debit = $wallet->debit($user, $amount, $orderType, $txIdPrefix, $deterministicTxId);
        if ($debit['ok']) {
            $guard->recordSpend(request(), $amountKobo);
        }
        if (!$debit['ok']) {
            return $finish([
                'ok' => false,
                'message' => $debit['message'] ?? 'Unable to debit wallet.',
            ]);
        }

        try {
            $result = $action($debit['txId']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Paid action failed', ['error' => $e->getMessage()]);
            $refund = $wallet->failAndRefundDetailed($user, $amount, $orderType, $debit['txId']);
            if ($refund['ok'] && ($refund['applied'] ?? false)) { $guard->recordSpend(request(), -$amountKobo); }
            if ($refund['ok'] && ($refund['applied'] ?? false)) { try { app(\App\Services\DeveloperApi\DeveloperWebhookService::class)->dispatch($user->id, 'wallet.refunded', ['amount' => $amount, 'reference' => $debit['txId']]); } catch (\Throwable) {} }
            return $finish([
                'ok' => false,
                'txId' => $debit['txId'],
                'refunded' => $refund['ok'],
                'message' => $this->customerMessage($e->getMessage()) . ($refund['ok']
                    ? ' Your wallet has been refunded.'
                    : ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.'),
            ]);
        }

        // From here the action has returned. A success result is
        // delivered service: post-processing (mark success,
        // commission, balance stamp) is non-fatal and must NEVER
        // refund a customer who already received the result.
        try {

            // A closure that returns failure without throwing is still
            // a failure: refund the exact debit, pay no commission,
            // and never report success (P1-13). An explicitly pending
            // job keeps its debit until its terminal outcome, where
            // the status paths refund on failure.
            if (is_array($result) && (($result['ok'] ?? null) === false || ($result['status'] ?? null) === false)) {
                $refund = $wallet->failAndRefundDetailed($user, $amount, $orderType, $debit['txId']);
                if ($refund['ok'] && ($refund['applied'] ?? false)) { $guard->recordSpend(request(), -$amountKobo); }
                if ($refund['ok'] && ($refund['applied'] ?? false)) { app(\App\Services\DeveloperApi\DeveloperWebhookService::class)->dispatch($user->id, 'wallet.refunded', ['amount' => $amount, 'reference' => $debit['txId']]); }
                $message = $this->customerMessage($result['message'] ?? null);
                return $finish([
                    'ok' => false,
                    'txId' => $debit['txId'],
                    'result' => $result,
                    'refunded' => $refund['ok'],
                    'message' => $message . ($refund['ok']
                        ? ' Your wallet has been refunded.'
                        : ' Your refund could not be completed automatically. Our team has been alerted; please contact support if it does not arrive shortly.'),
                ]);
            }

            // Commission only on a genuinely successful terminal
            // outcome (P2-05): a pending job keeps its debit and pays
            // nothing until it completes; if it later fails and
            // refunds, the refund path claws back any commission.
            $pending = is_array($result) && (
                ($result['pending'] ?? false) === true
                || in_array(strtolower((string) ($result['status'] ?? '')), ['pending', 'waiting_for_review', 'processing', 'queued', 'submitted', 'in_progress'], true)
                || in_array(strtolower((string) ($result['request_status'] ?? '')), ['pending', 'processing', 'queued'], true)
            );
            if (!$pending) {
                $wallet->markTransactionSuccess($debit['txId']);
                try {
                    app(ReferralService::class)->processTransaction($user, $amount, $debit['txId']);
                } catch (\Throwable $re) {
                    \Illuminate\Support\Facades\Log::warning('Matrix commission non-fatal failure', ['error' => $re->getMessage()]);
                }
            }

            if (is_array($result)) { $result += ['amount_charged_kobo'=>$amountKobo,'currency'=>'NGN','balance_after_kobo'=>\App\Support\Money::toKobo((float)($user->fresh()?->balance?->user_balance ?? 0))]; }
            $this->stampVerificationResult($result, $amountKobo);
            return $finish([
                'ok' => true,
                'pending' => $pending,
                'amount_charged_kobo' => $amountKobo, 'currency' => 'NGN',
                'txId' => $debit['txId'],
                'result' => $result,
            ]);
        } catch (\Throwable $e) {
            // Post-processing failure only. If the result was a
            // failure array the refund above already ran; a success
            // result stands and is returned, never refunded.
            \Illuminate\Support\Facades\Log::warning('Paid action post-processing non-fatal failure', ['error' => $e->getMessage(), 'txId' => $debit['txId']]);
            if (is_array($result) && (($result['ok'] ?? null) === false || ($result['status'] ?? null) === false)) {
                return $finish(['ok' => false, 'txId' => $debit['txId'], 'result' => $result,
                    'message' => $this->customerMessage($result['message'] ?? null)]);
            }
            return $finish([
                'ok' => true,
                'pending' => $pending ?? false,
                'amount_charged_kobo' => $amountKobo, 'currency' => 'NGN',
                'txId' => $debit['txId'],
                'result' => $result,
            ]);
        }
    }
}

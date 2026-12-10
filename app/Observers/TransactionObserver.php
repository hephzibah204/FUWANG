<?php

namespace App\Observers;

use App\Mail\WalletTransactionMail;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionObserver
{
    public function created(Transaction $transaction): void
    {
        $this->maybeNotify($transaction, null);
    }

    public function updated(Transaction $transaction): void
    {
        $originalStatus = (string) $transaction->getOriginal('status');
        if ($originalStatus === (string) $transaction->status) {
            return;
        }

        $this->maybeNotify($transaction, $originalStatus);
    }

    private function maybeNotify(Transaction $transaction, ?string $originalStatus): void
    {
        $status = Str::lower((string) $transaction->status);
        if (!in_array($status, ['success', 'refunded', 'failed', 'cancelled'], true)) {
            return;
        }

        // Refunds get exactly one notice: the dedicated refund email
        // from WalletService::notifyWalletRefund(). The observer used
        // to add two more (the refund credit, then the original debit
        // flipping to refunded), so customers got three (P1-31).
        $orderType = Str::lower((string) $transaction->order_type);
        $txId = (string) $transaction->transaction_id;
        $isRefund = $status === 'refunded'
            || str_starts_with($orderType, 'refund')
            || str_ends_with($txId, '-RF')
            || str_starts_with($txId, 'REF-')
            || str_starts_with($txId, 'RF-');
        if ($isRefund) {
            return;
        }

        if ($originalStatus !== null) {
            $orig = Str::lower($originalStatus);
            if ($orig !== '' && $orig === $status) {
                return;
            }
        }

        $email = Str::lower(trim((string) $transaction->user_email));
        if ($email === '') {
            return;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if (!$user || !$user->email) {
            return;
        }

        $unique = $transaction->transaction_id ?: (string) $transaction->id;
        $cacheKey = 'email:wallet_tx:' . sha1($email . '|' . $unique . '|' . $status);
        $delta = round(((float) $transaction->balance_after) - ((float) $transaction->balance_before), 2);

        // Queue only after the money transaction commits, and
        // burn the dedupe key only then (P2-20).
        DB::afterCommit(function () use ($user, $transaction, $delta, $cacheKey, $status) {
            if (!Cache::add($cacheKey, true, 86400)) {
                return;
            }
            try {
                Mail::to($user->email)->queue(new WalletTransactionMail($user, $transaction, $delta));
            } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Wallet transaction email queue failed', [
                'user_id' => $user->id,
                'tx_id' => $transaction->transaction_id,
                'status' => $status,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}

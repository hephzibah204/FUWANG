<?php

namespace App\Services;

use App\Services\KycService;
use App\Models\AccountBalance;
use App\Models\Transaction;
use App\Models\User;
use App\Support\DbTable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Cache;
use App\Mail\LowBalanceMail;
use App\Mail\WalletRefundMail;
use App\Mail\AdminRefundFailureMail;
use App\Models\CustomApi;
use App\Models\SystemSetting;

class WalletService
{
    public function debit(User $user, float $amount, string $orderType, ?string $txIdPrefix = null, ?string $transactionId = null): array
    {
        if (!is_finite($amount) || $amount <= 0) {
            return ['ok' => false, 'message' => 'Amount must be greater than zero.'];
        }
        return DB::transaction(function () use ($user, $amount, $orderType, $txIdPrefix, $transactionId) {
            $balance = AccountBalance::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$balance) {
                $balance = AccountBalance::query()
                    ->where('email', $user->email)
                    ->lockForUpdate()
                    ->first();
            }

            if (!$balance) {
                // Check legacy table if new table is empty
                $legacyBalance = 0.00;
                if (Schema::hasTable('account_balance') && DbTable::isBaseTable('account_balance')) {
                    $legacy = DB::table('account_balance')->where('email', $user->email)->lockForUpdate()->first();
                    if ($legacy) {
                        $legacyBalance = (float) $legacy->user_balance;
                    }
                }

                $balance = AccountBalance::create([
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'user_balance' => $legacyBalance,
                    'api_key' => 'user',
                ]);
                $balance = AccountBalance::query()->where('id', $balance->id)->lockForUpdate()->first();
            } else {
                if (!$balance->user_id) {
                    $balance->user_id = $user->id;
                }
                if (!$balance->email) {
                    $balance->email = $user->email;
                }
            }

            // KYC limit check inside the balance lock (P2-11): parallel
            // debits cannot both pass against the same daily total.
            if (!str_starts_with($orderType, 'Admin')) {
                $kycCheck = app(KycService::class)->canTransact($user, $amount);
                if (!$kycCheck['allowed']) {
                    return [
                        'ok' => false,
                        'message' => $kycCheck['message'] ?? 'Transaction blocked due to Tier limits.',
                        'code' => 'KYC_LIMIT_EXCEEDED',
                    ];
                }
            }

            $oldBalance = round((float) $balance->user_balance, 2);
            if ($transactionId && Transaction::where('transaction_id', $transactionId)->exists()) {
                return ['ok' => false, 'message' => 'This transaction has already been submitted.'];
            }
            if ($oldBalance < $amount) {
                return ['ok' => false, 'message' => 'Insufficient balance. Please fund your wallet.'];
            }

            $newBalance = round($oldBalance - $amount, 2);
            $balance->user_balance = $newBalance;
            $balance->save();

            if (Schema::hasTable('account_balance') && DbTable::isBaseTable('account_balance')) {
                $legacy = DB::table('account_balance')->where('email', $user->email)->lockForUpdate()->first();
                if ($legacy) {
                    DB::table('account_balance')->where('email', $user->email)->update([
                        'user_balance' => $newBalance,
                    ]);
                } else {
                    DB::table('account_balance')->insert([
                        'email' => $user->email,
                        'user_balance' => $newBalance,
                        'api_key' => 'user',
                        'created_at' => now(),
                    ]);
                }
            }

            $txId = $transactionId;
            if (!$txId) {
                $prefix = $txIdPrefix ?: strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $orderType), 0, 3));
                $txId = $prefix . '-' . strtoupper(bin2hex(random_bytes(4)));
            }

            $status = str_starts_with($orderType, 'Admin') ? 'success' : 'pending';

            $tx = Transaction::create([
                'user_email' => $user->email,
                'order_type' => $orderType,
                'balance_before' => $oldBalance,
                'balance_after' => $newBalance,
                'transaction_id' => $txId,
                'status' => $status,
            ]);

            // Low Balance Notification
            $this->checkLowBalance($user, $newBalance);

            return [
                'ok' => true,
                'txId' => $txId,
                'oldBalance' => $oldBalance,
                'newBalance' => $newBalance,
                'transaction' => $tx,
            ];
        });
    }

    public function credit(User $user, float $amount, string $orderType, string $transactionId): array
    {
        if (!is_finite($amount) || $amount <= 0) {
            return ['ok' => false, 'message' => 'Amount must be greater than zero.'];
        }
        return DB::transaction(function () use ($user, $amount, $orderType, $transactionId) {
            $balance = AccountBalance::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$balance) {
                $balance = AccountBalance::query()
                    ->where('email', $user->email)
                    ->lockForUpdate()
                    ->first();
            }

            if (!$balance) {
                // Check legacy table if new table is empty
                $legacyBalance = 0.00;
                if (Schema::hasTable('account_balance') && DbTable::isBaseTable('account_balance')) {
                    $legacy = DB::table('account_balance')->where('email', $user->email)->lockForUpdate()->first();
                    if ($legacy) {
                        $legacyBalance = (float) $legacy->user_balance;
                    }
                }

                $balance = AccountBalance::create([
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'user_balance' => $legacyBalance,
                    'api_key' => 'user',
                ]);
                $balance = AccountBalance::query()->where('id', $balance->id)->lockForUpdate()->first();
            } else {
                if (!$balance->user_id) {
                    $balance->user_id = $user->id;
                }
                if (!$balance->email) {
                    $balance->email = $user->email;
                }
            }

            $oldBalance = round((float) $balance->user_balance, 2);
            // The balance row lock serializes credits for this wallet, including callback retries.
            $existing = Transaction::where('transaction_id', $transactionId)->lockForUpdate()->first();
            if ($existing) {
                // Duplicate is only ok when it is the same successful
                // credit: same wallet, credit direction, exact amount.
                // Reusing a debit id or a different amount is a conflict,
                // never a silent success (P1-17).
                $credited = round((float) $existing->balance_after - (float) $existing->balance_before, 2);
                $sameCredit = $existing->user_email === $user->email
                    && $existing->status === 'success'
                    && $credited > 0
                    && abs($credited - round($amount, 2)) <= 0.005;
                return ['ok' => $sameCredit, 'duplicate' => true,
                    'message' => $sameCredit ? 'Already credited.' : 'Transaction reference already used for a different entry.',
                    'oldBalance' => $oldBalance, 'newBalance' => $oldBalance];
            }
            $newBalance = round($oldBalance + $amount, 2);
            $balance->user_balance = $newBalance;
            $balance->save();

            if (Schema::hasTable('account_balance') && DbTable::isBaseTable('account_balance')) {
                $legacy = DB::table('account_balance')->where('email', $user->email)->lockForUpdate()->first();
                if ($legacy) {
                    DB::table('account_balance')->where('email', $user->email)->update([
                        'user_balance' => $newBalance,
                    ]);
                } else {
                    DB::table('account_balance')->insert([
                        'email' => $user->email,
                        'user_balance' => $newBalance,
                        'api_key' => 'user',
                        'created_at' => now(),
                    ]);
                }
            }

            Transaction::create([
                'user_email' => $user->email,
                'order_type' => $orderType,
                'balance_before' => $oldBalance,
                'balance_after' => $newBalance,
                'transaction_id' => $transactionId,
                'status' => 'success',
            ]);

            return [
                'ok' => true,
                'oldBalance' => $oldBalance,
                'newBalance' => $newBalance,
            ];
        });
    }

    public function markSuccessById(int $id): void
    {
        $tx = Transaction::query()->where('id', $id)->first();
        if (!$tx) {
            return;
        }
        $tx->status = 'success';
        $tx->save();
    }

    public function markTransactionSuccess(string $transactionId): void
    {
        $tx = Transaction::query()->where('transaction_id', $transactionId)->first();
        if (!$tx) {
            return;
        }
        $tx->status = 'success';
        $tx->save();
    }

    /**
     * Legacy refund reference shapes. One refund path now, but old
     * credits used {tx}-RF, REF-{tx} and RF-{tx}; all are checked
     * inside the lock so an admin refund and an automatic refund can
     * never both credit the same debit (P2-10).
     */
    public static function refundReferenceIds(string $transactionId): array
    {
        return array_values(array_unique([
            $transactionId . '-RF',
            'REF-' . $transactionId,
            'RF-' . $transactionId,
        ]));
    }

    public function failAndRefund(User $user, float $amount, string $orderType, string $transactionId): bool
    {
        return $this->failAndRefundDetailed($user, $amount, $orderType, $transactionId)['ok'];
    }

    /**
     * Refund exactly the debited amount, exactly once.
     *
     * Returns ok=true only when money is verifiably back: applied
     * now, or a matching refund credit already exists (duplicate).
     * A debit stamped refunded with no credit is repaired by
     * crediting now, never reported as done. Any other outcome is
     * ok=false, logged, and alerted to admins (P1-17, P2-10).
     */
    public function failAndRefundDetailed(User $user, float $amount, string $orderType, string $transactionId): array
    {
        $creditId = $transactionId . '-RF';
        $creditType = 'Refund – ' . $orderType;

        try {
            $outcome = DB::transaction(function () use ($user, $amount, $creditType, $creditId, $transactionId) {
                $original = Transaction::where('transaction_id', $transactionId)->lockForUpdate()->first();
                if (!$original || $original->user_email !== $user->email) {
                    throw new \RuntimeException('Original debit not found.');
                }
                $debited = round((float) $original->balance_before - (float) $original->balance_after, 2);
                if ($debited <= 0 || abs($debited - round($amount, 2)) > 0.005) {
                    throw new \RuntimeException('Refund does not match original debit.');
                }

                $existingRefund = Transaction::whereIn('transaction_id', self::refundReferenceIds($transactionId))
                    ->where('user_email', $user->email)
                    ->lockForUpdate()
                    ->get()
                    ->first(function ($tx) use ($amount) {
                        $credited = round((float) $tx->balance_after - (float) $tx->balance_before, 2);
                        return $tx->status === 'success' && $credited > 0
                            && abs($credited - round($amount, 2)) <= 0.005;
                    });
                if ($existingRefund) {
                    if ($original->status !== 'refunded') {
                        $original->status = 'refunded';
                        $original->save();
                    }
                    return ['applied' => false, 'duplicate' => true, 'creditId' => $existingRefund->transaction_id];
                }

                $result = $this->credit($user, $amount, $creditType, $creditId);
                if (!($result['ok'] ?? false)) {
                    throw new \RuntimeException($result['message'] ?? 'Credit failed');
                }
                $original->status = 'refunded';
                $original->save();
                return ['applied' => !($result['duplicate'] ?? false), 'duplicate' => (bool) ($result['duplicate'] ?? false), 'creditId' => $creditId];
            });
            if ($outcome['applied']) {
                $this->notifyWalletRefund($user, $amount, $creditType, $outcome['creditId']);
                // A refunded service must not keep paying upline
                // commission (P2-05). Never blocks the refund itself.
                try {
                    app(\App\Services\Referrals\ReferralService::class)->clawbackForTransaction($transactionId);
                } catch (\Throwable $clawError) {
                    Log::warning('Commission clawback failed', ['transaction_id' => $transactionId, 'error' => $clawError->getMessage()]);
                }
            }
            return ['ok' => true, 'applied' => $outcome['applied'], 'duplicate' => $outcome['duplicate'],
                'creditId' => $outcome['creditId'], 'message' => $outcome['applied'] ? 'Refunded.' : 'Already refunded.'];
        } catch (\Throwable $e) {
            Log::error('failAndRefund failed', [
                'user_id' => $user->id,
                'transaction_id' => $transactionId,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);
            $this->alertAdminsRefundFailed($user, $amount, $orderType, $transactionId, $e->getMessage());
            return ['ok' => false, 'applied' => false, 'duplicate' => false,
                'message' => 'Refund could not be completed automatically.'];
        }
    }

    public function alertAdminsRefundFailed(User $user, float $amount, string $orderType, string $transactionId, string $error): void
    {
        try {
            $recipients = collect();
            if (Schema::hasTable('admins')) {
                $recipients = $recipients->merge(
                    DB::table('admins')->where('is_super_admin', 1)->pluck('email')
                );
            }
            $recipients->push((string) SystemSetting::get('agent_support_email', 'support@fuwa.ng'));
            $recipients = $recipients
                ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
                ->unique()->values();
            if ($recipients->isEmpty()) {
                return;
            }
            Mail::to($recipients->all())->queue(new AdminRefundFailureMail(
                $user->email, $amount, $orderType, $transactionId, $error
            ));
        } catch (\Throwable $alertError) {
            Log::warning('Refund failure admin alert could not be queued: ' . $alertError->getMessage());
        }
    }

    /**
     * Refund a verification purchase (NIN validation, IPE clearance)
     * back to the customer's wallet.
     *
     * The admin and status-sync refund paths historically passed the
     * VerificationResult reference_id to failAndRefund(), but the
     * wallet debit for a submission carries its own transaction id,
     * so the lookup never matched and the refund silently never
     * landed (owner report, 2026-12-08). This resolves the real
     * debit first: the wallet_transaction_id stored on the record at
     * submission time, a stored transaction_id that is genuinely a
     * wallet debit, or, for legacy records that stored neither, the
     * original debit found by its order-type wording and amount.
     */
    public function refundForVerification(User $user, float $amount, string $orderType, \App\Models\VerificationResult $record): bool
    {
        $txId = $this->resolveVerificationDebitId($user, $record, $amount);
        if ($txId === null) {
            Log::error('failAndRefund failed', [
                'user_id' => $user->id,
                'transaction_id' => $record->reference_id,
                'amount' => $amount,
                'error' => 'Original debit not found for verification record.',
            ]);
            $this->alertAdminsRefundFailed($user, $amount, $orderType, (string) $record->reference_id, 'Original debit not found for verification record.');
            return false;
        }

        return $this->failAndRefund($user, $amount, $orderType, $txId);
    }

    private function resolveVerificationDebitId(User $user, \App\Models\VerificationResult $record, float $amount): ?string
    {
        $data = is_array($record->response_data) ? $record->response_data : [];

        foreach (['wallet_transaction_id', 'transaction_id'] as $key) {
            $candidate = $data[$key] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $exists = Transaction::where('transaction_id', $candidate)
                    ->where('user_email', $user->email)
                    ->exists();
                if ($exists) {
                    return $candidate;
                }
            }
        }

        $patterns = match ($record->service_type) {
            'validation', 'nin_validation' => [
                'Document Validation (' . $record->identifier . ')%',
                'API: NIN Validation (' . $record->identifier . ')%',
            ],
            'ipe_clearance' => [
                'IPE Clearance Submission (' . $record->identifier . ')%',
                'API: IPE Clearance (' . $record->identifier . ')%',
            ],
            'personalization' => ['Personalization%'],
            'nin_modification' => ['NIN Modification%'],
            default => [],
        };
        $pattern = $patterns[0] ?? null;
        if ($pattern === null) {
            return null;
        }

        $candidates = Transaction::where('user_email', $user->email)
            ->where(function ($q) use ($patterns) {
                foreach ($patterns as $p) {
                    $q->orWhere('order_type', 'like', $p);
                }
            })
            ->where('status', '!=', 'refunded')
            ->get();

        $recordTime = $record->created_at ? $record->created_at->getTimestamp() : time();
        $candidates = $candidates->sortBy(function ($tx) use ($recordTime) {
            return $tx->created_at ? abs($tx->created_at->getTimestamp() - $recordTime) : PHP_INT_MAX;
        });

        foreach ($candidates as $tx) {
            $debited = round((float) $tx->balance_before - (float) $tx->balance_after, 2);
            if ($debited > 0 && abs($debited - $amount) <= 0.005) {
                return $tx->transaction_id;
            }
        }

        return null;
    }

    /**
     * Queue email and (when configured) SMS after a wallet refund is applied.
     */
    public function notifyWalletRefund(User $user, float $amount, string $reasonSummary, string $referenceId): void
    {
        try {
            Mail::to($user->email)->queue(new WalletRefundMail($user, $amount, $reasonSummary, $referenceId));
        } catch (\Throwable $e) {
            Log::warning('Wallet refund email queue failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        $phone = trim((string) ($user->number ?? ''));
        if ($phone === '') {
            return;
        }

        try {
            $provider = CustomApi::query()
                ->where('service_type', 'sms_gateway')
                ->where('status', true)
                ->orderByDesc('priority')
                ->first();
            if (!$provider) {
                return;
            }

            $site = (string) SystemSetting::get('site_name', config('app.name'));
            $message = $site . ': NGN ' . number_format($amount, 2) . ' refunded to your wallet. Ref: ' . $referenceId;

            app(SmsService::class)->send($provider, $phone, $message, null);
        } catch (\Throwable $e) {
            Log::warning('Wallet refund SMS failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Check if user balance is low and notify if necessary.
     */
    protected function checkLowBalance(User $user, float $newBalance): void
    {
        try {
            $threshold = (float) SystemSetting::get('low_balance_threshold', 500);
            
            if ($newBalance < $threshold) {
                $cacheKey = "low_balance_notif_{$user->id}";
                
                // Throttle: Send notification at most once per week
                if (!Cache::has($cacheKey)) {
                    Mail::to($user->email)->queue(new LowBalanceMail($user, $newBalance, $threshold));
                    Cache::put($cacheKey, true, now()->addDays(7));
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Failed to process low balance notification', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);
        }
    }
}

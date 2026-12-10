<?php

namespace App\Jobs;

use App\Models\ApiCenter;
use App\Models\BankDetail;
use App\Models\PaymentIntent;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\Payments\FundingCreditor;
use App\Services\Payments\FundingNetAmountResolver;
use App\Services\Payments\ManualCreditDetector;
use App\Support\DbTable;
use App\Support\PaymentProviderCredentials;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProcessPaymentWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 8;

    public function __construct(public int $paymentWebhookEventId)
    {
    }

    public function handle(): void
    {
        $event = PaymentWebhookEvent::query()->find($this->paymentWebhookEventId);
        if (!$event) {
            return;
        }

        if (in_array($event->processing_status, ['succeeded', 'ignored'], true)) {
            return;
        }

        $previousStatus = $event->processing_status;
        $previousError = $event->processing_error;

        $lock = null;
        try {
            $lockKey = "webhook_process_{$event->provider}_{$event->provider_event_id}_{$event->reference}";
            $lock = Cache::lock($lockKey, 30); // 30s lock
            if (!$lock->get()) {
                // Being processed elsewhere. Never report success
                // for work not done: back to pending and release
                // for retry; the scheduler sweep is the backstop
                // (Batch 11, P2-07).
                PaymentWebhookEvent::query()->where('id', $event->id)
                    ->whereNotIn('processing_status', ['succeeded', 'ignored'])
                    ->update(['processing_status' => 'pending']);
                $this->release(30);
                return;
            }
        } catch (\BadMethodCallException|\Throwable $e) {
            // Cache driver does not support atomic locks; proceed with database transaction-level safety
            $lock = null;
        }

        try {
            // Atomic claim. A fresh 'processing' row belongs to a
            // live worker; a stale one (worker died mid-process)
            // is reclaimed instead of stranding the payment.
            $claimed = PaymentWebhookEvent::query()
                ->where('id', $event->id)
                ->whereNotIn('processing_status', ['succeeded', 'ignored'])
                ->where(function ($q) {
                    $q->where('processing_status', '!=', 'processing')
                      ->orWhere('updated_at', '<=', now()->subMinutes(10));
                })
                ->update(['processing_status' => 'processing']);
            if ($claimed === 0) {
                $this->release(30);
                return;
            }

            if ($event->provider === 'paystack') {
                $this->processPaystack($event);
            } elseif ($event->provider === 'flutterwave') {
                $this->processFlutterwave($event);
            } elseif ($event->provider === 'payvessel') {
                $this->processPayvessel($event);
            } elseif ($event->provider === 'paymentpoint') {
                $this->processPaymentpoint($event);
            } elseif ($event->provider === 'palmpay') {
                $this->processPaymentpoint($event);
            } elseif ($event->provider === 'monnify') {
                $this->processMonnify($event);
            } else {
                $this->markIgnored($event, 'Unknown provider');
            }
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            PaymentWebhookEvent::query()->where('id', $event->id)->update([
                'processing_status' => 'failed',
                'processing_error' => $msg,
            ]);
            Log::error('Webhook processing failed: ' . $msg);
            // A payment that cannot be credited must shout, not sit in
            // a log until the customer complains. Alert once per
            // distinct failure; retries of the same failure stay quiet.
            if ($previousStatus !== 'failed' || $previousError !== $msg) {
                $this->alertAdminsOfFailure($event, $msg);
            }
            throw $e;
        } finally {
            if ($lock) {
                try {
                    $lock->release();
                } catch (\Throwable $e) {
                    // Ignore release errors
                }
            }
        }
    }

    private function markSucceeded(PaymentWebhookEvent $event): void
    {
        $current = PaymentWebhookEvent::query()->where('id', $event->id)->first();
        $error = (string) ($current?->processing_error ?? '');
        if (str_contains($error, 'Resolved via existing manual credit')) {
            PaymentWebhookEvent::query()->where('id', $event->id)->update([
                'processing_status' => 'succeeded',
                'processed_at' => now(),
            ]);
            return;
        }

        PaymentWebhookEvent::query()->where('id', $event->id)->update([
            'processing_status' => 'succeeded',
            'processing_error' => null,
            'processed_at' => now(),
        ]);
    }

    private function markIgnored(PaymentWebhookEvent $event, string $reason): void
    {
        PaymentWebhookEvent::query()->where('id', $event->id)->update([
            'processing_status' => 'ignored',
            'processing_error' => $reason,
            'processed_at' => now(),
        ]);
    }

    private function alertAdminsOfFailure(PaymentWebhookEvent $event, string $error): void
    {
        try {
            $recipients = collect();
            if (Schema::hasTable('admins')) {
                $recipients = $recipients->merge(
                    DB::table('admins')->where('is_super_admin', 1)->pluck('email')
                );
            }
            $supportEmail = (string) \App\Models\SystemSetting::get('agent_support_email', 'support@fuwa.ng');
            $recipients->push($supportEmail);

            $recipients = $recipients
                ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
                ->unique()
                ->values();

            if ($recipients->isEmpty()) {
                return;
            }

            \Illuminate\Support\Facades\Mail::to($recipients->all())
                ->send(new \App\Mail\AdminFundingFailureMail($event, $error));
        } catch (\Throwable $alertError) {
            Log::warning('Failed to send webhook failure alert: ' . $alertError->getMessage());
        }
    }

    public function findExistingManualCredit(User $user, float $amount, ?PaymentWebhookEvent $event = null): ?object
    {
        if (!$event) {
            return null;
        }
        return app(ManualCreditDetector::class)
            ->findExistingManualCredit($user, $amount, $event->created_at, (string) $event->reference);
    }

    private function creditWallet(User $user, float $amount, string $reference, string $label, ?PaymentWebhookEvent $event = null, string $fundingType = 'Card Funding', ?string $fullname = null): bool
    {
        if ($event) {
            $existingManual = $this->findExistingManualCredit($user, $amount, $event);
            if ($existingManual) {
                PaymentWebhookEvent::query()->where('id', $event->id)->update([
                    'processing_status' => 'succeeded',
                    'processing_error' => "Resolved via existing manual credit (Ref: {$existingManual->reference}, Amount: NGN " . number_format($existingManual->amount, 2) . ")",
                    'processed_at' => now(),
                ]);
                return false;
            }
        }

        // Throws when the credit is declined, so the event is
        // marked failed and retried, never succeeded (P1-19).
        $result = app(FundingCreditor::class)
            ->creditOnce($user, $amount, $reference, $label, $fundingType, $fullname);
        return $result['credited'];
    }

    /**
     * Resolve the wallet a payment belongs to (Batch 11, P2-08).
     * Exact matches only, scoped to the gateway and to active
     * virtual accounts. Zero-padding variants, cross-gateway
     * first() matches and the phone-tail LIKE fallback credited
     * strangers; ambiguity now fails loud (event failed, admin
     * alerted) instead of guessing with money.
     */
    public function findUserForPayment(
        ?string $email,
        ?string $accountNumber = null,
        ?string $accountReference = null,
        ?string $phone = null,
        ?string $gateway = null
    ): ?User {
        $rawAcct = trim((string) $accountNumber);
        if ($rawAcct !== '') {
            if (Schema::hasTable('virtual_accounts')) {
                $query = VirtualAccount::query()
                    ->where('account_number', $rawAcct)
                    ->where('status', 'active');
                if ($gateway) {
                    $query->where(function ($q) use ($gateway) {
                        $q->where('gateway', $gateway)->orWhereNull('gateway');
                    });
                }
                $userIds = $query->pluck('user_id')->filter()->unique()->values();
                if ($userIds->count() > 1) {
                    Log::warning('Virtual account number matches multiple users; refusing to guess', [
                        'account_number' => $rawAcct, 'gateway' => $gateway,
                    ]);
                    return null;
                }
                if ($userIds->count() === 1) {
                    $user = User::query()->find($userIds->first());
                    if ($user) {
                        return $user;
                    }
                }
            }

            if (Schema::hasTable('bank_details')) {
                $columns = match ($gateway) {
                    'payvessel' => ['psb9'],
                    'palmpay', 'paymentpoint' => ['palmpay'],
                    'monnify' => ['Wema_account', 'Moniepoint_account', 'Sterling_account', 'GTBank_account'],
                    default => ['psb9', 'palmpay', 'Wema_account', 'Moniepoint_account', 'Sterling_account', 'GTBank_account'],
                };
                $emails = BankDetail::query()
                    ->where(function ($q) use ($columns, $rawAcct) {
                        foreach ($columns as $column) {
                            $q->orWhere($column, $rawAcct);
                        }
                    })
                    ->pluck('email')->filter()->map(fn ($e) => strtolower(trim((string) $e)))->unique()->values();
                if ($emails->count() > 1) {
                    Log::warning('Bank account number matches multiple users; refusing to guess', [
                        'account_number' => $rawAcct, 'gateway' => $gateway,
                    ]);
                    return null;
                }
                if ($emails->count() === 1) {
                    $user = User::query()->whereRaw('LOWER(email) = ?', [$emails->first()])->first();
                    if ($user) {
                        return $user;
                    }
                }
            }
        }

        $accountReference = trim((string) $accountReference);
        if ($accountReference !== '') {
            if (Schema::hasTable('payment_intents')) {
                $intent = PaymentIntent::query()->where('reference', $accountReference)->first();
                if ($intent && $intent->user_id) {
                    $user = User::query()->find($intent->user_id);
                    if ($user) {
                        return $user;
                    }
                }
            }

            if (Schema::hasTable('virtual_accounts')) {
                $userIds = VirtualAccount::query()
                    ->where('status', 'active')
                    ->where(function ($q) use ($accountReference) {
                        $q->where('reference', $accountReference)
                          ->orWhere('provider_account_reference', $accountReference);
                    })
                    ->pluck('user_id')->filter()->unique()->values();
                if ($userIds->count() === 1) {
                    $user = User::query()->find($userIds->first());
                    if ($user) {
                        return $user;
                    }
                }
                if ($userIds->count() > 1) {
                    return null;
                }
            }

            if (Schema::hasTable('bank_details')) {
                $emails = BankDetail::query()
                    ->where('account_reference', $accountReference)
                    ->pluck('email')->filter()->map(fn ($e) => strtolower(trim((string) $e)))->unique()->values();
                if ($emails->count() === 1) {
                    $user = User::query()->whereRaw('LOWER(email) = ?', [$emails->first()])->first();
                    if ($user) {
                        return $user;
                    }
                }
                if ($emails->count() > 1) {
                    return null;
                }
            }
        }

        $email = trim((string) $email);
        if ($email !== '') {
            $users = User::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->limit(2)->get();
            if ($users->count() === 1) {
                return $users->first();
            }
            if ($users->count() > 1) {
                return null;
            }
        }

        // No phone fallback for money: a shared or changed number
        // suffix is not proof of ownership (P2-08).
        return null;
    }

    private function updateIntent(string $reference, string $gateway): void
    {
        $intent = PaymentIntent::query()->where('reference', $reference)->lockForUpdate()->first();
        if ($intent) {
            $intent->gateway = $gateway;
            $intent->status = 'succeeded';
            $intent->save();
        }
    }

    private function processPaystack(PaymentWebhookEvent $event): void
    {
        if (!$event->signature_valid) {
            $this->markIgnored($event, 'Invalid signature');
            return;
        }

        $payload = (array) $event->payload;
        $evt = (string) ($payload['event'] ?? '');
        if ($evt !== 'charge.success') {
            $this->markIgnored($event, 'Ignored event');
            return;
        }

        $obj = (array) ($payload['data'] ?? []);
        $reference = trim((string) ($obj['reference'] ?? ''));
        $status = Str::lower((string) ($obj['status'] ?? ''));
        $currency = Str::upper((string) ($obj['currency'] ?? ''));
        $amountKobo = (int) ($obj['amount'] ?? 0);
        $email = Str::lower(trim((string) ($obj['customer']['email'] ?? '')));
        $amount = round($amountKobo / 100, 2);

        if ($reference === '' || $status !== 'success' || $currency !== 'NGN' || $amount <= 0) {
            $this->markIgnored($event, 'Invalid payload');
            return;
        }


        $metadata = (array) ($obj['metadata'] ?? []);
        $altRef = trim((string) ($metadata['intent_reference'] ?? $metadata['reference'] ?? $obj['trxref'] ?? ''));
        if ($altRef !== '' && Schema::hasTable('payment_intents')) {
            if (!PaymentIntent::where('reference', $reference)->exists() && PaymentIntent::where('reference', $altRef)->exists()) {
                $reference = $altRef;
            }
        }

        $paymentType = (string) ($metadata['payment_type'] ?? '');
        $isAgentLicense = ($paymentType === 'agent_license') || str_starts_with($reference, 'LIC-');

        if ($isAgentLicense) {
            // A payment proves only what it was for. Licence credit
            // requires the pending checkout record created at init
            // for this exact reference; client-set metadata alone
            // (agent_id is set in the browser) proves nothing, and
            // the amount must cover the locked-in fee. The completed
            // checkout record is the processed marker: replays are
            // no-ops and cannot re-mark a revoked licence paid
            // (Batch 2, P0-10).
            $initTxn = \App\Models\AgentLicenseTransaction::where('reference', $reference)->first();
            if ($initTxn && $initTxn->status === 'completed') {
                $this->markSucceeded($event);
                return;
            }
            if (!$initTxn || $initTxn->status !== 'pending') {
                Log::warning('Licence webhook without a pending checkout record; ignored', [
                    'reference' => $reference,
                    'email' => $email,
                    'amount' => $amount,
                ]);
                $this->markIgnored($event, 'Licence payment without checkout record');
                return;
            }

            $owner = User::query()->find($initTxn->user_id);
            $metaAgentId = $metadata['agent_id'] ?? null;
            $metaUserId = $metadata['user_id'] ?? null;
            $ownershipOk = $owner
                && $email !== ''
                && Str::lower(trim((string) $owner->email)) === $email
                && ($metaAgentId === null || (int) $metaAgentId === (int) $initTxn->agent_id)
                && ($metaUserId === null || (int) $metaUserId === (int) $initTxn->user_id);
            if (!$ownershipOk) {
                Log::warning('Licence webhook ownership mismatch; ignored', [
                    'reference' => $reference,
                    'email' => $email,
                ]);
                $this->markIgnored($event, 'Licence payment ownership mismatch');
                return;
            }

            $expectedFee = (float) $initTxn->amount;
            if ($expectedFee <= 0 || $amount < ($expectedFee - 1)) {
                Log::warning('Licence webhook amount below locked-in fee; ignored', [
                    'reference' => $reference,
                    'expected' => $expectedFee,
                    'paid' => $amount,
                ]);
                $this->markIgnored($event, 'Licence payment below required fee');
                return;
            }

            DB::transaction(function () use ($owner, $amount, $reference, $obj) {
                $lockedTxn = \App\Models\AgentLicenseTransaction::where('reference', $reference)
                    ->lockForUpdate()->first();
                if (!$lockedTxn || $lockedTxn->status !== 'pending') {
                    return;
                }

                $agent = \App\Models\EnrollmentAgent::where('id', $lockedTxn->agent_id)
                    ->lockForUpdate()->first();
                if (!$agent) {
                    return;
                }

                $agent->update([
                    'license_status' => 'paid',
                    'license_fee_amount' => $amount,
                    'license_fee_paid' => (float) ($agent->license_fee_paid ?? 0) + $amount,
                    'license_payment_method' => 'paystack',
                    'license_payment_reference' => $reference,
                    'license_paid_at' => now(),
                    'license_rejection_reason' => null,
                ]);

                $lockedTxn->update([
                    'amount' => $amount,
                    'payment_method' => 'paystack',
                    'gateway_reference' => (string) ($obj['id'] ?? $reference),
                    'status' => 'completed',
                    'meta' => array_merge((array) ($lockedTxn->meta ?? []), ['gateway' => $obj]),
                ]);

                app(\App\Services\LicenseDiscountService::class)->completeByReference($reference);
            });

            $this->markSucceeded($event);
            return;
        }

        // Gateway charges are borne by the customer (owner's ruling,
        // restated 2026-12-10): the wallet is credited the amount
        // that remains after the gateway's charge, which is the
        // amount the customer set out to fund. Example: funding
        // 3,000 costs the customer 3,147.21 (1.5% + NGN 100 flat);
        // the wallet gets 3,000. The payload's own fee figure is
        // authoritative; the formula is only a fallback.
        $resolved = app(FundingNetAmountResolver::class)->paystack($obj);
        $fee = $resolved['fee'];
        $creditAmount = $resolved['net'];
        if ($creditAmount <= 0) {
            $this->markIgnored($event, 'Amount does not cover gateway charges');
            return;
        }

        DB::transaction(function () use ($email, $amount, $creditAmount, $fee, $reference, $event) {
            $user = $this->findUserForPayment($email, null, $reference, null, 'paystack');
            if (!$user) {
                throw new \RuntimeException("User not found for Paystack payment (email: '{$email}')");
            }

            $intent = PaymentIntent::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($intent && $intent->amount_expected !== null) {
                // Never refuse identified money over an amount
                // difference: bank and POS transfers land different
                // from what was typed, and refusing stranded seven
                // fundings between 2026-12-03 and 2026-12-10. Credit
                // the net that arrived and log the variance.
                $variance = abs((float) $intent->amount_expected - (float) $creditAmount);
                if ($variance > 1.00) {
                    Log::warning('Funding net differs from intent; crediting the net received', [
                        'reference' => $reference,
                        'expected' => (float) $intent->amount_expected,
                        'paid' => (float) $amount,
                        'gateway_charge' => (float) $fee,
                        'credited' => (float) $creditAmount,
                    ]);
                }
            }

            $this->creditWallet($user, (float) $creditAmount, $reference, 'Wallet Funding – Paystack', $event);
            $this->updateIntent($reference, 'paystack');
        });

        $this->markSucceeded($event);
    }

    private function processFlutterwave(PaymentWebhookEvent $event): void
    {
        $payload = (array) $event->payload;
        $evt = (string) ($payload['event'] ?? '');
        if ($evt !== 'charge.completed') {
            $this->markIgnored($event, 'Ignored event');
            return;
        }

        $obj = (array) ($payload['data'] ?? []);
        $txId = trim((string) ($obj['id'] ?? ''));
        $txRef = trim((string) ($obj['tx_ref'] ?? ''));

        $apiCenter = ApiCenter::first();
        $secret = PaymentProviderCredentials::flutterwave($apiCenter)['secret_key'];
        if (!$secret) {
            throw new \RuntimeException('Flutterwave is not configured');
        }

        $endpoint = ($txId !== '' && ctype_digit($txId))
            ? 'https://api.flutterwave.com/v3/transactions/' . $txId . '/verify'
            : 'https://api.flutterwave.com/v3/transactions/verify_by_reference?tx_ref=' . urlencode($txRef ?: $txId);

        $res = Http::timeout(45)->withHeaders(['Authorization' => 'Bearer ' . $secret])->get($endpoint);
        if (!$res->successful()) {
            throw new \RuntimeException('Unable to verify payment');
        }

        $ver = $res->json();
        $vd = $ver['data'] ?? null;
        $status = Str::lower((string) ($vd['status'] ?? ''));
        $currency = Str::upper((string) ($vd['currency'] ?? ''));
        $amount = round((float) ($vd['amount'] ?? 0), 2);
        $email = Str::lower(trim((string) ($vd['customer']['email'] ?? '')));
        $reference = trim((string) ($vd['tx_ref'] ?? $txRef ?: $txId));

        if ($status !== 'successful' || $currency !== 'NGN' || $reference === '' || $amount <= 0) {
            $this->markIgnored($event, 'Invalid verification data');
            return;
        }


        $resolved = app(FundingNetAmountResolver::class)->flutterwave((array) $vd);
        $creditAmount = $resolved['net'];
        if ($creditAmount <= 0) {
            $this->markIgnored($event, 'Amount does not cover gateway charges');
            return;
        }

        DB::transaction(function () use ($email, $amount, $creditAmount, $resolved, $reference, $event) {
            $user = $this->findUserForPayment($email, null, $reference, null, 'flutterwave');
            if (!$user) {
                throw new \RuntimeException("User not found for Flutterwave payment (email: '{$email}')");
            }

            $intent = PaymentIntent::query()->where('reference', $reference)->lockForUpdate()->first();
            if ($intent && $intent->amount_expected !== null) {
                // Wallet funding credits what actually arrived, never
                // what the user typed when starting the funding. Bank
                // and POS transfers routinely land short (charges
                // deducted on the way), and refusing identified money
                // over the difference stranded customers on
                // 2026-12-07 (2 kobo) and again on 2026-12-10
                // (expected more than the 3147.21 that arrived).
                // The variance is logged for the operators; the user
                // simply gets the amount that reached us.
                $variance = abs((float) $intent->amount_expected - (float) $creditAmount);
                if ($variance > 1.00) {
                    Log::warning('Funding net differs from intent; crediting the net received', [
                        'reference' => $reference,
                        'expected' => (float) $intent->amount_expected,
                        'paid' => (float) $amount,
                        'gateway_charge' => (float) $resolved['fee'],
                        'credited' => (float) $creditAmount,
                    ]);
                }
            }

            $this->creditWallet($user, (float) $creditAmount, $reference, 'Wallet Funding – Flutterwave', $event);
            $this->updateIntent($reference, 'flutterwave');
        });

        $this->markSucceeded($event);
    }

    private function processPayvessel(PaymentWebhookEvent $event): void
    {
        if (!$event->signature_valid) {
            $this->markIgnored($event, 'Invalid signature');
            return;
        }

        $payload = (array) $event->payload;
        $reference = trim((string) (
            $payload['transaction']['reference'] 
            ?? $payload['order']['reference'] 
            ?? $payload['reference'] 
            ?? $payload['transaction']['id'] 
            ?? $payload['id'] 
            ?? ''
        ));
        $settlementAmount = (float) (
            $payload['order']['settlement_amount']
            ?? $payload['transaction']['amount']
            ?? $payload['order']['amount']
            ?? $payload['amount']
            ?? 0
        );
        $email = Str::lower(trim((string) (
            $payload['customer']['email'] 
            ?? $payload['email'] 
            ?? $payload['order']['email'] 
            ?? ''
        )));
        $accountNumber = trim((string) (
            $payload['order']['bank_account']
            ?? $payload['order']['account_number']
            ?? $payload['order']['virtual_account_number']
            ?? $payload['virtual_account']['account_number']
            ?? $payload['transaction']['bank_account']
            ?? $payload['transaction']['account_number']
            ?? $payload['account_number']
            ?? $payload['bank_account']
            ?? ''
        ));
        $accountReference = trim((string) (
            $payload['order']['account_reference'] 
            ?? $payload['account_reference'] 
            ?? $payload['virtual_account']['reference'] 
            ?? ''
        ));

        if ($reference === '' || $settlementAmount <= 0) {
            $this->markIgnored($event, 'Invalid payload');
            return;
        }

        // Only an explicit success credits. A signed pending,
        // failed or reversal event must never fund a wallet, and
        // non-NGN money is not wallet money (Batch 2, P0-12).
        $pvEvent = Str::lower(trim((string) ($payload['event'] ?? $event->event_type ?? '')));
        $pvStatus = Str::lower(trim((string) (
            $payload['transaction']['status'] ?? $payload['order']['status']
            ?? $payload['status'] ?? ''
        )));
        $pvSuccessEvents = ['transfer.success', 'payment.successful', 'payment.success', 'charge.success', 'transaction.successful'];
        $pvSuccessStatuses = ['success', 'successful', 'completed', 'paid'];
        $pvExplicitSuccess = in_array($pvEvent, $pvSuccessEvents, true)
            || in_array($pvStatus, $pvSuccessStatuses, true);
        $pvExplicitFailure = ($pvStatus !== '' && !in_array($pvStatus, $pvSuccessStatuses, true))
            || str_contains($pvEvent, 'fail')
            || str_contains($pvEvent, 'pending')
            || str_contains($pvEvent, 'revers');
        if (!$pvExplicitSuccess || $pvExplicitFailure) {
            $this->markIgnored($event, 'Ignored non-success transaction');
            return;
        }
        $pvCurrency = Str::upper(trim((string) (
            $payload['order']['currency'] ?? $payload['transaction']['currency']
            ?? $payload['currency'] ?? ''
        )));
        if ($pvCurrency !== '' && $pvCurrency !== 'NGN') {
            $this->markIgnored($event, 'Unsupported currency');
            return;
        }


        DB::transaction(function () use ($email, $accountNumber, $accountReference, $settlementAmount, $reference, $event, $payload) {
            $user = $this->findUserForPayment($email, $accountNumber, $accountReference, null, 'payvessel');
            if (!$user) {
                throw new \RuntimeException("User not found for PayVessel payment (email: '{$email}', acct: '{$accountNumber}')");
            }

            $resolved = app(FundingNetAmountResolver::class)->payvessel($payload, $user);
            $this->creditWallet($user, (float) $resolved['net'], $reference, 'Wallet Funding – Automatic Funding', $event, 'Automatic Funding', 'From 9PSB Bank');
        });

        $this->markSucceeded($event);
    }

    private function processPaymentpoint(PaymentWebhookEvent $event): void
    {
        if (!$event->signature_valid) {
            $this->markIgnored($event, 'Invalid signature');
            return;
        }

        $payload = (array) $event->payload;
        $reference = trim((string) (
            $payload['transaction_id'] 
            ?? $payload['reference'] 
            ?? $payload['order_id'] 
            ?? $payload['data']['reference'] 
            ?? $payload['data']['transaction_id'] 
            ?? ''
        ));
        $settlementAmount = (float) (
            $payload['settlement_amount'] 
            ?? $payload['amount'] 
            ?? $payload['data']['settlement_amount'] 
            ?? $payload['data']['amount'] 
            ?? 0
        );
        $email = Str::lower(trim((string) (
            $payload['customer']['email'] 
            ?? $payload['email'] 
            ?? $payload['data']['customer']['email'] 
            ?? ''
        )));
        $accountNumber = trim((string) (
            $payload['account_number']
            ?? $payload['bank_account_number']
            ?? $payload['recipient_account_number']
            ?? $payload['destination_account_number']
            ?? $payload['data']['account_number']
            ?? $payload['order']['account_number']
            ?? ''
        ));
        $phone = trim((string) (
            $payload['customer']['phone'] 
            ?? $payload['phone'] 
            ?? $payload['data']['customer']['phone'] 
            ?? ''
        ));
        $status = Str::lower(trim((string) (
            $payload['transaction_status'] ?? $payload['status']
            ?? $payload['data']['transaction_status'] ?? $payload['data']['status'] ?? ''
        )));
        $ppEvent = Str::lower(trim((string) ($payload['event'] ?? $event->event_type ?? '')));

        // Explicit success only: an absent status used to credit.
        $ppExplicitSuccess = in_array($status, ['success', 'successful', 'completed', 'paid'], true)
            || in_array($ppEvent, ['transfer.success', 'payment.successful', 'payment.success', 'charge.success'], true);
        if (!$ppExplicitSuccess) {
            $this->markIgnored($event, 'Ignored non-success transaction');
            return;
        }
        $ppCurrency = Str::upper(trim((string) (
            $payload['currency'] ?? $payload['data']['currency'] ?? ''
        )));
        if ($ppCurrency !== '' && $ppCurrency !== 'NGN') {
            $this->markIgnored($event, 'Unsupported currency');
            return;
        }

        if ($reference === '' || $settlementAmount <= 0) {
            $this->markIgnored($event, 'Invalid payload');
            return;
        }


        DB::transaction(function () use ($email, $accountNumber, $phone, $settlementAmount, $reference, $event, $payload) {
            $user = $this->findUserForPayment($email, $accountNumber, null, $phone, $event->provider);
            if (!$user) {
                throw new \RuntimeException("User not found for PalmPay payment (email: '{$email}', acct: '{$accountNumber}')");
            }

            $resolved = app(FundingNetAmountResolver::class)->paymentpoint($payload);
            $this->creditWallet($user, (float) $resolved['net'], $reference, 'Wallet Funding – Automatic Funding', $event, 'Automatic Funding', 'PalmPay');
        });

        $this->markSucceeded($event);
    }

    private function processMonnify(PaymentWebhookEvent $event): void
    {
        if (!$event->signature_valid) {
            $this->markIgnored($event, 'Invalid signature');
            return;
        }

        $payload = (array) $event->payload;
        $eventType = (string) ($payload['eventType'] ?? '');
        if ($eventType !== 'SUCCESSFUL_TRANSACTION') {
            $this->markIgnored($event, 'Ignored event: ' . $eventType);
            return;
        }

        $data = (array) ($payload['eventData'] ?? []);
        $reference = trim((string) ($data['transactionReference'] ?? $data['paymentReference'] ?? ''));
        $currency = Str::upper((string) ($data['currency'] ?? 'NGN'));
        $email = Str::lower(trim((string) ($data['customer']['email'] ?? $data['customerEmailAddress'] ?? '')));
        $accountNumber = trim((string) (
            $data['destinationAccountInformation']['accountNumber']
            ?? $data['accountDetails']['accountNumber']
            ?? $data['destinationAccountNumber']
            ?? $data['accountNumber']
            ?? ''
        ));
        $accountReference = trim((string) ($data['accountReference'] ?? ''));

        $amount = null;
        if (isset($data['settlementAmount'])) {
            $amount = (float) $data['settlementAmount'];
        } elseif (isset($data['amountPaid'])) {
            $amount = (float) $data['amountPaid'];
        }
        $amount = $amount !== null ? round((float) $amount, 2) : 0.0;

        if ($reference === '' || $currency !== 'NGN' || $amount <= 0) {
            $this->markIgnored($event, 'Invalid payload');
            return;
        }


        $resolved = app(FundingNetAmountResolver::class)->monnify($data);
        $creditAmount = $resolved['net'];
        if ($creditAmount <= 0) {
            $this->markIgnored($event, 'Amount does not cover gateway charges');
            return;
        }

        DB::transaction(function () use ($email, $accountNumber, $accountReference, $creditAmount, $reference, $event) {
            $user = $this->findUserForPayment($email, $accountNumber, $accountReference, null, 'monnify');
            if (!$user) {
                throw new \RuntimeException("User not found for Monnify payment (email: '{$email}', acct: '{$accountNumber}')");
            }

            $this->creditWallet($user, (float) $creditAmount, $reference, 'Wallet Funding – Monnify', $event, 'Automatic Funding', 'Monnify');
        });

        $this->markSucceeded($event);
    }
}

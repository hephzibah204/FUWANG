<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ApiCenter;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Support\DbTable;
use App\Support\PaymentProviderCredentials;
use App\Jobs\ProcessPaymentWebhookEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class WebhookController extends Controller
{
    private function getHeaderValue(Request $request, string $name): ?string
    {
        $direct = $request->header($name);
        if (is_string($direct) && $direct !== '') {
            return $direct;
        }

        $alt = strtoupper(str_replace('-', '_', $name));
        $serverKey = 'HTTP_' . $alt;
        $serverVal = $request->server($serverKey);
        if (is_string($serverVal) && $serverVal !== '') {
            return $serverVal;
        }

        return null;
    }

    private function hasPaymentTransactionsTable(): bool
    {
        return Schema::hasTable('payment_transactions');
    }

    private function hasFundingHistoryTable(): bool
    {
        return Schema::hasTable('funding_history');
    }

    private function hasFundingsTable(): bool
    {
        return Schema::hasTable('fundings');
    }

    private function transactionAlreadyProcessed(string $reference): bool
    {
        // Completed wallet credit only; a fundings row can be a
        // manual funding request that moved no money (P1-19).
        return app(\App\Services\Payments\FundingCreditor::class)->alreadyCredited($reference);
    }

    private function ensureWebhookEventsTable(): void
    {
        if (!Schema::hasTable('payment_webhook_events')) {
            try {
                Schema::create('payment_webhook_events', function (Blueprint $table) {
                    $table->id();
                    $table->string('provider', 50)->index();
                    $table->string('event_type', 100)->nullable();
                    $table->string('provider_event_id', 191)->nullable()->index();
                    $table->string('reference', 191)->nullable()->index();
                    $table->string('email', 191)->nullable()->index();
                    $table->decimal('amount', 18, 2)->nullable();
                    $table->string('currency', 10)->nullable();
                    $table->boolean('signature_valid')->default(false);
                    $table->text('signature')->nullable();
                    $table->json('payload')->nullable();
                    $table->string('processing_status', 50)->default('pending')->index();
                    $table->text('processing_error')->nullable();
                    $table->timestamp('processed_at')->nullable();
                    $table->timestamps();

                    $table->index(['provider', 'provider_event_id'], 'idx_pwe_provider_event');
                });
            } catch (\Throwable $e) {
                Log::warning('Unable to auto-create payment_webhook_events table: ' . $e->getMessage());
            }
        }
    }

    private function enqueueEvent(PaymentWebhookEvent $event): void
    {
        try {
            ProcessPaymentWebhookEvent::dispatchSync($event->id);
        } catch (\Throwable $e) {
            Log::error('Synchronous payment processing encountered error, falling back to background queue: ' . $e->getMessage(), [
                'event_id' => $event->id,
            ]);
            ProcessPaymentWebhookEvent::dispatch($event->id);
        }
    }

    private function eventAlreadyLogged(string $provider, ?string $providerEventId): bool
    {
        if (!$providerEventId) {
            return false;
        }
        $this->ensureWebhookEventsTable();
        return PaymentWebhookEvent::where('provider', $provider)
            ->where('provider_event_id', $providerEventId)
            ->exists();
    }

    /**
     * Store a delivery insert-first (Batch 11, P2-06, P2-07).
     * One row per (provider, provider_event_id): a redelivery of
     * an unfinished event revives and re-enqueues it instead of
     * being ignored, and an early non-success event no longer
     * poisons the later success for the same transaction. A
     * succeeded event stays succeeded; nothing re-credits.
     */
    private function storeEvent(
        string $provider,
        ?string $eventType,
        ?string $providerEventId,
        ?string $reference,
        ?string $email,
        ?float $amount,
        ?string $currency,
        bool $signatureValid,
        ?string $signature,
        array $payload
    ): PaymentWebhookEvent {
        $this->ensureWebhookEventsTable();

        if ($providerEventId) {
            $existing = PaymentWebhookEvent::where('provider', $provider)
                ->where('provider_event_id', $providerEventId)
                ->first();
            if ($existing) {
                if ($existing->processing_status === 'succeeded') {
                    return $existing;
                }
                if ($existing->processing_status === 'ignored'
                    && $existing->event_type === $eventType
                    && !$reference) {
                    return $existing;
                }
                $existing->update([
                    'event_type' => $eventType ?: $existing->event_type,
                    'reference' => $reference ?: $existing->reference,
                    'email' => $email ?: $existing->email,
                    'amount' => $amount ?? $existing->amount,
                    'currency' => $currency ?: $existing->currency,
                    'signature_valid' => $signatureValid || $existing->signature_valid,
                    'signature' => $signature ?: $existing->signature,
                    'payload' => $payload,
                    'processing_status' => 'pending',
                    'processing_error' => null,
                    'processed_at' => null,
                ]);
                return $existing->refresh();
            }
        }

        $status = 'pending';
        if ($reference && $this->transactionAlreadyProcessed($reference)) {
            $status = 'ignored';
        }

        try {
            return PaymentWebhookEvent::create([
                'provider' => $provider,
                'event_type' => $eventType,
                'provider_event_id' => $providerEventId,
                'reference' => $reference,
                'email' => $email,
                'amount' => $amount,
                'currency' => $currency,
                'signature_valid' => $signatureValid,
                'signature' => $signature,
                'payload' => $payload,
                'processing_status' => $status,
                'processed_at' => $status === 'ignored' ? now() : null,
                'processing_error' => $status === 'ignored' ? 'Already processed' : null,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Unique (provider, provider_event_id): a concurrent
            // delivery won the insert. Use its row.
            if ($providerEventId) {
                $existing = PaymentWebhookEvent::where('provider', $provider)
                    ->where('provider_event_id', $providerEventId)
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }
            throw $e;
        }
    }

    private function logFunding(string $email, float $amount, string $reference, string $description, string $fundingType, string $fullname): void
    {
        if ($this->hasFundingsTable()) {
            DB::table('fundings')->insert([
                'email' => $email,
                'amount' => $amount,
                'reference' => $reference,
                'description' => $description,
                'funding_type' => $fundingType,
                'fullname' => $fullname,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($this->hasPaymentTransactionsTable() && DbTable::isBaseTable('payment_transactions')) {
            DB::table('payment_transactions')->insert([
                'reference' => $reference,
                'email' => $email,
                'amount' => $amount,
                'description' => $description,
            ]);
        }

        if ($this->hasFundingHistoryTable() && DbTable::isBaseTable('funding_history')) {
            DB::table('funding_history')->insert([
                'funding_type' => $fundingType,
                'email' => $email,
                'fullname' => $fullname,
                'amount' => $amount,
                'date' => now(),
            ]);
        }
    }

    private function resolveUserEmailFromAccount(?string $accountNumber): ?string
    {
        // Exact account number only; zero-padding variants
        // credited strangers (Batch 11, P2-08). Ambiguity
        // resolves to nobody, never to first().
        $raw = trim((string) $accountNumber);
        if ($raw === '') {
            return null;
        }

        $emails = collect();
        if (Schema::hasTable('virtual_accounts')) {
            $userIds = DB::table('virtual_accounts')
                ->where('account_number', $raw)
                ->where('status', 'active')
                ->pluck('user_id')->filter()->unique();
            if ($userIds->count() > 1) {
                return null;
            }
            if ($userIds->count() === 1) {
                $emails->push(DB::table('users')->where('id', $userIds->first())->value('email'));
            }
        }

        if (Schema::hasTable('bank_details')) {
            $found = DB::table('bank_details')
                ->where(function ($q) use ($raw) {
                    $q->where('psb9', $raw)
                      ->orWhere('palmpay', $raw)
                      ->orWhere('Wema_account', $raw)
                      ->orWhere('Sterling_account', $raw)
                      ->orWhere('Moniepoint_account', $raw)
                      ->orWhere('GTBank_account', $raw);
                })
                ->pluck('email');
            $emails = $emails->merge($found);
        }

        $emails = $emails->filter()->map(fn ($e) => strtolower(trim((string) $e)))->unique()->values();
        return $emails->count() === 1 ? $emails->first() : null;
    }

    public function handlePayvessel(Request $request)
    {
        if ($request->isMethod('GET')) {
            return response()->json(['status' => true, 'message' => 'PayVessel webhook endpoint active'], 200);
        }

        // Source-IP whitelist (PayVessel approval 2026-12-18:
        // 3.255.23.38). REMOTE_ADDR is the real TCP peer; the
        // forwarded headers are spoofable under trustProxies('*'),
        // so they are never used for this check. Signature
        // verification below remains mandatory either way.
        $allowedIps = \App\Support\PayvesselVirtualAccountPayload::webhookIps();
        $remoteAddr = (string) $request->server('REMOTE_ADDR', '');
        if ($allowedIps !== [] && !in_array($remoteAddr, $allowedIps, true)) {
            Log::warning('Payvessel webhook rejected: source IP not whitelisted', ['ip' => $remoteAddr]);
            return response()->json(['message' => 'Permission denied'], 403);
        }

        $payload = $request->getContent();
        $signature = $this->getHeaderValue($request, 'PAYVESSEL_HTTP_SIGNATURE')
            ?: $this->getHeaderValue($request, 'payvessel-http-signature')
            ?: $this->getHeaderValue($request, 'payvessel-signature')
            ?: $this->getHeaderValue($request, 'x-payvessel-signature')
            ?: $request->header('payvessel-http-signature')
            ?: $request->header('PAYVESSEL_HTTP_SIGNATURE')
            ?: $request->header('payvessel-signature')
            ?: $request->header('x-payvessel-signature');

        $apiCenter = ApiCenter::first();
        $pv = PaymentProviderCredentials::payvessel($apiCenter);
        $secret = $pv['secret_key'] ?? ($apiCenter?->payvessel_secret_key ?: config('services.payvessel.secret_key'));
        if (!$secret && Schema::hasTable('payvessel_details')) {
            $secret = DB::table('payvessel_details')->value('payvessel_secret_key');
        }
        $apiKey = $pv['api_key'] ?? ($apiCenter?->payvessel_api_key ?: config('services.payvessel.api_key'));

        if (!$secret && !$apiKey) {
            Log::error('Payvessel credentials not found in ApiCenter or services config');
            return response()->json(['message' => 'API credentials not found'], 400);
        }

        $hashSecret = $secret ? hash_hmac('sha512', $payload, (string) $secret) : null;
        $hashApi = $apiKey ? hash_hmac('sha512', $payload, (string) $apiKey) : null;
        $signatureValid = ($signature && $hashSecret && hash_equals(strtolower((string) $hashSecret), strtolower((string) $signature)))
            || ($signature && $hashApi && hash_equals(strtolower((string) $hashApi), strtolower((string) $signature)));

        if (!$signatureValid) {
            Log::warning('Payvessel signature validation failed', ['ip' => $remoteAddr]);
            return response()->json(['message' => 'Permission denied'], 403);
        }

        $data = json_decode($payload, true) ?: [];
        $reference = $data['transaction']['reference'] 
            ?? $data['reference'] 
            ?? $data['order']['reference'] 
            ?? $data['order']['tracking_reference'] 
            ?? $data['transaction']['id'] 
            ?? null;

        $settlementAmount = floatval(
            $data['order']['settlement_amount'] 
            ?? $data['transaction']['amount'] 
            ?? $data['order']['amount'] 
            ?? $data['data']['order']['settlement_amount'] 
            ?? $data['data']['transaction']['amount'] 
            ?? $data['amount'] 
            ?? 0
        );

        $accountNumber = $data['order']['bank_account'] 
            ?? $data['order']['account_number'] 
            ?? $data['virtual_account']['account_number'] 
            ?? $data['virtual_account_number'] 
            ?? $data['transaction']['bank_account'] 
            ?? $data['transaction']['account_number'] 
            ?? $data['data']['order']['bank_account'] 
            ?? $data['data']['order']['account_number'] 
            ?? $data['data']['bank_account'] 
            ?? $data['data']['account_number'] 
            ?? $data['bank_account'] 
            ?? $data['account_number'] 
            ?? null;

        $email = $data['customer']['email'] ?? $data['email'] ?? $data['data']['customer']['email'] ?? null;
        if (!$email && $accountNumber) {
            $email = $this->resolveUserEmailFromAccount($accountNumber);
        }

        if (!$reference) {
            return response()->json(['message' => 'Invalid payload: missing reference'], 400);
        }

        $event = $this->storeEvent(
            'payvessel',
            (string) ($data['event'] ?? ''),
            (string) ($data['transaction']['id'] ?? $reference),
            (string) $reference,
            $email ? (string) $email : null,
            (float) $settlementAmount,
            (string) ($data['order']['currency'] ?? 'NGN'),
            true,
            (string) $signature,
            (array) $data
        );

        if ($event->processing_status === 'pending') {
            $this->enqueueEvent($event);
        }

        return response()->json(['message' => 'Accepted'], 200);
    }

    private function handlePaymentpointLike(Request $request, string $provider)
    {
        if ($request->isMethod('GET')) {
            return response()->json(['status' => true, 'message' => ucfirst($provider) . ' webhook endpoint active'], 200);
        }

        $payload = $request->getContent();
        $signature = $this->getHeaderValue($request, 'PAYMENTPOINT_SIGNATURE')
            ?: $this->getHeaderValue($request, 'paymentpoint-signature')
            ?: $this->getHeaderValue($request, 'palmpay-signature')
            ?: $this->getHeaderValue($request, 'PALMPAY_SIGNATURE')
            ?: $this->getHeaderValue($request, 'HTTP_PALMPAY_SIGNATURE')
            ?: $this->getHeaderValue($request, 'HTTP_PAYMENTPOINT_SIGNATURE')
            ?: $request->header('paymentpoint-signature')
            ?: $request->header('PAYMENTPOINT_SIGNATURE')
            ?: $request->header('palmpay-signature')
            ?: $request->header('PALMPAY_SIGNATURE')
            ?: $request->header('x-palmpay-signature')
            ?: $request->header('x-paymentpoint-signature');
        
        $apiCenter = ApiCenter::first();
        $secret = $apiCenter?->paypoint_secret_key;
        if (!$secret && Schema::hasTable('paypoint_details')) {
            $secret = DB::table('paypoint_details')->value('paypoint_secret_key');
        }
        if (!$secret) {
            $secret = config('services.paymentpoint.secret_key') ?: config('services.palmpay.secret_key');
        }
        if (!$secret) {
            return response()->json(['message' => 'API credentials not found'], 400);
        }

        $hash = hash_hmac('sha256', $payload, $secret);

        if (!$signature || !hash_equals(strtolower((string) $hash), strtolower((string) $signature))) {
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $data = json_decode($payload, true) ?: [];
        $reference = $data['transaction_id'] ?? $data['reference'] ?? $data['data']['transaction_id'] ?? null;
        $settlementAmount = floatval($data['settlement_amount'] ?? $data['amount'] ?? $data['data']['settlement_amount'] ?? $data['data']['amount'] ?? 0);
        $email = $data['customer']['email'] ?? $data['email'] ?? $data['data']['customer']['email'] ?? null;
        $status = $data['transaction_status'] ?? $data['status'] ?? $data['data']['status'] ?? null;
        $accountNumber = $data['account_number'] 
            ?? $data['bank_account_number'] 
            ?? $data['recipient_account_number'] 
            ?? $data['virtual_account_number'] 
            ?? $data['data']['account_number'] 
            ?? null;

        if (!$email && $accountNumber) {
            $email = $this->resolveUserEmailFromAccount($accountNumber);
        }

        if (!$reference) {
            return response()->json(['message' => 'Invalid payload: missing reference'], 400);
        }

        if ($status && !in_array(strtolower((string) $status), ['success', 'successful', 'completed'], true)) {
            return response()->json(['message' => 'Ignored non-success transaction'], 200);
        }

        $event = $this->storeEvent(
            $provider,
            (string) ($data['event'] ?? ''),
            (string) ($data['transaction_id'] ?? $reference),
            (string) $reference,
            $email ? (string) $email : null,
            (float) $settlementAmount,
            (string) ($data['currency'] ?? 'NGN'),
            true,
            (string) $signature,
            (array) $data
        );

        if ($event->processing_status === 'pending') {
            $this->enqueueEvent($event);
        }

        return response()->json(['message' => 'Accepted'], 200);
    }

    public function handlePalmpay(Request $request)
    {
        return $this->handlePaymentpointLike($request, 'palmpay');
    }

    public function handlePaymentpoint(Request $request)
    {
        return $this->handlePaymentpointLike($request, 'paymentpoint');
    }

    public function handlePaystack(Request $request)
    {
        $payload = $request->getContent();
        $sig = (string) $request->header('x-paystack-signature', '');

        $apiCenter = ApiCenter::first();
        $secret = PaymentProviderCredentials::paystack($apiCenter)['secret_key'];
        if (!$secret) {
            return response()->json(['message' => 'API credentials not found'], 400);
        }

        $calc = hash_hmac('sha512', $payload, $secret);
        if (!hash_equals($calc, $sig)) {
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $data = json_decode($payload, true);
        $evt = (string) ($data['event'] ?? '');
        $obj = $data['data'] ?? [];
        if ($evt !== 'charge.success') {
            $event = $this->storeEvent('paystack', $evt, (string) ($obj['id'] ?? null), null, null, null, null, true, $sig, (array) $data);
            return response()->json(['message' => 'Accepted'], 200);
        }

        $reference = (string) ($obj['reference'] ?? '');
        $status = strtolower((string) ($obj['status'] ?? ''));
        $currency = strtoupper((string) ($obj['currency'] ?? ''));
        $amountKobo = (int) ($obj['amount'] ?? 0);
        $email = (string) ($obj['customer']['email'] ?? '');

        $amount = round($amountKobo / 100, 2);

        // A previous delivery may have been recorded before its wallet transaction failed.
        $this->ensureWebhookEventsTable();
        $retry = PaymentWebhookEvent::query()
            ->where('provider', 'paystack')
            ->where('event_type', 'charge.success')
            ->where('signature_valid', true)
            ->where('provider_event_id', (string) ($obj['id'] ?? $reference))
            ->where('reference', $reference)
            ->whereIn('processing_status', ['pending', 'failed'])
            ->oldest('id')
            ->first();
        if ($retry) {
            $this->enqueueEvent($retry);
            return response()->json(['message' => 'Accepted'], 200);
        }

        $event = $this->storeEvent(
            'paystack',
            $evt,
            (string) ($obj['id'] ?? $reference),
            (string) $reference,
            (string) $email,
            (float) $amount,
            (string) $currency,
            true,
            $sig,
            (array) $data
        );
        if ($event->processing_status === 'pending') {
            $this->enqueueEvent($event);
        }

        return response()->json(['message' => 'Accepted'], 200);
    }

    public function handleFlutterwave(Request $request)
    {
        $payload = $request->getContent();
        $data = json_decode($payload, true);

        $secretHash = (string) (config('services.flutterwave.webhook_hash') ?: '');
        $incomingHash = (string) ($request->header('verif-hash', '') ?: $request->header('verifi-hash', ''));
        if ($secretHash === '') {
            $event = $this->storeEvent('flutterwave', (string) ($data['event'] ?? ''), null, null, null, null, null, false, $incomingHash ?: null, (array) $data);
            return response()->json(['message' => 'Webhook secret not configured'], 403);
        }
        // Use timing-safe comparison to prevent timing-attack enumeration of the secret
        if (!hash_equals($secretHash, $incomingHash)) {
            $event = $this->storeEvent('flutterwave', (string) ($data['event'] ?? ''), null, null, null, null, null, false, $incomingHash ?: null, (array) $data);
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $evt = (string) ($data['event'] ?? '');
        if ($evt !== 'charge.completed') {
            $event = $this->storeEvent('flutterwave', $evt, null, null, null, null, null, true, $incomingHash ?: null, (array) $data);
            return response()->json(['message' => 'Accepted'], 200);
        }

        $obj = $data['data'] ?? [];
        $txId = (string) ($obj['id'] ?? '');
        $txRef = (string) ($obj['tx_ref'] ?? '');

        $event = $this->storeEvent(
            'flutterwave',
            $evt,
            $txId !== '' ? $txId : null,
            $txRef !== '' ? $txRef : null,
            null,
            null,
            null,
            true,
            $incomingHash ?: null,
            (array) $data
        );
        if ($event->processing_status === 'pending') {
            $this->enqueueEvent($event);
        }

        return response()->json(['message' => 'Accepted'], 200);
    }

    public function handleFlutterwaveCard(Request $request)
    {
        $payload = $request->getContent();
        $data = json_decode($payload, true) ?: [];

        $secretHash = (string) (config('services.flutterwave.webhook_hash') ?: '');
        $incomingHash = (string) ($request->header('verif-hash', '') ?: $request->header('verifi-hash', ''));

        // Fail closed: an unconfigured hash must never mean
        // "accept unsigned", or anyone can POST a card balance
        // (Batch 2, P0-11).
        if ($secretHash === '') {
            $this->storeEvent('flutterwave_card', (string) ($data['event'] ?? 'card.event'), null, null, null, null, null, false, $incomingHash ?: null, (array) $data);
            return response()->json(['message' => 'Webhook secret not configured'], 403);
        }
        if (!hash_equals($secretHash, $incomingHash)) {
            $this->storeEvent('flutterwave_card', (string) ($data['event'] ?? 'card.event'), null, null, null, null, null, false, $incomingHash ?: null, (array) $data);
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $evt = (string) ($data['event'] ?? 'card.event');
        $cardData = $data['data'] ?? [];
        $providerCardId = (string) ($cardData['id'] ?? $cardData['card_id'] ?? '');

        $this->storeEvent(
            'flutterwave_card',
            $evt,
            $providerCardId !== '' ? $providerCardId : null,
            null,
            null,
            null,
            null,
            true,
            $incomingHash ?: null,
            (array) $data
        );

        if (!empty($providerCardId)) {
            $card = \App\Models\VirtualCard::where('provider_card_id', $providerCardId)->first();
            if ($card) {
                if (isset($cardData['amount'])) {
                    $card->balance = (float) $cardData['amount'];
                }
                if (isset($cardData['is_active'])) {
                    $card->status = $cardData['is_active'] ? 'active' : 'inactive';
                }
                $card->save();
            }
        }

        return response()->json(['message' => 'Accepted'], 200);
    }

    public function handleMonnify(Request $request)
    {
        $payload = $request->getContent();
        $sig = $this->getHeaderValue($request, 'monnify-signature')
            ?: $this->getHeaderValue($request, 'MONNIFY_SIGNATURE')
            ?: $request->header('monnify-signature');

        $apiCenter = ApiCenter::first();
        $clientSecret = PaymentProviderCredentials::monnify($apiCenter)['secret_key'];
        if (!$clientSecret) {
            return response()->json(['message' => 'API credentials not found'], 400);
        }

        $calc = hash_hmac('sha512', $payload, $clientSecret);
        if (!$sig || !hash_equals(strtolower((string) $calc), strtolower((string) $sig))) {
            $data = json_decode($payload, true) ?: [];
            $this->storeEvent('monnify', (string) ($data['eventType'] ?? ''), null, null, null, null, null, false, $sig, (array) $data);
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $data = json_decode($payload, true) ?: [];
        $eventType = (string) ($data['eventType'] ?? '');
        $eventData = (array) ($data['eventData'] ?? []);

        $reference = (string) ($eventData['transactionReference'] ?? $eventData['paymentReference'] ?? '');
        $email = (string) (($eventData['customer']['email'] ?? $eventData['customerEmailAddress'] ?? '') ?: '');

        $accountNumber = $eventData['destinationAccountInformation']['accountNumber'] ?? null;
        if ($email === '' && $accountNumber && Schema::hasTable('bank_details')) {
            $email = (string) (DB::table('bank_details')
                ->where('Wema_account', $accountNumber)
                ->orWhere('Moniepoint_account', $accountNumber)
                ->orWhere('Sterling_account', $accountNumber)
                ->orWhere('GTBank_account', $accountNumber)
                ->value('email') ?? '');
        }

        $amount = null;
        if (isset($eventData['settlementAmount'])) {
            $amount = (float) $eventData['settlementAmount'];
        } elseif (isset($eventData['amountPaid'])) {
            $amount = (float) $eventData['amountPaid'];
        }

        $currency = (string) ($eventData['currency'] ?? 'NGN');

        $event = $this->storeEvent(
            'monnify',
            $eventType,
            $reference !== '' ? $reference : null,
            $reference !== '' ? $reference : null,
            $email !== '' ? $email : null,
            $amount,
            $currency,
            true,
            $sig,
            (array) $data
        );

        if ($event->processing_status === 'pending') {
            $this->enqueueEvent($event);
        }

        return response()->json(['message' => 'Accepted'], 200);
    }
}

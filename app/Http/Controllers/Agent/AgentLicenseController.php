<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\AgentLicenseTransaction;
use App\Models\ApiCenter;
use App\Models\EnrollmentAgent;
use App\Services\LicenseDiscountService;
use App\Services\WalletService;
use App\Support\PaymentProviderCredentials;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AgentLicenseController extends Controller
{
    /**
     * Get License Information and active pricing for modal/UI
     */
    public function getLicenseInfo()
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return response()->json(['status' => false, 'message' => 'Agent profile not found.'], 404);
        }

        $effectiveFee = EnrollmentAgent::getEffectiveLicenseFee();
        $isPromo = EnrollmentAgent::isPromoActive();
        $promoEndsAt = EnrollmentAgent::licensePromoEndsAt();
        $promoPrice = EnrollmentAgent::configuredLicensePrice('agent_license_promo_price');
        $regularPrice = EnrollmentAgent::configuredLicensePrice('agent_license_regular_price');

        $manualFunding = DB::table('manual_funding')->first();

        return response()->json([
            'status' => true,
            'agent' => [
                'id' => $agent->id,
                'full_name' => $agent->full_name,
                'company_agent_code' => $agent->company_agent_code,
                'license_status' => $agent->license_status,
                'license_fee_paid' => $agent->license_fee_paid,
                'license_payment_method' => $agent->license_payment_method,
                'license_payment_reference' => $agent->license_payment_reference,
                'license_paid_at' => $agent->license_paid_at?->format('d M Y, h:i A'),
                'license_rejection_reason' => $agent->license_rejection_reason,
            ],
            'pricing' => [
                'effective_fee' => $effectiveFee,
                'is_promo' => $isPromo,
                'promo_price' => $promoPrice,
                'regular_price' => $regularPrice,
                'promo_ends_at' => $promoEndsAt,
            ],
            'bank_details' => [
                'bank_name' => $manualFunding?->bank_name ?? 'Wema Bank',
                'account_number' => $manualFunding?->account_number ?? '0122845844',
                'account_name' => $manualFunding?->account_name ?? 'Fuwa Agribusiness',
            ],
        ]);
    }

    /**
     * License payment requires all required documents first (owner request
     * 2026-11-27): Utility Bill + Passport Picture from onboarding.
     */
    private function documentGateMessage(EnrollmentAgent $agent): ?string
    {
        $missing = $agent->missingRequiredDocuments();
        if ($missing === []) {
            return null;
        }

        return 'You must upload all required documents before paying for your license. Missing: '
            . implode(', ', $missing)
            . '. Upload them on your agent onboarding page, then try again.';
    }

    private function statusBlockMessage(EnrollmentAgent $agent): ?string
    {
        return in_array($agent->status, ['rejected', 'suspended'], true)
            ? 'Licence payment is not available while your agent application is ' . $agent->status . '. Contact support.'
            : null;
    }

    private function licenseFeeUnavailableMessage(): string
    {
        return 'Licence payment is not available right now because the licence fee has not been set. Please try again later.';
    }

    /**
     * Resolve an optional discount_code on the request against a fee.
     *
     * @return array{discount: ?\App\Models\LicenseDiscountCode, discount_amount: float, payable: float, error: ?string}
     */
    private function discountQuoteFor(Request $request, $user, float $fee): array
    {
        $code = trim((string) $request->input('discount_code', ''));
        if ($code === '') {
            return ['discount' => null, 'discount_amount' => 0.0, 'payable' => $fee, 'error' => null];
        }

        $service = app(LicenseDiscountService::class);
        $result = $service->findUsable($code, $user);
        if (!$result['ok']) {
            return ['discount' => null, 'discount_amount' => 0.0, 'payable' => $fee, 'error' => $result['message']];
        }

        $quote = $service->quote($result['discount'], $fee);

        return ['discount' => $result['discount'], 'discount_amount' => $quote['discount_amount'], 'payable' => $quote['payable'], 'error' => null];
    }

    /**
     * Validate a discount code for the checkout UI (no reservation is made).
     */
    public function validateDiscount(Request $request)
    {
        $request->validate([
            'discount_code' => ['required', 'string', 'max:50'],
        ]);

        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return response()->json(['status' => false, 'message' => 'Agent profile not found.'], 404);
        }

        if ($gate = $this->statusBlockMessage($agent) ?? $this->documentGateMessage($agent)) {
            return response()->json(['status' => false, 'message' => $gate], 422);
        }

        $fee = EnrollmentAgent::getEffectiveLicenseFee();
        if ($fee === null) {
            return response()->json(['status' => false, 'message' => $this->licenseFeeUnavailableMessage()], 503);
        }
        $dq = $this->discountQuoteFor($request, $user, $fee);

        if ($dq['error']) {
            return response()->json(['status' => false, 'message' => $dq['error']], 422);
        }

        return response()->json([
            'status' => true,
            'message' => $dq['discount']->percent . '% discount applied: you save ₦' . number_format($dq['discount_amount'], 2) . '.',
            'code' => $dq['discount']->code,
            'percent' => $dq['discount']->percent,
            'fee' => $fee,
            'discount_amount' => $dq['discount_amount'],
            'payable' => $dq['payable'],
        ]);
    }

    /**
     * Initialize Paystack transaction for Agent License Fee
     */
    public function initPaystack(Request $request)
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return response()->json(['status' => false, 'message' => 'Enrollment Agent profile not found.'], 404);
        }

        if ($gate = $this->statusBlockMessage($agent) ?? $this->documentGateMessage($agent)) {
            return response()->json(['status' => false, 'message' => $gate], 422);
        }

        $fee = EnrollmentAgent::getEffectiveLicenseFee();
        if ($fee === null) {
            return response()->json(['status' => false, 'message' => $this->licenseFeeUnavailableMessage()], 503);
        }
        $dq = $this->discountQuoteFor($request, $user, $fee);
        if ($dq['error']) {
            return response()->json(['status' => false, 'message' => $dq['error']], 422);
        }
        $payable = $dq['payable'];
        $amountKobo = (int) round($payable * 100);

        $apiCenter = ApiCenter::first();
        $paystack = PaymentProviderCredentials::paystack($apiCenter);
        $publicKey = $paystack['public_key'];

        if (!$publicKey) {
            return response()->json(['status' => false, 'message' => 'Paystack gateway is currently unconfigured. Please use Wallet or Offline Transfer.'], 422);
        }

        $reference = 'LIC-' . date('Ymd') . '-' . $agent->id . '-' . strtoupper(Str::random(6));

        AgentLicenseTransaction::createSafe([
            'agent_id' => $agent->id,
            'user_id' => $user->id,
            'amount' => $payable,
            'payment_method' => 'paystack',
            'reference' => $reference,
            'status' => 'pending',
            'meta' => [
                'type' => 'agent_license_fee',
                'is_promo' => EnrollmentAgent::isPromoActive(),
                'full_fee' => $fee,
                'discount_code' => $dq['discount']?->code,
                'discount_percent' => $dq['discount']?->percent,
                'discount_amount' => $dq['discount_amount'],
            ],
        ]);

        if ($dq['discount']) {
            try {
                app(LicenseDiscountService::class)->reserve($dq['discount'], $user, $agent, $reference, $dq['discount_amount']);
            } catch (\DomainException $discountRace) {
                return response()->json(['status' => false, 'message' => $discountRace->getMessage()], 422);
            }
        }

        return response()->json([
            'status' => true,
            'public_key' => $publicKey,
            'email' => $user->email,
            'amount' => $payable,
            'amount_kobo' => $amountKobo,
            'reference' => $reference,
            'metadata' => [
                'payment_type' => 'agent_license',
                'agent_id' => $agent->id,
                'user_id' => $user->id,
                'custom_fields' => [
                    [
                        'display_name' => 'Payment For',
                        'variable_name' => 'payment_for',
                        'value' => 'NIN License',
                    ],
                    [
                        'display_name' => 'Agent Name',
                        'variable_name' => 'agent_name',
                        'value' => $agent->full_name,
                    ],
                ],
            ],
        ]);
    }

    /**
     * Verify Paystack Transaction and automatically mark license paid
     */
    public function verifyPaystack(Request $request)
    {
        $request->validate([
            'reference' => ['required', 'string', 'max:120'],
        ]);

        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return response()->json(['status' => false, 'message' => 'Agent profile not found.'], 404);
        }

        $reference = trim((string) $request->reference);

        if ($gate = $this->statusBlockMessage($agent) ?? $this->documentGateMessage($agent)) {
            return response()->json(['status' => false, 'message' => $gate], 422);
        }

        // A payment proves only what it was for: licence credit
        // requires a pending licence checkout started by this agent
        // for this exact reference. A wallet-funding reference, or
        // another agent's checkout, can never accredit a licence
        // (Batch 2, P0-09).
        $initTxn = AgentLicenseTransaction::where('reference', $reference)->first();
        if ($initTxn && $initTxn->status === 'completed'
            && (int) $initTxn->agent_id === (int) $agent->id) {
            return response()->json(['status' => true, 'message' => 'This license payment was already confirmed.', 'redirect' => route('agent.dashboard')]);
        }
        if (!$initTxn || $initTxn->status !== 'pending'
            || (int) $initTxn->agent_id !== (int) $agent->id
            || (int) $initTxn->user_id !== (int) $user->id) {
            return response()->json(['status' => false, 'message' => 'This payment was not started as a license checkout for your account.'], 422);
        }
        if (DB::getSchemaBuilder()->hasTable('fundings')
            && DB::table('fundings')->where('reference', $reference)->exists()) {
            return response()->json(['status' => false, 'message' => 'This payment was not started as a license checkout for your account.'], 422);
        }

        $ownedBeforeVerify = $agent->licensesOwned();

        $apiCenter = ApiCenter::first();
        $paystack = PaymentProviderCredentials::paystack($apiCenter);
        $secretKey = $paystack['secret_key'];

        if (!$secretKey) {
            return response()->json(['status' => false, 'message' => 'Payment verification is not available right now.'], 422);
        }

        $res = Http::timeout(45)
            ->withHeaders(['Authorization' => 'Bearer ' . $secretKey])
            ->get('https://api.paystack.co/transaction/verify/' . urlencode($reference));

        if (!$res->successful()) {
            return response()->json(['status' => false, 'message' => 'Unable to verify payment.'], 502);
        }

        $payload = $res->json();
        $data = $payload['data'] ?? null;
        $status = Str::lower((string) ($data['status'] ?? ''));

        if ($status !== 'success') {
            return response()->json(['status' => false, 'message' => 'Payment was not successful.'], 422);
        }

        $paidEmail = Str::lower((string) ($data['customer']['email'] ?? ''));
        if (!$paidEmail || Str::lower((string) $user->email) !== $paidEmail) {
            return response()->json(['status' => false, 'message' => 'Payment email mismatch.'], 422);
        }

        if (strtoupper((string) ($data['currency'] ?? '')) !== 'NGN') {
            return response()->json(['status' => false, 'message' => 'Unsupported currency.'], 422);
        }

        $metadata = (array) ($data['metadata'] ?? []);
        $metaPaymentType = Str::lower(trim((string) ($metadata['payment_type'] ?? '')));
        if ($metaPaymentType !== '' && $metaPaymentType !== 'agent_license') {
            return response()->json(['status' => false, 'message' => 'This payment was not made for a license.'], 422);
        }
        if (isset($metadata['agent_id']) && (int) $metadata['agent_id'] !== (int) $agent->id) {
            return response()->json(['status' => false, 'message' => 'This payment was not made for your license.'], 422);
        }
        if (isset($metadata['user_id']) && (int) $metadata['user_id'] !== (int) $user->id) {
            return response()->json(['status' => false, 'message' => 'This payment was not made for your license.'], 422);
        }

        $amountKobo = (int) ($data['amount'] ?? 0);
        $amount = round($amountKobo / 100, 2);

        // The amount due is the one locked in at checkout init (which
        // already reflects any discount code), not the fee as it
        // stands now.
        $expectedFee = (float) $initTxn->amount;
        if ($expectedFee <= 0) {
            return response()->json(['status' => false, 'message' => $this->licenseFeeUnavailableMessage()], 503);
        }
        if ($amount < ($expectedFee - 1)) {
            return response()->json(['status' => false, 'message' => 'Paid amount does not match required license fee.'], 422);
        }

        DB::transaction(function () use ($agent, $user, $amount, $reference, $data) {
            $lockedTxn = AgentLicenseTransaction::where('reference', $reference)->lockForUpdate()->first();
            if (!$lockedTxn || $lockedTxn->status !== 'pending') {
                return;
            }
            $lockedAgent = EnrollmentAgent::where('id', $agent->id)->lockForUpdate()->first() ?: $agent;
            $previousPaid = (float) ($lockedAgent->license_fee_paid ?? 0);
            $agent = $lockedAgent;
            $agent->update([
                'license_status' => 'paid',
                'license_fee_amount' => $amount,
                'license_fee_paid' => $previousPaid + $amount,
                'license_payment_method' => 'paystack',
                'license_payment_reference' => $reference,
                'license_paid_at' => now(),
                'license_rejection_reason' => null,
            ]);

            AgentLicenseTransaction::updateOrCreateSafe(
                ['reference' => $reference],
                [
                    'agent_id' => $agent->id,
                    'user_id' => $user->id,
                    'amount' => $amount,
                    'payment_method' => 'paystack',
                    'gateway_reference' => (string) ($data['id'] ?? $reference),
                    'status' => 'completed',
                    'meta' => $data,
                ]
            );

            app(LicenseDiscountService::class)->completeByReference($reference);
        });

        return response()->json([
            'status' => true,
            'message' => 'Payment verified! Your NIN License has been successfully accredited.',
            // First license goes straight to onboarding (owner spec 2026-11-27).
            'redirect' => $ownedBeforeVerify === 0 ? route('agent.license.onboarding') : route('agent.dashboard'),
        ]);
    }

    /**
     * Pay license fee directly from user wallet balance
     */
    public function payWithWallet(Request $request, WalletService $walletService)
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return response()->json(['status' => false, 'message' => 'Agent profile not found.'], 404);
        }

        if ($gate = $this->statusBlockMessage($agent) ?? $this->documentGateMessage($agent)) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => false, 'message' => $gate], 422);
            }
            return back()->with('error', $gate);
        }

        $fee = EnrollmentAgent::getEffectiveLicenseFee();
        if ($fee === null) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => false, 'message' => $this->licenseFeeUnavailableMessage()], 503);
            }
            return back()->with('error', $this->licenseFeeUnavailableMessage());
        }
        $dq = $this->discountQuoteFor($request, $user, $fee);
        if ($dq['error']) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => false, 'message' => $dq['error']], 422);
            }
            return back()->with('error', $dq['error']);
        }
        $payable = $dq['payable'];
        $ownedBefore = $agent->licensesOwned();

        // Idempotency (P2-03): a client key makes the wallet debit
        // reference deterministic, so a double-click or retry can
        // never debit twice; the same key with a different discount
        // payload is refused. No key keeps the legacy reference.
        $idemKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
        $idem = app(\App\Services\IdempotencyService::class);
        $claim = null;
        if ($idemKey !== '') {
            $verdict = $idem->claim('license_wallet_pay', $user->id, $idemKey, [
                'agent_id' => $agent->id,
                'discount_code' => strtoupper(trim((string) $request->input('discount_code', ''))),
            ]);
            if ($verdict['state'] === 'conflict') {
                $msg = 'This request reference was already used for a different request. Please use a new reference.';
                return ($request->expectsJson() || $request->ajax())
                    ? response()->json(['status' => false, 'message' => $msg], 409)
                    : back()->with('error', $msg);
            }
            if ($verdict['state'] === 'replay') {
                $stored = (array) ($verdict['record']->response ?? []);
                return ($request->expectsJson() || $request->ajax())
                    ? response()->json($stored + ['replayed' => true])
                    : back()->with('success', $stored['message'] ?? 'Licence fee already paid.');
            }
            if ($verdict['state'] === 'processing') {
                $msg = 'This payment is already processing. Please do not repeat it.';
                return ($request->expectsJson() || $request->ajax())
                    ? response()->json(['status' => false, 'message' => $msg], 409)
                    : back()->with('error', $msg);
            }
            $claim = $verdict['record'] ?? null;
            $reference = 'LIC-WLT-' . $agent->id . '-' . strtoupper(substr(hash('sha256', $user->id . '|' . $idemKey), 0, 16));
        } else {
            $reference = 'LIC-WLT-' . $agent->id . '-' . date('YmdHis') . '-' . strtoupper(Str::random(4));
        }

        $debitResult = $walletService->debit(
            $user,
            $payable,
            'NIN License Fee',
            'LIC',
            $reference
        );

        if (!($debitResult['ok'] ?? false)) {
            $idem->release($claim);
            $msg = $debitResult['message'] ?? 'Insufficient wallet balance. Please fund your wallet or pay via Paystack.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['status' => false, 'message' => $msg], 422);
            }
            return back()->with('error', $msg);
        }

        try {
        DB::transaction(function () use ($agent, $user, $fee, $payable, $dq, $reference) {
            $lockedAgent = \App\Models\EnrollmentAgent::where('id', $agent->id)->lockForUpdate()->first() ?? $agent;
            $previousPaid = (float) ($lockedAgent->license_fee_paid ?? 0);
            $agent->update([
                'license_status' => 'paid',
                'license_fee_amount' => $payable,
                'license_fee_paid' => $previousPaid + $payable,
                'license_payment_method' => 'wallet',
                'license_payment_reference' => $reference,
                'license_paid_at' => now(),
                'license_rejection_reason' => null,
            ]);

            AgentLicenseTransaction::createSafe([
                'agent_id' => $agent->id,
                'user_id' => $user->id,
                'amount' => $payable,
                'payment_method' => 'wallet',
                'reference' => $reference,
                'status' => 'completed',
                'meta' => [
                    'source' => 'wallet_balance',
                    'is_promo' => EnrollmentAgent::isPromoActive(),
                    'full_fee' => $fee,
                    'discount_code' => $dq['discount']?->code,
                    'discount_percent' => $dq['discount']?->percent,
                    'discount_amount' => $dq['discount_amount'],
                ],
            ]);

            if ($dq['discount']) {
                app(LicenseDiscountService::class)->reserve($dq['discount'], $user, $agent, $reference, $dq['discount_amount'], 'completed');
            }
        });
        } catch (\Throwable $postDebitError) {
            // Debit landed but the licence update failed: refund the
            // exact debit instead of stranding the money (P2-03).
            $walletService->failAndRefund($user, $payable, 'NIN License Fee', $reference);
            $idem->release($claim);
            \Illuminate\Support\Facades\Log::error('Licence wallet pay post-debit failure', ['reference' => $reference, 'error' => $postDebitError->getMessage()]);
            $msg = 'Payment could not be completed and your wallet has been refunded. Please try again.';
            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['status' => false, 'message' => $msg], 500)
                : back()->with('error', $msg);
        }

        $msg = 'Success! License fee of ₦' . number_format($payable, 2) . ' deducted from your wallet. Your NIN license is now officially accredited.';

        // First license: the next thing after payment is onboarding
        // (owner spec 2026-11-27). Additional licenses stay on the dashboard.
        $nextRoute = $ownedBefore === 0 ? route('agent.license.onboarding') : route('agent.dashboard');

        $idem->complete($claim, ['status' => true, 'message' => $msg, 'redirect' => $nextRoute, 'reference' => $reference], $reference);
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => true, 'message' => $msg, 'redirect' => $nextRoute, 'reference' => $reference]);
        }

        return $ownedBefore === 0
            ? redirect()->to($nextRoute)->with('success', $msg)
            : back()->with('success', $msg);
    }

    /**
     * Upload offline payment proof (bank teller, transfer screenshot)
     */
    public function uploadOfflineProof(Request $request)
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return back()->with('error', 'Agent profile not found.');
        }

        $request->validate([
            'payment_proof' => ['required', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:5120'],
            'amount_paid' => ['required', 'numeric', 'min:1'],
            'bank_name' => ['required', 'string', 'max:100'],
            'payment_date' => ['required', 'date'],
            'transaction_reference' => ['required', 'string', 'max:100'],
            'depositor_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'discount_code' => ['nullable', 'string', 'max:50'],
        ]);

        if ($gate = $this->statusBlockMessage($agent) ?? $this->documentGateMessage($agent)) {
            return back()->with('error', $gate);
        }

        $effectiveFee = EnrollmentAgent::getEffectiveLicenseFee();
        if ($effectiveFee === null) {
            return back()->with('error', $this->licenseFeeUnavailableMessage());
        }

        if ($agent->license_proof_path) {
            Storage::disk('public')->delete($agent->license_proof_path);
        }

        $proofPath = $request->file('payment_proof')->store('agent_licenses/proofs', 'public');
        \App\Http\Controllers\Agent\AgentMediaController::mirrorToPublicStorage($proofPath);

        $dq = $this->discountQuoteFor($request, $user, $effectiveFee);
        if ($dq['error']) {
            return back()->with('error', $dq['error']);
        }
        $offlineRef = 'OFFLINE-' . date('Ymd') . '-' . $agent->id . '-' . strtoupper(Str::random(4));

        $meta = [
            'amount_paid' => (float) $request->amount_paid,
            'bank_name' => $request->bank_name,
            'payment_date' => $request->payment_date,
            'transaction_reference' => $request->transaction_reference,
            'depositor_name' => $request->depositor_name,
            'notes' => $request->notes,
            'submitted_at' => now()->toIso8601String(),
            'full_fee' => $effectiveFee,
            'expected_fee' => $dq['payable'],
            'discount_code' => $dq['discount']?->code,
            'discount_percent' => $dq['discount']?->percent,
            'discount_amount' => $dq['discount_amount'],
        ];

        DB::transaction(function () use ($agent, $user, $request, $proofPath, $meta, $dq, $offlineRef) {
            // Additional-licence proof never downgrades a paid agent (P1-43).
            if ($agent->isLicensePaid()) {
                AgentLicenseTransaction::createSafe([
                    'agent_id' => $agent->id, 'user_id' => $user->id,
                    'amount' => (float) $request->amount_paid, 'payment_method' => 'offline_proof',
                    'reference' => $offlineRef, 'gateway_reference' => $request->transaction_reference,
                    'proof_path' => $proofPath, 'status' => 'pending', 'meta' => $meta, 'notes' => $request->notes,
                ]);
                if ($dq['discount']) {
                    app(LicenseDiscountService::class)->reserve($dq['discount'], $user, $agent, $offlineRef, $dq['discount_amount']);
                }
                return;
            }
            $agent->update([
                'license_status' => 'pending_review',
                'license_payment_method' => 'offline_proof',
                'license_fee_amount' => $dq['payable'],
                'license_proof_path' => $proofPath,
                'license_payment_reference' => $request->transaction_reference,
                'license_proof_meta' => $meta,
                'license_rejection_reason' => null,
            ]);

            AgentLicenseTransaction::createSafe([
                'agent_id' => $agent->id,
                'user_id' => $user->id,
                'amount' => (float) $request->amount_paid,
                'payment_method' => 'offline_proof',
                'reference' => $offlineRef,
                'gateway_reference' => $request->transaction_reference,
                'proof_path' => $proofPath,
                'status' => 'pending',
                'meta' => $meta,
                'notes' => $request->notes,
            ]);

            if ($dq['discount']) {
                app(LicenseDiscountService::class)->reserve($dq['discount'], $user, $agent, $offlineRef, $dq['discount_amount']);
            }
        });

        return back()->with('success', 'Offline payment proof of ₦' . number_format((float)$request->amount_paid, 2) . ' submitted successfully! Admin will verify and accredit your NIN license within 24 hours.');
    }

    /**
     * Submit claim for legacy pre-website payment
     */
    public function claimLegacy(Request $request)
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (!$agent) {
            return back()->with('error', 'Agent profile not found.');
        }

        if ($gate = $this->statusBlockMessage($agent) ?? $this->documentGateMessage($agent)) {
            return back()->with('error', $gate);
        }

        $request->validate([
            'legacy_reference' => ['required', 'string', 'max:100'],
            'legacy_payment_date' => ['required', 'date'],
            'legacy_notes' => ['required', 'string', 'max:1000'],
            'legacy_proof_file' => ['required', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:5120'],
        ]);

        $proofPath = $agent->license_proof_path;
        if ($request->hasFile('legacy_proof_file')) {
            if ($proofPath) {
                Storage::disk('public')->delete($proofPath);
            }
            $proofPath = $request->file('legacy_proof_file')->store('agent_licenses/proofs', 'public');
            \App\Http\Controllers\Agent\AgentMediaController::mirrorToPublicStorage($proofPath);
        }

        $meta = [
            'claim_type' => 'legacy_pre_platform',
            'legacy_reference' => $request->legacy_reference,
            'legacy_payment_date' => $request->legacy_payment_date,
            'legacy_notes' => $request->legacy_notes,
            'submitted_at' => now()->toIso8601String(),
        ];

        DB::transaction(function () use ($agent, $user, $request, $proofPath, $meta) {
            if ($agent->isLicensePaid()) {
                AgentLicenseTransaction::createSafe([
                    'agent_id' => $agent->id, 'user_id' => $user->id, 'amount' => 0.00,
                    'payment_method' => 'legacy_pre_platform',
                    'reference' => 'LEGACY-' . date('Ymd') . '-' . $agent->id . '-' . strtoupper(Str::random(4)),
                    'gateway_reference' => $request->legacy_reference, 'proof_path' => $proofPath,
                    'status' => 'pending', 'meta' => $meta, 'notes' => $request->legacy_notes,
                ]);
                return;
            }
            $agent->update([
                'license_status' => 'pending_review',
                'license_payment_method' => 'legacy_pre_platform',
                'license_payment_reference' => $request->legacy_reference,
                'license_proof_path' => $proofPath,
                'license_proof_meta' => $meta,
                'license_rejection_reason' => null,
            ]);

            AgentLicenseTransaction::createSafe([
                'agent_id' => $agent->id,
                'user_id' => $user->id,
                'amount' => 0.00,
                'payment_method' => 'legacy_pre_platform',
                'reference' => 'LEGACY-' . date('Ymd') . '-' . $agent->id . '-' . strtoupper(Str::random(4)),
                'gateway_reference' => $request->legacy_reference,
                'proof_path' => $proofPath,
                'status' => 'pending',
                'meta' => $meta,
                'notes' => $request->legacy_notes,
            ]);
        });

        return back()->with('success', 'Your pre-website payment claim has been submitted to the management desk for manual verification.');
    }
}

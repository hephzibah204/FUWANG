<?php

namespace App\Http\Controllers;

use App\Models\ApiCenter;
use App\Services\Payments\FundingCreditor;
use App\Services\Payments\FundingNetAmountResolver;
use App\Support\PaymentProviderCredentials;
use App\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PaymentVerificationController extends Controller
{
    private function alreadyProcessed(string $reference): bool
    {
        // Completed wallet credit only. A fundings row can be a
        // manual funding request that moved no money, and
        // treating it as processed burned the reference (P1-19).
        return app(FundingCreditor::class)->alreadyCredited($reference);
    }

    private function applyCredit($user, float $netAmount, string $reference, string $label, string $gateway, string $fundingType = 'Card Funding'): void
    {
        DB::transaction(function () use ($user, $netAmount, $reference, $label, $gateway, $fundingType) {
            // Throws on a declined credit; callers never report
            // success for money that did not move (P1-19).
            app(FundingCreditor::class)->creditOnce($user, $netAmount, $reference, $label, $fundingType);
            $intent = PaymentIntent::where('reference', $reference)->lockForUpdate()->first();
            if ($intent) {
                $intent->gateway = $gateway;
                $intent->status = 'succeeded';
                $intent->save();
            }
        });
    }

    /**
     * A payment proves only what it was for. Licence checkouts carry
     * LIC- references and payment_type=agent_license metadata; either
     * marker means the money was never wallet funding and must not be
     * re-claimed as a wallet credit (Batch 2, P0-08).
     */
    private function isNonFundingPayment(string $reference, mixed $metadata): bool
    {
        if (str_starts_with(strtoupper(trim($reference)), 'LIC-')) {
            return true;
        }

        if (is_string($metadata)) {
            $decoded = json_decode($metadata, true);
            $metadata = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($metadata)) {
            return false;
        }

        $paymentType = Str::lower(trim((string) ($metadata['payment_type'] ?? '')));
        if ($paymentType !== '' && !in_array($paymentType, ['wallet_funding', 'funding', 'wallet'], true)) {
            return true;
        }

        // A licence checkout record for this reference settles it,
        // whatever the metadata claims.
        if (DB::getSchemaBuilder()->hasTable('agent_license_transactions')) {
            return DB::table('agent_license_transactions')->where('reference', trim($reference))->exists();
        }

        return false;
    }

    public function verifyPaystack(Request $request)
    {
        $request->validate([
            'reference' => ['required', 'string', 'max:120'],
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $reference = trim((string) $request->reference);
        if ($this->alreadyProcessed($reference)) {
            return response()->json(['status' => true, 'message' => 'Already processed', 'reference' => $reference]);
        }

        $apiCenter = ApiCenter::first();
        $secretKey = PaymentProviderCredentials::paystack($apiCenter)['secret_key'];
        if (!$secretKey) {
            return response()->json(['status' => false, 'message' => 'Paystack is not configured.'], 422);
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
            return response()->json(['status' => false, 'message' => 'Payment not successful.'], 422);
        }

        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if ($currency !== 'NGN') {
            return response()->json(['status' => false, 'message' => 'Unsupported currency.'], 422);
        }

        if ($this->isNonFundingPayment($reference, $data['metadata'] ?? null)) {
            return response()->json(['status' => false, 'message' => 'This payment was not made for wallet funding.'], 422);
        }

        $paidEmail = Str::lower(trim((string) ($data['customer']['email'] ?? '')));
        $userEmail = Str::lower(trim((string) $user->email));

        $intent = PaymentIntent::where('reference', $reference)->first();
        if (!$intent && !empty($data['reference'])) {
            $intent = PaymentIntent::where('reference', trim((string) $data['reference']))->first();
        }

        $emailMatches = ($paidEmail !== '' && $userEmail === $paidEmail);
        $intentMatches = ($intent && (int) $intent->user_id === (int) $user->id);

        if (!$emailMatches && !$intentMatches) {
            return response()->json([
                'status' => false,
                'message' => 'Payment verification mismatch. This transaction does not belong to your account.'
            ], 422);
        }

        $amountKobo = (int) ($data['amount'] ?? 0);
        $paidAmount = round($amountKobo / 100, 2);
        if ($paidAmount <= 0) {
            return response()->json(['status' => false, 'message' => 'Invalid payment amount.'], 422);
        }

        // Gateway charges are borne by the customer: credit the net
        // after the gateway's charge (1.5% + NGN 100 flat at or
        // above NGN 2,500, capped at NGN 2,000), which is the amount
        // the customer set out to fund. The verify response's own
        // fee figure is authoritative; the formula is a fallback.
        // Never refuse identified money over an amount difference.
        $resolved = app(FundingNetAmountResolver::class)->paystack((array) $data);
        $fee = $resolved['fee'];
        $amount = $resolved['net'];
        if ($amount <= 0) {
            return response()->json(['status' => false, 'message' => 'Payment does not cover gateway charges.'], 422);
        }
        if ($intent && $intent->amount_expected !== null && abs((float) $intent->amount_expected - (float) $amount) > 1.00) {
            \Illuminate\Support\Facades\Log::warning('Funding net differs from intent; crediting the net received', [
                'reference' => $reference,
                'expected' => (float) $intent->amount_expected,
                'paid' => $paidAmount,
                'gateway_charge' => $fee,
                'credited' => $amount,
            ]);
        }

        try {
            $this->applyCredit($user, $amount, $reference, 'Wallet Funding - Paystack', 'paystack');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Paystack funding verification failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'reference' => $reference,
                'user_id' => $user->id
            ]);
            return response()->json(['status' => false, 'message' => 'Wallet credit could not be confirmed. Keep your payment reference and contact support.', 'reference' => $reference], 500);
        }

        return response()->json(['status' => true, 'message' => 'Wallet funded successfully', 'reference' => $reference, 'amount' => $amount]);
    }


    /**
     * Start a Paystack checkout as a full-page redirect.
     *
     * The inline iframe cannot complete redirect/deep-link wallet
     * channels (OPay, PalmPay and similar): choosing one inside the
     * iframe sends the browser to a blank page. Initializing on the
     * server and redirecting to the authorization URL lets every
     * channel Paystack offers complete, and Paystack returns the
     * customer to paystackReturn() with the reference.
     */
    public function initializePaystack(Request $request)
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'min:50'],
            'service' => ['nullable', 'string', 'max:120'],
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $secretKey = PaymentProviderCredentials::paystack(ApiCenter::first())['secret_key'];
        if (!$secretKey) {
            return response()->json(['status' => false, 'message' => 'Paystack is not configured.'], 422);
        }

        $amount = round((float) $request->amount, 2);
        $reference = 'NXS-' . strtoupper(Str::random(10));

        PaymentIntent::create([
            'user_id' => $user->id,
            'reference' => $reference,
            'gateway' => 'paystack',
            'amount_expected' => $amount,
            'currency' => 'NGN',
            'status' => 'pending',
            'metadata' => ['service' => (string) ($request->service ?? '')],
            'expires_at' => now()->addMinutes(30),
        ]);

        $res = Http::timeout(45)
            ->withHeaders(['Authorization' => 'Bearer ' . $secretKey])
            ->post('https://api.paystack.co/transaction/initialize', [
                'email' => $user->email,
                'amount' => (int) round($amount * 100),
                'currency' => 'NGN',
                'reference' => $reference,
                'callback_url' => route('payment.paystack.return'),
                'metadata' => [
                    'payment_type' => 'wallet_funding',
                    'intent_reference' => $reference,
                    'user_email' => $user->email,
                    'custom_fields' => [
                        ['display_name' => 'Intent Reference', 'variable_name' => 'intent_reference', 'value' => $reference],
                        ['display_name' => 'User Email', 'variable_name' => 'user_email', 'value' => $user->email],
                    ],
                ],
            ]);

        $authorizationUrl = $res->json('data.authorization_url');
        if (!$res->successful() || !$res->json('status') || !$authorizationUrl) {
            PaymentIntent::where('reference', $reference)->update(['status' => 'failed']);
            return response()->json(['status' => false, 'message' => 'Could not start Paystack checkout. Please try again.'], 502);
        }

        return response()->json([
            'status' => true,
            'reference' => $reference,
            'authorization_url' => $authorizationUrl,
        ]);
    }

    /**
     * Where Paystack sends the customer back after checkout.
     * Verification and net crediting are the exact same code path
     * as the modal callback, so a payment credits once whichever
     * of return, webhook or manual verify arrives first.
     */
    public function paystackReturn(Request $request)
    {
        $reference = trim((string) ($request->query('reference') ?: $request->query('trxref') ?: ''));
        if ($reference === '') {
            return redirect()->route('wallet.fund')
                ->with('error', 'Payment reference missing. If you were debited, contact support with your payment receipt.');
        }

        $result = $this->verifyPaystack(Request::create('/payment/verify/paystack', 'POST', [
            'reference' => $reference,
        ]));
        $payload = json_decode($result->getContent(), true) ?: [];

        if (!empty($payload['status'])) {
            return redirect()->route('wallet.fund')
                ->with('success', 'Wallet funded successfully. Reference: ' . $reference);
        }

        return redirect()->route('wallet.fund')
            ->with('error', ($payload['message'] ?? 'Payment could not be confirmed.')
                . ' If you were debited, keep reference ' . $reference . ' and contact support.');
    }

    public function verifyMonnify(Request $request)
    {
        $request->validate([
            'reference' => ['required', 'string', 'max:120'],
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $reference = trim((string) $request->reference);
        if ($this->alreadyProcessed($reference)) {
            return response()->json(['status' => true, 'message' => 'Already processed', 'reference' => $reference]);
        }

        $apiCenter = ApiCenter::first();
        $mnf = PaymentProviderCredentials::monnify($apiCenter);
        $apiKey = $mnf['api_key'];
        $secretKey = $mnf['secret_key'];
        if (!$apiKey || !$secretKey) {
            return response()->json(['status' => false, 'message' => 'Monnify is not configured.'], 422);
        }

        // Get Access Token
        $authRes = Http::withHeaders([
            'Authorization' => 'Basic ' . base64_encode($apiKey . ':' . $secretKey),
        ])->post('https://api.monnify.com/api/v1/auth/login');

        if (!$authRes->successful()) {
            return response()->json(['status' => false, 'message' => 'Unable to authenticate with Monnify.'], 502);
        }

        $accessToken = $authRes->json()['responseBody']['accessToken'] ?? null;
        if (!$accessToken) {
            return response()->json(['status' => false, 'message' => 'Failed to get Monnify access token.'], 502);
        }

        // Verify Transaction
        $res = Http::withHeaders(['Authorization' => 'Bearer ' . $accessToken])
            ->get('https://api.monnify.com/api/v1/merchant/transactions/query?transactionReference=' . urlencode($reference));

        if (!$res->successful()) {
            return response()->json(['status' => false, 'message' => 'Unable to verify payment with Monnify.'], 502);
        }

        $data = $res->json()['responseBody'] ?? null;
        if (!$data) {
            return response()->json(['status' => false, 'message' => 'Invalid response from Monnify.'], 502);
        }

        $status = strtoupper((string) ($data['paymentStatus'] ?? ''));
        if ($status !== 'PAID') {
            return response()->json(['status' => false, 'message' => 'Payment not successful. Status: ' . $status], 422);
        }

        $amount = app(FundingNetAmountResolver::class)->monnify((array) $data)['net'];
        if ($amount <= 0) {
            return response()->json(['status' => false, 'message' => 'Invalid payment amount.'], 422);
        }
        $paidEmail = Str::lower(trim((string) ($data['customer']['email'] ?? '')));
        $userEmail = Str::lower(trim((string) $user->email));

        $intent = PaymentIntent::where('reference', $reference)->first();
        $emailMatches = ($paidEmail !== '' && $userEmail === $paidEmail);
        $intentMatches = ($intent && (int) $intent->user_id === (int) $user->id);

        if (!$emailMatches && !$intentMatches) {
            return response()->json([
                'status' => false,
                'message' => 'Payment verification mismatch. This transaction does not belong to your account.'
            ], 422);
        }

        try {
            $this->applyCredit($user, $amount, $reference, 'Wallet Funding – Monnify', 'monnify', 'Card/Transfer Funding');
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => 'Unable to apply wallet credit.'], 500);
        }

        return response()->json(['status' => true, 'message' => 'Wallet funded successfully', 'reference' => $reference, 'amount' => $amount]);
    }

    public function verifyPayvessel(Request $request)
    {
        $request->validate([
            'reference' => ['required', 'string', 'max:120'],
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $reference = trim((string) $request->reference);
        if ($this->alreadyProcessed($reference)) {
            return response()->json(['status' => true, 'message' => 'Already processed', 'reference' => $reference]);
        }

        $apiCenter = ApiCenter::first();
        $apiKey = $apiCenter?->payvessel_api_key;
        $secretKey = $apiCenter?->payvessel_secret_key;
        if (!$apiKey || !$secretKey) {
            return response()->json(['status' => false, 'message' => 'Payvessel is not configured.'], 422);
        }

        $res = Http::withHeaders([
            'api-key' => $apiKey,
            'api-secret' => 'Bearer ' . $secretKey,
        ])->get('https://api.payvessel.com/api/v1/transaction/status/' . urlencode($reference));

        if (!$res->successful()) {
            return response()->json(['status' => false, 'message' => 'Unable to verify payment with Payvessel.'], 502);
        }

        $data = $res->json();
        if (($data['status'] ?? false) !== true) {
            return response()->json(['status' => false, 'message' => $data['message'] ?? 'Transaction not found or failed.'], 422);
        }

        $tx = $data['transaction'] ?? [];
        $txStatus = strtoupper((string) ($tx['status'] ?? ''));

        if ($txStatus !== 'SUCCESSFUL' && $txStatus !== 'SUCCESS') {
            return response()->json(['status' => false, 'message' => 'Payment not successful.'], 422);
        }

        if ($this->isNonFundingPayment($reference, $tx['metadata'] ?? $data['metadata'] ?? null)) {
            return response()->json(['status' => false, 'message' => 'This payment was not made for wallet funding.'], 422);
        }

        $currency = strtoupper(trim((string) ($tx['currency'] ?? $data['order']['currency'] ?? $data['currency'] ?? '')));
        if ($currency !== '' && $currency !== 'NGN') {
            return response()->json(['status' => false, 'message' => 'Unsupported currency.'], 422);
        }

        $amount = app(FundingNetAmountResolver::class)->payvessel(array_merge((array) $data, ['transaction' => $tx]), $user)['net'];
        if ($amount <= 0) {
            return response()->json(['status' => false, 'message' => 'Invalid payment amount.'], 422);
        }

        // Ownership: the payer must be this user, proven by payer
        // email, a funding intent they created, or the destination
        // virtual account being theirs. Without one of those, anyone
        // holding a reference could claim another customer's transfer
        // into their own wallet (Batch 2, P0-07).
        $paidEmail = Str::lower(trim((string) (
            $tx['customer']['email'] ?? $tx['email'] ?? $tx['customer_email']
            ?? $data['customer']['email'] ?? $data['email'] ?? ''
        )));
        $userEmail = Str::lower(trim((string) $user->email));
        $intent = PaymentIntent::where('reference', $reference)->first();
        $accountNumber = trim((string) (
            $tx['bank_account'] ?? $tx['account_number']
            ?? $data['order']['bank_account'] ?? $data['order']['account_number']
            ?? $data['account_number'] ?? ''
        ));
        $accountMatches = false;
        if ($accountNumber !== '') {
            // Exact account number only (P2-08).
            if (DB::getSchemaBuilder()->hasTable('virtual_accounts')) {
                $accountMatches = DB::table('virtual_accounts')
                    ->where('account_number', $accountNumber)
                    ->where('status', 'active')
                    ->where('user_id', $user->id)
                    ->exists();
            }
            if (!$accountMatches && DB::getSchemaBuilder()->hasTable('bank_details')) {
                $accountMatches = DB::table('bank_details')
                    ->where('email', $user->email)
                    ->where('psb9', $accountNumber)
                    ->exists();
            }
        }

        $emailMatches = ($paidEmail !== '' && $userEmail === $paidEmail);
        $intentMatches = ($intent && (int) $intent->user_id === (int) $user->id);
        if (!$emailMatches && !$intentMatches && !$accountMatches) {
            return response()->json([
                'status' => false,
                'message' => 'Payment verification mismatch. This transaction does not belong to your account.'
            ], 422);
        }

        try {
            $this->applyCredit($user, $amount, $reference, 'Wallet Funding', 'payvessel', 'Payvessel Funding');
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => 'Unable to apply wallet credit.'], 500);
        }

        return response()->json(['status' => true, 'message' => 'Wallet funded successfully', 'reference' => $reference, 'amount' => $amount]);
    }

    public function verifyFlutterwave(Request $request)
    {
        $request->validate([
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'tx_ref' => ['nullable', 'string', 'max:120'],
        ]);

        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $transactionId = trim((string) ($request->transaction_id ?? ''));
        $txRef = trim((string) ($request->tx_ref ?? ''));

        if (!$transactionId && !$txRef) {
            return response()->json(['status' => false, 'message' => 'Missing transaction reference.'], 422);
        }

        $apiCenter = ApiCenter::first();
        $secretKey = PaymentProviderCredentials::flutterwave($apiCenter)['secret_key'];
        if (!$secretKey) {
            return response()->json(['status' => false, 'message' => 'Flutterwave is not configured.'], 422);
        }

        $endpoint = null;
        if ($transactionId !== '' && ctype_digit($transactionId)) {
            $endpoint = 'https://api.flutterwave.com/v3/transactions/' . $transactionId . '/verify';
        } else {
            $endpoint = 'https://api.flutterwave.com/v3/transactions/verify_by_reference?tx_ref=' . urlencode($txRef ?: $transactionId);
        }

        $res = Http::timeout(45)
            ->withHeaders(['Authorization' => 'Bearer ' . $secretKey])
            ->get($endpoint);

        if (!$res->successful()) {
            return response()->json(['status' => false, 'message' => 'Unable to verify payment.'], 502);
        }

        $payload = $res->json();
        $data = $payload['data'] ?? null;

        $status = Str::lower((string) ($data['status'] ?? ''));
        if ($status !== 'successful') {
            return response()->json(['status' => false, 'message' => 'Payment not successful.'], 422);
        }

        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if ($currency !== 'NGN') {
            return response()->json(['status' => false, 'message' => 'Unsupported currency.'], 422);
        }

        $paidEmail = Str::lower(trim((string) ($data['customer']['email'] ?? '')));
        $userEmail = Str::lower(trim((string) $user->email));

        $reference = (string) ($data['tx_ref'] ?? $txRef ?: $transactionId);
        $reference = trim($reference);
        if ($reference === '') {
            return response()->json(['status' => false, 'message' => 'Invalid transaction reference.'], 422);
        }

        if ($this->isNonFundingPayment($reference, $data['meta'] ?? $data['metadata'] ?? null)) {
            return response()->json(['status' => false, 'message' => 'This payment was not made for wallet funding.'], 422);
        }

        $intent = PaymentIntent::where('reference', $reference)->first();
        $emailMatches = ($paidEmail !== '' && $userEmail === $paidEmail);
        $intentMatches = ($intent && (int) $intent->user_id === (int) $user->id);

        if (!$emailMatches && !$intentMatches) {
            return response()->json(['status' => false, 'message' => 'Payment verification mismatch. This transaction does not belong to your account.'], 422);
        }

        if ($this->alreadyProcessed($reference)) {
            return response()->json(['status' => true, 'message' => 'Already processed', 'reference' => $reference]);
        }

        $resolved = app(FundingNetAmountResolver::class)->flutterwave((array) $data);
        $amount = $resolved['net'];
        if ($amount <= 0) {
            return response()->json(['status' => false, 'message' => 'Payment does not cover gateway charges.'], 422);
        }

        $intent = PaymentIntent::where('reference', $reference)->first();
        if ($intent && $intent->amount_expected !== null && abs((float) $intent->amount_expected - (float) $amount) > 1.00) {
            \Illuminate\Support\Facades\Log::warning('Funding net differs from intent; crediting the net received', [
                'reference' => $reference,
                'expected' => (float) $intent->amount_expected,
                'paid' => (float) $resolved['gross'],
                'gateway_charge' => (float) $resolved['fee'],
                'credited' => (float) $amount,
            ]);
        }

        try {
            $this->applyCredit($user, $amount, $reference, 'Wallet Funding', 'flutterwave');
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => 'Unable to apply wallet credit.'], 500);
        }

        return response()->json(['status' => true, 'message' => 'Wallet funded successfully', 'reference' => $reference, 'amount' => $amount]);
    }
}

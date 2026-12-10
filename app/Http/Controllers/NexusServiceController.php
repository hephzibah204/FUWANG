<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\AccountBalance;
use App\Models\Transaction;
use App\Models\ApiCenter;
use App\Models\NotaryRequest;
use App\Models\LogisticsRequest;
use App\Models\VirtualCard;
use App\Models\AuctionBid;
use App\Models\EventTicket;
use App\Models\ServiceInvoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;

use App\Models\LegalDocument;
use App\Services\WalletService;
use App\Services\VirtualCardService;
use App\Services\LegalCatalog\LegalPricingService;
use App\Models\SystemSetting;

class NexusServiceController extends Controller
{
    // ─────────────────────────────────────────────
    //  Shared helper: deduct balance & log transaction
    // ─────────────────────────────────────────────
    private function deductAndLog(
        string $orderType,
        float  $amount,
        array  $extra = []
    ): array {
        $user = Auth::user();
        $wallet = app(WalletService::class);

        $debit = $wallet->debit($user, $amount, $orderType);
        if (!$debit['ok']) {
            return ['ok' => false, 'message' => $debit['message']];
        }

        $tx = $debit['transaction'];
        if (array_key_exists('transaction_id', $extra)) {
            $tx->transaction_id = $extra['transaction_id'];
            unset($extra['transaction_id']);
        }
        if (!empty($extra)) {
            foreach ($extra as $k => $v) {
                $tx->{$k} = $v;
            }
        }
        $tx->status = 'success';
        $tx->save();

        return ['ok' => true, 'txId' => $tx->transaction_id, 'balance' => $debit['newBalance']];
    }

    // ─────────────────────────────────────────────
    //  AI LEGAL HUB
    // ─────────────────────────────────────────────
    public function legalHub()
    {
        $docTypes = DB::table('notary_settings')->get()->groupBy('category');
        $myDocuments = LegalDocument::where('user_id', Auth::id())->latest()->get();
        return view('services.legal-hub', compact('docTypes', 'myDocuments'));
    }

    // ─────────────────────────────────────────────
    //  AGENCY BANKING
    // ─────────────────────────────────────────────
    public function agencyBanking()
    {
        $agencyHistory = Transaction::where('user_email', Auth::user()->email)
            ->where('order_type', 'like', 'Agency Banking%')
            ->latest()
            ->take(10)
            ->get();

        return view('services.agency-banking', compact('agencyHistory'));
    }

    public function agencyRequest(Request $request)
    {
        // Cash in, cash out, transfer and account opening have no real
        // fulfilment behind them yet. Refuse every one before validation
        // or debit so an old page or direct request cannot take a fee for
        // a service that will not happen.
        if (in_array($request->input('service_type'), ['cash_in', 'cash_out', 'transfer', 'account_opening'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Agency banking is not available yet. No charge was made.',
            ], 503);
        }

        $request->validate([
            'service_type' => 'required|string|in:cash_in,cash_out,transfer,account_opening',
        ]);

        return response()->json([
            'status' => false,
            'message' => 'Agency banking is not available yet. No charge was made.',
        ], 503);
    }

    // ─────────────────────────────────────────────
    //  AUCTIONS
    // ─────────────────────────────────────────────
    public function auctions()
    {
        $myBids = AuctionBid::where('user_id', Auth::id())->latest()->get();
        $auctionMinBid = (float) \App\Models\SystemSetting::get('auction_min_bid', 500);
        return view('services.auctions', compact('myBids', 'auctionMinBid'));
    }

    public function placeBid(Request $request)
    {
        if ($request->has('item_id') && !$request->has('lot_code')) {
            $request->merge(['lot_code' => $request->item_id]);
        }
        if ($request->has('bid_amount') && !$request->has('amount')) {
            $request->merge(['amount' => $request->bid_amount]);
        }

        return app(UserAuctionController::class)->placeBid($request);
    }

    public function notary()
    {
        $pricing = app(\App\Services\LegalCatalog\LegalPricingService::class);
        $docTypes = DB::table('notary_settings')
            ->whereNotIn('document_type', ['branding'])
            ->get()
            ->groupBy('category')
            ->map(function ($docs) use ($pricing) {
                return $docs->map(function ($d) use ($pricing) {
                    $d->price = $pricing->priceFor($d->document_type, (float) $d->price);
                    return $d;
                });
            });
        $myRequests = NotaryRequest::where('user_id', Auth::id())->latest()->get();
        $draftingAvailable = app(\App\Services\LegalDrafting\LegalDraftingService::class)->isAvailable();
        return view('services.notary', compact('docTypes', 'myRequests', 'draftingAvailable'));
    }

    public function notarySubmit(Request $request)
    {
        $request->validate([
            'document_type'      => 'required|string',
            'custom_type_name'   => 'required_if:document_type,custom|nullable|string|max:100',
            'parties'            => 'nullable|string|max:255',
            'description'        => 'nullable|string|max:1000',
            'form_data'          => 'required|array',
        ]);

        $isCustom = $request->document_type === 'custom';
        $docType  = $isCustom ? $request->custom_type_name : $request->document_type;

        $setting = DB::table('notary_settings')->where('document_type', $request->document_type)->first();
        
        // Use dynamic price from SystemSetting if available, else from notary_settings table
        $fee = app(LegalPricingService::class)->priceFor((string) $request->document_type, $setting ? (float) $setting->price : 5000);

        $draft = app(\App\Services\LegalDrafting\LegalDraftingService::class)
            ->draftHtml(new \App\Services\LegalDrafting\LegalDraftRequest(
                $docType,
                (string) ($setting->category ?? 'General'),
                (array) $request->form_data,
                'You are a legal drafting AI specializing in Nigerian Law.'
            ));
        if (!($draft['ok'] ?? false) || trim((string) ($draft['html'] ?? '')) === '') {
            // No real draft, no record, no charge (P1-28).
            return response()->json(['status' => false, 'message' => $draft['message'] ?? 'Legal drafting is not available right now. You have not been charged.']);
        }
        $generatedContent = (string) $draft['html'];

        // Create the request record
        $ref = 'NTR-' . strtoupper(bin2hex(random_bytes(4)));
        
        $notaryRequest = NotaryRequest::create([
            'user_id'           => Auth::id(),
            'document_type'     => $docType,
            'form_data'         => $request->form_data,
            'generated_content' => $generatedContent, // Store the AI draft
            'status'            => 'draft',
            'reference'         => $ref,
            'amount_paid'       => 0,
        ]);

        // Generate the DRAFT PDF with watermark
        try {
            $draftPath = $this->generateLegalPdf($notaryRequest, true);
        } catch (\Throwable $e) {
            $notaryRequest->delete();
            return response()->json(['status' => false, 'message' => 'We could not prepare your draft document. You have not been charged. Please try again.']);
        }
        $notaryRequest->update(['draft_pdf_path' => $draftPath]);

        return response()->json([
            'status'     => true,
            'message'    => 'Draft generated successfully!',
            'request_id' => $notaryRequest->id,
            'reference'  => $ref,
            'content'    => $generatedContent, // For preview
            'pdf_url'    => Storage::url($draftPath),
            'fee'        => number_format($fee, 2),
        ]);
    }

    public function notaryPay(Request $request)
    {
        $request->validate(['request_id' => 'required|exists:notary_requests,id']);
        
        $notaryRequest = \App\Models\NotaryRequest::findOrFail($request->request_id);
        
        if ($notaryRequest->user_id !== Auth::id()) {
            abort(403);
        }
        if ($notaryRequest->status !== 'draft') {
            return response()->json(['status' => false, 'message' => 'This request is already processed or paid.']);
        }
        if (trim((string) $notaryRequest->generated_content) === '' || str_contains((string) $notaryRequest->generated_content, 'AI drafting is not configured')) {
            return response()->json(['status' => false, 'message' => 'This draft is not ready to pay for. You have not been charged. Please generate a new draft.']);
        }

        $setting = DB::table('notary_settings')->where('document_type', $notaryRequest->document_type)->first();
        if (!$setting) {
            $setting = DB::table('notary_settings')->where('document_type', 'custom')->first();
        }
        $fee = (float) app(LegalPricingService::class)->priceFor((string) ($setting->document_type ?? $notaryRequest->document_type), $setting ? (float) $setting->price : 5000);

        $requiresStamp = (bool) ($setting->requires_court_stamp ?? false);
        if (!$requiresStamp) {
            // Completed here means stamped by us. Without a stamp
            // file there is nothing to certify with, so refuse
            // before any debit (P1-28).
            $stampPath = app(LegalPricingService::class)->stampAssetPath();
            if (!$stampPath || !is_file($stampPath)) {
                return response()->json(['status' => false, 'message' => 'Document finalization is not available right now. You have not been charged. Please try again later.']);
            }
        }

        $result = $this->deductAndLog(
            'Notary: ' . ucwords(str_replace('_', ' ', $notaryRequest->document_type)),
            $fee,
            ['transaction_id' => $notaryRequest->reference]
        );

        if (!$result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message']]);
        }

        $nextStatus = $requiresStamp ? 'pending_stamp' : 'completed';

        try {
            $finalPath = null;
            if ($nextStatus === 'completed') {
                // Stamped and saved first. Only a verified final
                // file may be called completed or stamped.
                $finalPath = $this->generateLegalPdf($notaryRequest, false);
            }
            $notaryRequest->update([
                'status' => $nextStatus,
                'amount_paid' => $fee,
                'final_pdf_path' => $finalPath,
                'stamped_at' => $nextStatus === 'completed' ? now() : null,
            ]);
        } catch (\Throwable $e) {
            $refund = app(WalletService::class)->failAndRefundDetailed(Auth::user(), $fee, 'Notary document failed', $notaryRequest->reference);
            return response()->json(['status' => false, 'refunded' => $refund['ok'], 'message' => 'We could not finalize your document.' . ($refund['ok'] ? ' Your wallet has been refunded.' : ' Your refund could not be completed automatically. Please contact support.')]);
        }

        return response()->json([
            'status'  => true,
            'message' => $nextStatus === 'completed' ? 'Payment successful. Your final document is ready.' : 'Payment successful. Your document is awaiting its stamp.',
            'balance' => number_format($result['balance'], 2),
            'final_url' => $nextStatus === 'completed' ? Storage::url($notaryRequest->final_pdf_path) : null,
        ]);
    }

    /**
     * Helper to generate PDF using dompdf
     */
    private function generateLegalPdf(NotaryRequest $request, bool $isDraft)
    {
        $settings = DB::table('notary_settings')->where('document_type', $request->document_type)->first();
        if (!$settings) {
            // Check if it's a custom doc
            $settings = DB::table('notary_settings')->where('document_type', 'custom')->first();
        }

        $pricing = app(LegalPricingService::class);
        $stampPath = $pricing->stampAssetPath();
        if (!$isDraft && (!$stampPath || !is_file($stampPath))) {
            throw new \RuntimeException('No stamp is available for the final document.');
        }
        $data = [
            'reference' => $request->reference,
            'date'      => now()->format('F d, Y - H:i'),
            'content'   => $request->generated_content,
            'isDraft'   => $isDraft,
            'stamp_path' => $stampPath,
            'signature_path' => null,
            'signature_text' => $pricing->signatureText(),
        ];

        $pdf = Pdf::loadView('pdf.notary_document', $data);
        
        $folder = $isDraft ? 'notary/drafts' : 'notary/final';
        $filename = $request->reference . '.pdf';
        $path = $folder . '/' . $filename;

        $stored = Storage::disk('public')->put($path, $pdf->output());
        if ($stored !== true || !Storage::disk('public')->exists($path)) {
            throw new \RuntimeException('The document could not be saved.');
        }

        return $path;
    }


    // ─────────────────────────────────────────────
    //  TICKETING
    // ─────────────────────────────────────────────
    public function ticketing()
    {
        $myTickets = EventTicket::where('user_id', Auth::id())->latest()->get();
        $ticketPrices = [
            'regular' => (float) \App\Models\SystemSetting::get('ticket_regular_price', 2500),
            'vip' => (float) \App\Models\SystemSetting::get('ticket_vip_price', 10000),
            'vvip' => (float) \App\Models\SystemSetting::get('ticket_vvip_price', 25000),
        ];

        return view('services.ticketing', compact('myTickets', 'ticketPrices'));
    }

    public function buyTicket(Request $request)
    {
        $request->validate([
            'event_name'   => 'required|string|max:150',
            'event_date'   => 'required|date|after:today',
            'ticket_type'  => 'required|string|in:regular,vip,vvip',
            'quantity'     => 'required|integer|min:1|max:10',
            'attendee_name'=> 'required|string|max:100',
            'attendee_email'=> 'required|email',
        ]);

        $prices = [
            'regular' => (float) \App\Models\SystemSetting::get('ticket_regular_price', 2500),
            'vip' => (float) \App\Models\SystemSetting::get('ticket_vip_price', 10000),
            'vvip' => (float) \App\Models\SystemSetting::get('ticket_vvip_price', 25000),
        ];
        $unitPrice = $prices[$request->ticket_type] ?? 2500;
        $total = $unitPrice * (int) $request->quantity;

        $result = $this->deductAndLog(
            'Ticket – ' . $request->event_name . ' (' . strtoupper($request->ticket_type) . ')',
            $total
        );

        if (!$result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message']]);
        }

        // Persist ticket
        $ticket = EventTicket::create([
            'user_id' => Auth::id(),
            'event_name' => $request->event_name,
            'event_date' => $request->event_date,
            'ticket_type' => $request->ticket_type,
            'quantity' => $request->quantity,
            'attendee_name' => $request->attendee_name,
            'attendee_email' => $request->attendee_email,
            'amount_paid' => $total,
            'reference' => $result['txId'],
        ]);

        // Generate Ticket PDF
        $pdfPath = $this->generateTicketPdf($ticket);
        $ticket->update(['ticket_pdf_path' => $pdfPath]);

        return response()->json([
            'status'     => true,
            'message'    => 'Ticket purchased! Check your email for confirmation.',
            'ticket_ref' => $ticket->reference,
            'quantity'   => $request->quantity,
            'total'      => number_format($total, 2),
            'balance'    => number_format($result['balance'], 2),
            'qr_hint'    => 'Present your ticket reference ' . $ticket->reference . ' at the gate.',
            'pdf_url'    => Storage::url($pdfPath),
        ]);
    }

    private function generateTicketPdf(EventTicket $ticket)
    {
        $data = [
            'event_name' => $ticket->event_name,
            'event_date' => \Carbon\Carbon::parse($ticket->event_date)->format('F d, Y'),
            'attendee_name' => $ticket->attendee_name,
            'ticket_type' => $ticket->ticket_type,
            'quantity' => $ticket->quantity,
            'reference' => $ticket->reference,
        ];

        $pdf = Pdf::loadView('pdf.ticket', $data);
        $path = 'tickets/' . $ticket->reference . '.pdf';
        $stored = Storage::disk('public')->put($path, $pdf->output());
        if ($stored !== true || !Storage::disk('public')->exists($path)) {
            throw new \RuntimeException('The document could not be saved.');
        }

        return $path;
    }

    // ─────────────────────────────────────────────
    //  VIRTUAL CARDS
    // ─────────────────────────────────────────────
    public function virtualCard()
    {
        $myCards = VirtualCard::where('user_id', Auth::id())->latest()->get();
        return view('services.virtual-cards', compact('myCards'));
    }

    /**
     * Idempotency guard for card money actions (P1-27). A repeated
     * submit with the same key, or the same payload within a short
     * window when no key is sent, replays the first result instead
     * of debiting again. Returns [cacheKey, replayResponse|null].
     */
    private function cardIdempotency(Request $request, string $action, array $payload): array
    {
        $explicit = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
        $fingerprint = $explicit !== ''
            ? hash('sha256', $action . '|' . $explicit)
            : hash('sha256', $action . '|' . json_encode($payload));
        $cacheKey = 'vcard:idem:' . Auth::id() . ':' . $fingerprint;

        $existing = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (is_array($existing)) {
            $existing['duplicate'] = true;
            return [$cacheKey, response()->json($existing)];
        }

        // Mark as in progress before any debit so a double click
        // that arrives mid-request cannot debit a second time.
        \Illuminate\Support\Facades\Cache::put($cacheKey, [
            'status' => false,
            'message' => 'This request is already being processed. Please wait a moment and check your cards before trying again.',
        ], 180);

        return [$cacheKey, null];
    }

    private function cardIdempotencyForget(string $cacheKey): void
    {
        \Illuminate\Support\Facades\Cache::forget($cacheKey);
    }

    private function cardIdempotencyStore(string $cacheKey, array $response): void
    {
        // Never keep a card CVV in cache for replay.
        if (isset($response['card']['cvv'])) {
            $response['card']['cvv'] = null;
        }
        \Illuminate\Support\Facades\Cache::put($cacheKey, $response, 180);
    }

    public function createVirtualCard(Request $request, VirtualCardService $cardService)
    {
        $request->validate([
            'card_type'   => 'required|string|in:usd,gbp,eur',
            'initial_load'=> 'required|numeric|min:10',
            'idempotency_key' => 'nullable|string|max:128',
        ]);

        [$idemKey, $replay] = $this->cardIdempotency($request, 'create', [
            'card_type' => $request->card_type,
            'initial_load' => (float) $request->initial_load,
        ]);
        if ($replay) {
            return $replay;
        }

        $creationFee = (float) SystemSetting::get(
            'virtual_card_creation_fee_ngn',
            SystemSetting::get('virtual_card_price', 500)
        );
        $rate = [
            'usd' => (float) SystemSetting::get('virtual_card_fx_rate_usd', SystemSetting::get('fx_rate_usd', 1550)),
            'gbp' => (float) SystemSetting::get('virtual_card_fx_rate_gbp', SystemSetting::get('fx_rate_gbp', 1950)),
            'eur' => (float) SystemSetting::get('virtual_card_fx_rate_eur', SystemSetting::get('fx_rate_eur', 1700)),
        ];
        $ngnLoad = (float) $request->initial_load * ($rate[$request->card_type] ?? $rate['usd']);
        $total = $creationFee + $ngnLoad;

        $user = Auth::user();
        $result = $this->deductAndLog(
            'Virtual Card Creation (' . strtoupper($request->card_type) . ')',
            $total
        );

        if (!$result['ok']) {
            $this->cardIdempotencyForget($idemKey);
            return response()->json(['status' => false, 'message' => $result['message']]);
        }

        // Not a success until the card is verified active and funded.
        Transaction::where('transaction_id', $result['txId'])->update(['status' => 'pending']);

        $billingName = $user->fullname ?? $user->username ?? 'FUWA User';
        $providerRes = $cardService->createCard($user, $request->card_type, (float) $request->initial_load, $billingName);
        $cardData = $providerRes['data'] ?? null;

        $verified = ($providerRes['ok'] ?? false) && is_array($cardData)
            && !empty($cardData['card_id'])
            && strtoupper((string) ($cardData['currency'] ?? '')) === strtoupper($request->card_type)
            && ($cardData['status'] ?? null) === 'active'
            && is_numeric($cardData['balance'] ?? null)
            && (float) $cardData['balance'] >= (float) $request->initial_load - 0.01;

        if (!$verified) {
            if (!empty($providerRes['ambiguous']) || !empty($cardData['card_id'])) {
                // A card may exist. Do not refund blindly and do not
                // tell the user it failed outright. It stays pending
                // for reconciliation (P1-27).
                Log::error('Virtual card creation needs reconciliation', [
                    'tx' => $result['txId'],
                    'user_id' => $user->id,
                ]);
                $pending = [
                    'status' => false,
                    'pending' => true,
                    'message' => 'We could not confirm your card yet, so we have not charged you twice or refunded yet. Please do not try again. Contact support with reference ' . $result['txId'] . ' if your card does not appear shortly.',
                    'ref' => $result['txId'],
                ];
                $this->cardIdempotencyStore($idemKey, $pending);
                return response()->json($pending);
            }

            $refund = app(WalletService::class)->failAndRefundDetailed($user, $total, 'Virtual Card Creation Failed', $result['txId']);
            $this->cardIdempotencyForget($idemKey);
            return response()->json(['status' => false, 'refunded' => $refund['ok'], 'message' => ($providerRes['message'] ?? 'We could not create your virtual card.') . ($refund['ok'] ? ' Your wallet has been refunded.' : ' Your refund could not be completed automatically. Please contact support with reference ' . $result['txId'] . '.')]);
        }

        $card = VirtualCard::create([
            'user_id' => $user->id,
            'card_name' => 'Main ' . strtoupper($request->card_type) . ' Card',
            'card_number' => $cardData['card_number'],
            'expiry_date' => $cardData['expiry'],
            'cvv' => $cardData['cvv'],
            'currency' => strtoupper((string) $cardData['currency']),
            'balance' => (float) $cardData['balance'],
            'status' => 'active',
            'reference' => $result['txId'],
            'provider_card_id' => $cardData['card_id'],
        ]);

        Transaction::where('transaction_id', $result['txId'])->update(['status' => 'success']);

        $response = [
            'status'      => true,
            'message'     => 'Virtual card created successfully!',
            'card'        => [
                'number'    => $card->card_number,
                'expiry'    => $card->expiry_date,
                'cvv'       => $cardData['cvv'],
                'currency'  => $card->currency,
                'balance'   => $card->balance,
            ],
            'wallet_balance' => number_format($result['balance'], 2),
            'ref'         => $card->reference,
        ];
        $this->cardIdempotencyStore($idemKey, $response);

        return response()->json($response);
    }

    public function fundVirtualCard(Request $request, VirtualCardService $cardService)
    {
        $request->validate([
            'card_ref'   => 'required|string',
            'amount'     => 'required|numeric|min:10',
            // Accepted for older clients but never used for pricing.
            // The card currency decides the rate (P1-27).
            'currency'   => 'nullable|string|in:usd,gbp,eur',
            'idempotency_key' => 'nullable|string|max:128',
        ]);

        $card = VirtualCard::where('reference', $request->card_ref)->where('user_id', Auth::id())->firstOrFail();

        // Refuse before any debit when there is nothing real to fund.
        if (empty($card->provider_card_id)) {
            return response()->json(['status' => false, 'message' => 'This card cannot be funded right now. You have not been charged. Please contact support.']);
        }
        if (($card->status ?? null) !== 'active') {
            return response()->json(['status' => false, 'message' => 'This card is not active, so it cannot be funded. You have not been charged.']);
        }

        $cardCurrency = strtolower((string) $card->currency);
        $rate  = [
            'usd' => (float) SystemSetting::get('virtual_card_fx_rate_usd', SystemSetting::get('fx_rate_usd', 1550)),
            'gbp' => (float) SystemSetting::get('virtual_card_fx_rate_gbp', SystemSetting::get('fx_rate_gbp', 1950)),
            'eur' => (float) SystemSetting::get('virtual_card_fx_rate_eur', SystemSetting::get('fx_rate_eur', 1700)),
        ];
        if (!isset($rate[$cardCurrency])) {
            return response()->json(['status' => false, 'message' => 'This card currency cannot be funded right now. You have not been charged.']);
        }

        [$idemKey, $replay] = $this->cardIdempotency($request, 'fund', [
            'card_ref' => $request->card_ref,
            'amount' => (float) $request->amount,
            'card_currency' => $cardCurrency,
        ]);
        if ($replay) {
            return $replay;
        }

        $ngnAmount = (float) $request->amount * $rate[$cardCurrency];
        $fee = (float) SystemSetting::get('virtual_card_funding_fee_ngn', 100);
        $total = $ngnAmount + $fee;

        $user = Auth::user();
        $result = $this->deductAndLog(
            'Virtual Card Funding (' . strtoupper($cardCurrency) . ')',
            $total
        );

        if (!$result['ok']) {
            $this->cardIdempotencyForget($idemKey);
            return response()->json(['status' => false, 'message' => $result['message']]);
        }

        Transaction::where('transaction_id', $result['txId'])->update(['status' => 'pending']);

        $expectedBalance = (float) $card->balance + (float) $request->amount;
        $providerRes = $cardService->fundCard($card->provider_card_id, (float) $request->amount, $expectedBalance, strtoupper($cardCurrency));

        if (!($providerRes['ok'] ?? false)) {
            if (!empty($providerRes['ambiguous'])) {
                Log::error('Virtual card funding needs reconciliation', [
                    'tx' => $result['txId'],
                    'user_id' => $user->id,
                    'card_id' => $card->id,
                ]);
                $pending = [
                    'status' => false,
                    'pending' => true,
                    'message' => 'We could not confirm your card funding yet, so we have not refunded yet. Please do not try again. Contact support with reference ' . $result['txId'] . ' if your card balance does not update shortly.',
                    'ref' => $result['txId'],
                ];
                $this->cardIdempotencyStore($idemKey, $pending);
                return response()->json($pending);
            }

            $refund = app(WalletService::class)->failAndRefundDetailed($user, $total, 'Card Funding Failed', $result['txId']);
            $this->cardIdempotencyForget($idemKey);
            return response()->json(['status' => false, 'refunded' => $refund['ok'], 'message' => ($providerRes['message'] ?? 'We could not fund your virtual card.') . ($refund['ok'] ? ' Your wallet has been refunded.' : ' Your refund could not be completed automatically. Please contact support with reference ' . $result['txId'] . '.')]);
        }

        // Local balance comes from the verified card balance, never
        // from adding the request amount blindly.
        $card->balance = (float) ($providerRes['new_balance'] ?? $expectedBalance);
        $card->save();

        Transaction::where('transaction_id', $result['txId'])->update(['status' => 'success']);

        $response = [
            'status'  => true,
            'message' => 'Card funded successfully!',
            'funded'  => $request->amount . ' ' . strtoupper($cardCurrency),
            'card_balance' => $card->balance,
            'balance' => number_format($result['balance'], 2),
            'ref'     => $result['txId'],
        ];
        $this->cardIdempotencyStore($idemKey, $response);

        return response()->json($response);
    }

    // ─────────────────────────────────────────────
    //  FX / CURRENCY EXCHANGE
    // ─────────────────────────────────────────────
    public function fx()
    {
        $rates = [
            'USD' => (float) \App\Models\SystemSetting::get('fx_rate_usd', 1550),
            'GBP' => (float) \App\Models\SystemSetting::get('fx_rate_gbp', 1950),
            'EUR' => (float) \App\Models\SystemSetting::get('fx_rate_eur', 1700),
            'CAD' => (float) \App\Models\SystemSetting::get('fx_rate_cad', 1120),
            'AUD' => (float) \App\Models\SystemSetting::get('fx_rate_aud', 980),
            'CNY' => (float) \App\Models\SystemSetting::get('fx_rate_cny', 215),
        ];
        $fxHistory = Transaction::where('user_email', Auth::user()->email)
            ->where('order_type', 'like', 'FX Exchange%')
            ->latest()
            ->take(10)
            ->get();

        $fxFeePercent = (float) \App\Models\SystemSetting::get('fx_fee_percent', 1.5);

        return view('services.fx', compact('rates', 'fxHistory', 'fxFeePercent'));
    }

    public function exchangeCurrency(Request $request)
    {
        $request->validate([
            'from_currency' => 'required|string|in:NGN,USD,GBP,EUR,CAD,AUD,CNY',
            'to_currency'   => 'required|string|in:NGN,USD,GBP,EUR,CAD,AUD,CNY|different:from_currency',
            'amount'        => 'required|numeric|min:1',
        ]);

        $from = strtoupper($request->from_currency);
        $to   = strtoupper($request->to_currency);
        $amount = (float) $request->amount;
        $user = Auth::user();
        $wallet = app(WalletService::class);

        // Determine rate
        $rate = 0;
        $foreignCur = ($from === 'NGN') ? $to : $from;
        
        try {
            $res = Http::timeout(5)->get("https://open.er-api.com/v6/latest/{$foreignCur}");
            if ($res->successful()) {
                $rates = $res->json('rates');
                if (isset($rates['NGN'])) {
                    $rate = (float) $rates['NGN'];
                }
            }
        } catch (\Exception $e) {
            Log::warning('Exchange rate API failed, falling back to system settings', ['error' => $e->getMessage()]);
        }

        if ($rate <= 0) {
            $rateName = 'fx_rate_' . strtolower($foreignCur);
            $rate = (float) \App\Models\SystemSetting::get($rateName, match($foreignCur) {
                'GBP' => 1950,
                'EUR' => 1700,
                'CAD' => 1120,
                'AUD' => 980,
                'CNY' => 215,
                default => 1550
            });
        }

        $fxFeePercent = (float) \App\Models\SystemSetting::get('fx_fee_percent', 1.5) / 100;

        // Case 1: User converts NGN -> Foreign Currency (debit user's NGN wallet)
        if ($from === 'NGN') {
            $ngnToDebit = $amount;
            $feeNgn = $ngnToDebit * $fxFeePercent;
            $totalNgnDebit = $ngnToDebit + $feeNgn;
            $foreignReceived = $rate > 0 ? ($ngnToDebit / $rate) : 0;

            $debit = $wallet->debit($user, $totalNgnDebit, 'FX Exchange – NGN → ' . $to);
            if (!$debit['ok']) {
                return response()->json(['status' => false, 'message' => $debit['message']]);
            }

            $tx = $debit['transaction'];
            $tx->status = 'success';
            $tx->save();

            return response()->json([
                'status'         => true,
                'message'        => 'Exchange successful. Converted ₦' . number_format($ngnToDebit, 2) . ' to ' . number_format($foreignReceived, 2) . ' ' . $to,
                'received_foreign' => number_format($foreignReceived, 2),
                'received_ngn'   => number_format($ngnToDebit, 2),
                'fee'            => number_format($feeNgn, 2),
                'rate'           => $rate,
                'balance'        => number_format($debit['newBalance'], 2),
                'ref'            => $tx->transaction_id,
            ]);
        }

        // Case 2: User converts Foreign Currency -> NGN (selling foreign currency)
        // CRITICAL SECURITY FIX: Do NOT instantly credit NGN out of thin air.
        // Create an FX settlement request requiring verified deposit proof before credit.
        $ngnValue = $amount * $rate;
        $feeNgn = $ngnValue * $fxFeePercent;
        $netNgn = $ngnValue - $feeNgn;

        $txId = 'FX-REQ-' . strtoupper(bin2hex(random_bytes(4)));
        $currentBalance = (float) ($user->balance?->user_balance ?? 0);

        Transaction::create([
            'user_email'     => $user->email,
            'order_type'     => 'FX Exchange Request – ' . $from . ' → NGN',
            'balance_before' => $currentBalance,
            'balance_after'  => $currentBalance,
            'transaction_id' => $txId,
            'status'         => 'pending',
        ]);

        return response()->json([
            'status'       => true,
            'is_pending'   => true,
            'message'      => 'Exchange request submitted. NGN ' . number_format($netNgn, 2) . ' will be credited once your ' . $from . ' deposit is verified by the exchange desk.',
            'received_ngn' => number_format($netNgn, 2),
            'fee'          => number_format($feeNgn, 2),
            'rate'         => $rate,
            'balance'      => number_format($currentBalance, 2),
            'ref'          => $txId,
        ]);
    }

    public function fxRates()
    {
        $currencies = ['USD', 'GBP', 'EUR', 'CAD', 'AUD', 'CNY'];
        $rates = [];
        
        try {
            $res = Http::timeout(5)->get("https://open.er-api.com/v6/latest/USD");
            if ($res->successful()) {
                $data = $res->json('rates');
                $ngnPerUsd = (float) ($data['NGN'] ?? 1550);
                
                // Base is USD, so calculate other pairs based on NGN/USD
                foreach ($currencies as $cur) {
                    if ($cur === 'USD') {
                        $rates['USD'] = $ngnPerUsd;
                    } else {
                        // Rate of NGN relative to the currency
                        $curPerUsd = (float) ($data[$cur] ?? 1);
                        $rates[$cur] = $curPerUsd > 0 ? ($ngnPerUsd / $curPerUsd) : 1;
                    }
                }
            }
        } catch (\Exception $e) {
            Log::warning('Exchange rate API failed for /rates', ['error' => $e->getMessage()]);
        }

        // Fallbacks
        if (empty($rates)) {
            $rates = [
                'USD' => (float) \App\Models\SystemSetting::get('fx_rate_usd', 1550),
                'GBP' => (float) \App\Models\SystemSetting::get('fx_rate_gbp', 1950),
                'EUR' => (float) \App\Models\SystemSetting::get('fx_rate_eur', 1700),
                'CAD' => (float) \App\Models\SystemSetting::get('fx_rate_cad', 1120),
                'AUD' => (float) \App\Models\SystemSetting::get('fx_rate_aud', 980),
                'CNY' => (float) \App\Models\SystemSetting::get('fx_rate_cny', 215),
            ];
        }

        return response()->json([
            'rates' => $rates,
            'updated_at' => now()->format('H:i:s'),
        ]);
    }

    // ─────────────────────────────────────────────
    //  INVOICING
    // ─────────────────────────────────────────────
    public function invoicing()
    {
        $user = Auth::user();
        $invoices = ServiceInvoice::where('user_id', $user->id)->latest()->get();
        return view('services.invoicing', compact('invoices'));
    }

    public function createInvoice(Request $request)
    {
        $request->validate([
            'client_name'    => 'required|string|max:100',
            'client_email'   => 'required|email',
            'items'          => 'required|array|min:1',
            'items.*.desc'   => 'required|string|max:200',
            'items.*.qty'    => 'required|integer|min:1',
            'items.*.price'  => 'required|numeric|min:0',
            'due_date'       => 'required|date|after:today',
        ]);

        $subtotal = collect($request->items)->sum(fn($i) => $i['qty'] * $i['price']);
        $vatPercent = \App\Models\SystemSetting::get('invoice_vat_percent', 7.5) / 100;
        $vat      = $subtotal * $vatPercent; 
        $total    = $subtotal + $vat;

        $invoiceFee = \App\Models\SystemSetting::get('invoice_creation_fee', 200);
        $result = $this->deductAndLog('Invoice – ' . $request->client_name, $invoiceFee);
        if (!$result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message']]);
        }

        // Persist invoice
        $invoice = ServiceInvoice::create([
            'user_id' => Auth::id(),
            'client_name' => $request->client_name,
            'client_email' => $request->client_email,
            'items' => $request->items,
            'subtotal' => $subtotal,
            'tax_amount' => $vat,
            'total_amount' => $total,
            'due_date' => $request->due_date,
            // No email is sent to the client here, so the invoice is
            // only 'created' until the owner sends the PDF (P1-30).
            'status' => 'created',
            'invoice_number' => 'INV-' . strtoupper(bin2hex(random_bytes(3))),
        ]);

        // Generate Invoice PDF
        $pdfPath = $this->generateInvoicePdf($invoice);
        $invoice->update(['pdf_path' => $pdfPath]);

        return response()->json([
            'status'       => true,
            'message'      => 'Invoice created. It has not been emailed to your client.',
            'emailed'      => false,
            'invoice_no'   => $invoice->invoice_number,
            'subtotal'     => number_format($subtotal, 2),
            'vat'          => number_format($vat, 2),
            'total'        => number_format($total, 2),
            'due_date'     => $request->due_date,
            'client'       => $request->client_name,
            'client_email' => $request->client_email,
            'balance'      => number_format($result['balance'], 2),
            'ref'          => $result['txId'],
            'pdf_url'      => Storage::url($pdfPath),
        ]);
    }

    private function generateInvoicePdf(ServiceInvoice $invoice)
    {
        $data = [
            'invoice_number' => $invoice->invoice_number,
            'date' => $invoice->created_at->format('F d, Y'),
            'due_date' => $invoice->due_date->format('F d, Y'),
            'sender_name' => Auth::user()->name ?? 'Fuwa.NG Services',
            'sender_email' => Auth::user()->email,
            'client_name' => $invoice->client_name,
            'client_email' => $invoice->client_email,
            'items' => $invoice->items,
            'subtotal' => $invoice->subtotal,
            'tax' => $invoice->tax_amount,
            'total' => $invoice->total_amount,
        ];

        $pdf = Pdf::loadView('pdf.invoice', $data);
        $path = 'invoices/' . $invoice->invoice_number . '.pdf';
        $stored = Storage::disk('public')->put($path, $pdf->output());
        if ($stored !== true || !Storage::disk('public')->exists($path)) {
            throw new \RuntimeException('The document could not be saved.');
        }

        return $path;
    }
}

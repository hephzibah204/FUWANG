@php
    $site = \App\Models\SystemSetting::get('site_name', config('app.name'));
    $delta = (float) $amountDelta;
    $status = strtolower((string) $tx->status);
    // Past-tense debit/credit wording only when money actually moved:
    // a successful or refunded transaction with a non-zero amount (P1-31).
    $moneyMoved = in_array($status, ['success', 'refunded'], true) && abs($delta) > 0.004;
    $direction = $delta > 0 ? 'credited' : 'debited';
@endphp
<p>Hello {{ $user->fullname ?? 'there' }},</p>
@if($moneyMoved)
<p>
    <strong>₦{{ number_format(abs($delta), 2) }}</strong> has been <strong>{{ $direction }}</strong> {{ $delta > 0 ? 'to' : 'from' }} your {{ $site }} wallet.
</p>
@elseif(abs($delta) <= 0.004)
<p>No money moved on this transaction. The amount was <strong>₦0.00</strong>.</p>
@else
<p>
    This transaction did not complete, so we are not reporting a debit or credit for it.
    The amount involved was <strong>₦{{ number_format(abs($delta), 2) }}</strong>.
    If a refund is due, it will appear in your wallet history as a separate credit.
</p>
@endif

<p><strong>Transaction type:</strong> {{ e((string) $tx->order_type) }}</p>
<p><strong>Status:</strong> {{ strtoupper(e((string) $tx->status)) }}</p>
@if($tx->transaction_id)
    <p><strong>Reference:</strong> <code>{{ e((string) $tx->transaction_id) }}</code></p>
@endif
<p><strong>Balance before:</strong> ₦{{ number_format((float) $tx->balance_before, 2) }}</p>
<p><strong>Balance after:</strong> ₦{{ number_format((float) $tx->balance_after, 2) }}</p>
<p><strong>Date:</strong> {{ $tx->created_at?->format('M d, Y H:i') }}</p>

<p>If you did not authorize this transaction, contact support immediately.</p>
<p style="color:#666;font-size:12px;">This is an automated notification.</p>

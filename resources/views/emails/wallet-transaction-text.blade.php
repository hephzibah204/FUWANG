@php
    $delta = (float) $amountDelta;
    $status = strtolower((string) $tx->status);
    $moneyMoved = in_array($status, ['success', 'refunded'], true) && abs($delta) > 0.004;
    $direction = $delta > 0 ? 'credited' : 'debited';
@endphp
Hello {{ $user->fullname ?? 'there' }},

@if($moneyMoved)
NGN {{ number_format(abs($delta), 2) }} has been {{ $direction }} {{ $delta > 0 ? 'to' : 'from' }} your wallet.
@elseif(abs($delta) <= 0.004)
No money moved on this transaction. The amount was NGN 0.00.
@else
This transaction did not complete, so we are not reporting a debit or credit for it. The amount involved was NGN {{ number_format(abs($delta), 2) }}. If a refund is due, it will appear in your wallet history as a separate credit.
@endif

Transaction type: {{ $tx->order_type }}
Status: {{ strtoupper((string) $tx->status) }}
@if($tx->transaction_id)
Reference: {{ $tx->transaction_id }}
@endif
Balance before: NGN {{ number_format((float) $tx->balance_before, 2) }}
Balance after: NGN {{ number_format((float) $tx->balance_after, 2) }}
Date: {{ $tx->created_at?->format('M d, Y H:i') }}

If you did not authorize this transaction, contact support immediately.

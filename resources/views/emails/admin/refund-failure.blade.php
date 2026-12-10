A customer refund could not be posted automatically.

Customer email: {{ $customerEmail }}
Amount: NGN {{ number_format($amount, 2) }}
Service: {{ $orderType }}
Debit reference: {{ $transactionId }}
Reason: {{ $error }}

The customer was told the refund is not completed yet. Complete it from the admin panel refund tool using the debit reference above. The refund tool checks every legacy refund reference, so it cannot credit twice.

A wallet funding payment could not be credited automatically.

Customer email: {{ $event->email }}
Amount: NGN {{ number_format((float) $event->amount, 2) }}
Reference: {{ $event->reference }}
Reason: {{ $error }}
Received: {{ $event->created_at }}

The system keeps retrying every few minutes. If it stays failed, credit the customer manually from the admin panel and mark the event resolved so it is never credited twice.

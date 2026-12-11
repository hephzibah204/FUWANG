Fuwa.NG server error

{{ $context }} failed with an unhandled error. The customer was told the admin has been notified; this email is that notification.

When: {{ $occurredAt }}
Error: {{ $exceptionClass }}
Message: {{ $sanitisedMessage }}
Location: {{ $location }}
Reference: {{ $referenceId }}

Full detail is in the application log under the same reference. Repeated identical errors are grouped for 15 minutes, so one email covers a burst.

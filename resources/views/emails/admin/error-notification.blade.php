@extends('emails.layouts.base', ['title' => 'Fuwa.NG server error', 'preheader' => 'An unhandled error reached a customer: ' . $context])

@section('content')
    <div style="display:inline-block;padding:4px 12px;border-radius:999px;background:#FDF3E0;border:1px solid #E8B74C;color:#7A5A12;font-size:12px;font-weight:700;letter-spacing:0.4px;">SERVER ERROR</div>
    <h1 style="margin:14px 0 6px;font-size:22px;line-height:1.3;color:#0D1B34;">An error reached a customer</h1>
    <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#4A5467;">
        {{ $context }} failed with an unhandled error. The customer was told the admin has been notified; this email is that notification.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E2E4E7;border-radius:14px;overflow:hidden;">
        <tr>
            <td style="padding:12px 16px;background:#F2FBFA;font-size:12px;font-weight:700;color:#0E7C66;width:34%;">When</td>
            <td style="padding:12px 16px;font-size:13px;color:#0D1B34;">{{ $occurredAt }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px;background:#F2FBFA;font-size:12px;font-weight:700;color:#0E7C66;">Error</td>
            <td style="padding:12px 16px;font-size:13px;color:#0D1B34;">{{ $exceptionClass }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px;background:#F2FBFA;font-size:12px;font-weight:700;color:#0E7C66;">Message</td>
            <td style="padding:12px 16px;font-size:13px;line-height:1.6;color:#0D1B34;">{{ $sanitisedMessage }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px;background:#F2FBFA;font-size:12px;font-weight:700;color:#0E7C66;">Location</td>
            <td style="padding:12px 16px;font-size:13px;color:#0D1B34;">{{ $location }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px;background:#F2FBFA;font-size:12px;font-weight:700;color:#0E7C66;">Reference</td>
            <td style="padding:12px 16px;font-size:13px;color:#0D1B34;">{{ $referenceId }}</td>
        </tr>
    </table>

    <p style="margin:18px 0 0;font-size:13px;line-height:1.6;color:#4A5467;">
        Full detail is in the application log under the same reference. Repeated identical errors are grouped for 15 minutes, so one email covers a burst.
    </p>
@endsection

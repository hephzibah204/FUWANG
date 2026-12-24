@php $name = $user->fullname ?? $user->username ?? $user->email; @endphp
@if($decision === 'approved')
Welcome aboard, {{ $name }}

Your Fuwa Developer API application has been approved. You can now generate live and test API keys, fund your wallet, and start integrating.

Base URL: https://fuwa.ng/api/v1
Developer portal: {{ url('/developer') }}
Documentation: {{ url('/developer/docs') }}
@else
Hello {{ $name }}

We reviewed your Fuwa Developer API application and we cannot approve it at this time.
@if($reason)

Reason: {{ $reason }}
@endif

You can update your application and apply again: {{ url('/developer') }}
@endif

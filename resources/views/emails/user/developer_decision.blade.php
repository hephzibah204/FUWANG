@php $name = $user->fullname ?? $user->username ?? $user->email; @endphp
@extends('emails.layouts.base', ['title' => $decision === 'approved' ? 'Developer API approved' : 'Developer API application update', 'preheader' => $decision === 'approved' ? 'You can now generate API keys and start integrating.' : 'An update on your developer application.'])
@section('content')
@if($decision === 'approved')
    <div style="display:inline-block;padding:6px 12px;border-radius:999px;background:#E6F7F3;color:#0E7C66;font-size:12px;font-weight:700;">APPROVED</div>
    <h1 style="margin:14px 0 10px;font-size:22px;line-height:1.3;color:#0D1B34;">Welcome aboard, {{ $name }}</h1>
    <p style="margin:0 0 14px;font-size:14px;line-height:1.7;color:#33415C;">Your Fuwa Developer API application has been approved. You can now generate live and test API keys, fund your wallet, and start verifying identities from your own product.</p>
    <div style="margin:18px 0;padding:16px;border:1px solid #E2E4E7;border-left:4px solid #E8B74C;border-radius:14px;background:#F2FBFA;">
        <div style="font-size:12px;font-weight:700;color:#0D1B34;margin-bottom:8px;">QUICK START</div>
        <ol style="margin:0;padding-left:18px;font-size:13px;line-height:1.9;color:#33415C;">
            <li>Open the developer portal and generate a test key.</li>
            <li>Try the sandbox, no wallet charge on test keys.</li>
            <li>Fund your wallet, switch to a live key, and go live.</li>
        </ol>
        <div style="margin-top:10px;font-size:13px;color:#33415C;">Base URL: <strong style="color:#0D1B34;">https://fuwa.ng/api/v1</strong></div>
    </div>
    <a href="{{ url('/developer') }}" style="display:inline-block;background:#2DC4AF;color:#0D1B34;text-decoration:none;padding:13px 20px;border-radius:12px;font-weight:700;font-size:14px;">Open Developer Portal</a>
    <p style="margin:16px 0 0;font-size:13px;line-height:1.7;color:#4A5467;">Full documentation: <a href="{{ url('/developer/docs') }}" style="color:#0E7C66;">fuwa.ng/developer/docs</a></p>
@else
    <div style="display:inline-block;padding:6px 12px;border-radius:999px;background:#FFF4E0;color:#8A5A00;font-size:12px;font-weight:700;">NOT APPROVED YET</div>
    <h1 style="margin:14px 0 10px;font-size:22px;line-height:1.3;color:#0D1B34;">Hello {{ $name }}</h1>
    <p style="margin:0 0 14px;font-size:14px;line-height:1.7;color:#33415C;">We reviewed your Fuwa Developer API application and we cannot approve it at this time.</p>
    @if($reason)
    <div style="margin:18px 0;padding:16px;border:1px solid #E2E4E7;border-left:4px solid #E8B74C;border-radius:14px;background:#F2FBFA;">
        <div style="font-size:12px;font-weight:700;color:#0D1B34;margin-bottom:6px;">REASON</div>
        <p style="margin:0;font-size:13px;line-height:1.7;color:#33415C;">{{ $reason }}</p>
    </div>
    @endif
    <p style="margin:0 0 14px;font-size:14px;line-height:1.7;color:#33415C;">You can update your application details and apply again from the developer portal. If you believe this was a mistake, reply to this email and we will take another look.</p>
    <a href="{{ url('/developer') }}" style="display:inline-block;background:#0D1B34;color:#FFFFFF;text-decoration:none;padding:13px 20px;border-radius:12px;font-weight:700;font-size:14px;">Review My Application</a>
@endif
@endsection

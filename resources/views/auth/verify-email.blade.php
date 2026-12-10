@extends('layouts.nexus')

@section('title', 'Verify email | ' . config('app.name'))
@section('public_wrapper_class', 'none')

@section('content')
<div class="auth-container">
    <div class="auth-brand">
        <a href="/" class="logo d-flex align-items-center mb-4 text-decoration-none">
            <img src="{{ \App\Models\SystemSetting::get('site_logo_url', '/images/logo.png') }}" alt="{{ \App\Models\SystemSetting::get('site_name', 'Fuwa.NG') }}" style="height: 40px; width: 40px; object-fit: contain; margin-right: 10px;">
            <span class="text-white font-weight-bold" style="font-size: 1.5rem;">Fuwa<span class="text-primary">.NG</span></span>
        </a>
        <h2>Confirm your email</h2>
        <p>A verification link is emailed to <strong class="text-white">{{ Auth::user()->email }}</strong> when you register or request a new one below. Click the link in that email to unlock your dashboard and full account access.</p>
        <div class="brand-features">
            <div class="brand-feat"><i class="fa-solid fa-envelope-circle-check"></i> Check inbox &amp; spam</div>
            <div class="brand-feat"><i class="fa-solid fa-link"></i> Link expires for your security</div>
        </div>
    </div>

    <div class="auth-form-side">
        <div class="auth-card">
            <h2>Didn’t get the email?</h2>
            <p class="auth-sub">First, check your <strong class="text-white">spam or promotions folder</strong>. The verification email sometimes lands there instead of your inbox. If it is not there, request a new link below, and confirm the email address above is exactly right.</p>

            @if (session('status'))
                <p class="text-success small text-center mb-3">{{ session('status') }}</p>
            @endif

            @if (session('warning'))
                <div class="alert alert-warning py-2.5 px-3 small rounded-3 mb-3" style="background: rgba(245, 158, 11, 0.15); border: 1px solid rgba(245, 158, 11, 0.3); color: #fde68a;">
                    <i class="fa-solid fa-triangle-exclamation mr-2"></i>{{ session('warning') }}
                </div>
            @endif

            @if (session('error'))
                <div class="alert alert-danger py-2.5 px-3 small rounded-3 mb-3" style="background: rgba(239, 68, 68, 0.15); border: 1px solid rgba(239, 68, 68, 0.3); color: #fca5a5;">
                    <i class="fa-solid fa-circle-exclamation mr-2"></i>{{ session('error') }}
                </div>
            @endif

            <form method="POST" action="{{ route('verification.send') }}" class="auth-form">
                @csrf
                <button type="submit" class="btn btn-primary btn-block py-3 font-weight-bold">
                    <i class="fa-solid fa-paper-plane mr-2"></i> Resend verification email
                </button>
            </form>

            <p class="text-white-50 small text-center mt-4 mb-0">
                Need to use a different email?
                <a href="{{ route('logout') }}" class="text-primary font-weight-bold" onclick="event.preventDefault(); document.getElementById('logout-form').submit();">Sign out</a>
                and register again, or contact support to update your address.
            </p>
            <form id="logout-form" action="{{ route('logout') }}" method="POST" class="d-none">
                @csrf
            </form>
        </div>
    </div>
</div>
@endsection

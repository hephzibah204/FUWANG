@extends('layouts.nexus')

@section('title', 'NIN services - ' . \App\Models\SystemSetting::get('site_name', 'Fuwa.NG'))

@section('content')
<div class="service-page suite-page">
    <div class="suite-head">
        <div>
            <p class="suite-kicker">NIN services</p>
            <h1>NIN services</h1>
            <p class="suite-lede">NIN checks, slip printing, validation and clearance. Pick a service. The fee is charged from your wallet when you submit and refunded if it fails.</p>
            @if(!empty($isAgent))
                <p class="suite-agent">Agent wholesale rates applied: 15% off the fees below.</p>
            @endif
        </div>
        @if(!empty($isAgent))
            <div class="suite-head-actions">
                <a href="{{ route('agent.dashboard') }}" class="btn btn-primary btn-sm">Agent dashboard</a>
                <a href="{{ route('agent.switch_mode', ['mode' => 'user']) }}" class="btn btn-outline-secondary btn-sm">User dashboard</a>
            </div>
        @else
            <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm">Back to dashboard</a>
        @endif
    </div>

    <div class="suite-list">
            <a class="suite-row" href="{{ route('services.nin') }}">
                <span class="suite-main"><span class="suite-title">NIN Verification</span><span class="suite-desc">Check an 11-digit NIN and see the record.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['nin']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['nin']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['nin']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['nin']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Open</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin') }}">
                <span class="suite-main"><span class="suite-title">Print NIN Slip</span><span class="suite-desc">Standard, premium, regular and vNIN slips.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['nin']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['nin']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['nin']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['nin']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Print slip</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.validation') }}">
                <span class="suite-main"><span class="suite-title">NIN Validation</span><span class="suite-desc">Fix Record Not Found on bank and SIM registration.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['validation']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['validation']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['validation']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['validation']['effective'] ?? 700, 2) }}</span>
                    @endif
                    <span class="suite-action">Validate</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.personalization') }}">
                <span class="suite-main"><span class="suite-title">Personalization</span><span class="suite-desc">Personalise a tracking ID and get a printable NIN slip. The tracking ID stays the same.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['personalization']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['personalization']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['personalization']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['personalization']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Personalise</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.clearance') }}">
                <span class="suite-main"><span class="suite-title">IPE Clearance</span><span class="suite-desc">Clear an in-processing error. You get a new tracking ID.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['clearance']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['clearance']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['clearance']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['clearance']['effective'] ?? 800, 2) }}</span>
                    @endif
                    <span class="suite-action">Clear error</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin_face') }}">
                <span class="suite-main"><span class="suite-title">Face Verification</span><span class="suite-desc">Match a selfie against the NIN record.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['selfie']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['selfie']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['selfie']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['selfie']['effective'] ?? 250, 2) }}</span>
                    @endif
                    <span class="suite-action">Match face</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin', ['mode' => 'phone']) }}">
                <span class="suite-main"><span class="suite-title">Phone Lookup</span><span class="suite-desc">Find the NIN linked to a registered phone number.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['phone']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['phone']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['phone']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['phone']['effective'] ?? 250, 2) }}</span>
                    @endif
                    <span class="suite-action">Find by phone</span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin', ['mode' => 'tracking']) }}">
                <span class="suite-main"><span class="suite-title">Tracking ID Lookup</span><span class="suite-desc">Retrieve the NIN record from an enrolment tracking ID.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['tracking']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['tracking']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['tracking']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['tracking']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Search</span>
                </span>
            </a>
    </div>
</div>

@push('styles')
<style>
    /* Logo palette only: navy #0D1B34, teal #2DC4AF, gold #E8B74C, white #FFFFFF, stated tints. */
    .suite-page .suite-head{display:flex; flex-wrap:wrap; gap:16px; align-items:flex-start; justify-content:space-between; border-bottom:1px solid var(--fuwa-line); padding-bottom:20px; margin-bottom:8px;}
    .suite-page .suite-kicker{font-size:12px; font-weight:700; letter-spacing:.14em; text-transform:uppercase; color:var(--fuwa-teal-ink); margin:0 0 8px;}
    .suite-page h1{font-size:30px; font-weight:750; line-height:1.15; margin:0 0 8px; color:var(--fuwa-navy);}
    .suite-page .suite-lede{color:var(--fuwa-ink-2); max-width:62ch; margin:0;}
    .suite-page .suite-agent{color:var(--fuwa-teal-ink); font-weight:650; margin:10px 0 0;}
    .suite-page .suite-head-actions{display:flex; gap:8px; flex-wrap:wrap;}
    .suite-page .suite-list{border-top:2px solid var(--fuwa-navy);}
    .suite-page .suite-row{display:flex; gap:16px; align-items:center; justify-content:space-between; padding:18px 4px; border-bottom:1px solid var(--fuwa-line); text-decoration:none; min-height:44px;}
    .suite-page .suite-row:hover{background:var(--fuwa-hover);}
    .suite-page .suite-row:focus-visible{outline:2px solid var(--fuwa-teal); outline-offset:2px;}
    .suite-page .suite-main{display:block; min-width:0;}
    .suite-page .suite-title{display:block; font-size:17px; font-weight:700; color:var(--fuwa-navy);}
    .suite-page .suite-desc{display:block; color:var(--fuwa-ink-2); font-size:14px; margin-top:2px;}
    .suite-page .suite-side{display:flex; flex-direction:column; align-items:flex-end; gap:2px; flex-shrink:0; text-align:right;}
    .suite-page .suite-price{font-size:17px; font-weight:750; color:var(--fuwa-navy); white-space:nowrap;}
    .suite-page .suite-price del{color:var(--fuwa-ink-2); font-weight:500; font-size:14px;}
    .suite-page .suite-action{font-size:14px; font-weight:650; color:var(--fuwa-teal-ink); white-space:nowrap;}
    @media (max-width:640px){
        .suite-page h1{font-size:24px;}
        .suite-page .suite-row{padding:16px 2px;}
        .suite-page .suite-title{font-size:16px;}
    }
</style>
@endpush
@endsection

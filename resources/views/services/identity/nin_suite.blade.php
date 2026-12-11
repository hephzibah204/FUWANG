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
                <p class="suite-agent">Agent wholesale rates applied: {{ rtrim(rtrim(number_format(\App\Services\Pricing\PriceResolverService::agentDiscountPercent(),1),'0'),'.') }}% off the fees below.</p>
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
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-id-card"></i></span><span class="suite-main"><span class="suite-title">NIN Verification</span><span class="suite-desc">Check an 11-digit NIN and see the record.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['nin']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['nin']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['nin']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['nin']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Launch <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin') }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-print"></i></span><span class="suite-main"><span class="suite-title">Print NIN Slip</span><span class="suite-desc">Standard, premium, regular and vNIN slips.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['nin']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['nin']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['nin']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['nin']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Print <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.validation') }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-file-circle-check"></i></span><span class="suite-main"><span class="suite-title">NIN Validation</span><span class="suite-desc">Fix Record Not Found on bank and SIM registration.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['validation']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['validation']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['validation']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['validation']['effective'] ?? 700, 2) }}</span>
                    @endif
                    <span class="suite-action">Validate <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.personalization') }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-users"></i></span><span class="suite-main"><span class="suite-title">Personalization</span><span class="suite-desc">Personalise a tracking ID and get a printable NIN slip. The tracking ID stays the same.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['personalization']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['personalization']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['personalization']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['personalization']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Personalize <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.clearance') }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-user-check"></i></span><span class="suite-main"><span class="suite-title">IPE Clearance</span><span class="suite-desc">Clear an in-processing error. You get a new tracking ID.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['clearance']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['clearance']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['clearance']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['clearance']['effective'] ?? 800, 2) }}</span>
                    @endif
                    <span class="suite-action">Clear Error <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin_face') }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-camera"></i></span><span class="suite-main"><span class="suite-title">Face Verification</span><span class="suite-desc">Match a selfie against the NIN record.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['selfie']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['selfie']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['selfie']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['selfie']['effective'] ?? 250, 2) }}</span>
                    @endif
                    <span class="suite-action">Verify Face <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin', ['mode' => 'phone']) }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-phone"></i></span><span class="suite-main"><span class="suite-title">Phone Lookup</span><span class="suite-desc">Find the NIN linked to a registered phone number.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['phone']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['phone']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['phone']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['phone']['effective'] ?? 250, 2) }}</span>
                    @endif
                    <span class="suite-action">Find by phone <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
                </span>
            </a>
            <a class="suite-row" href="{{ route('services.nin', ['mode' => 'tracking']) }}">
                <span class="suite-icon" aria-hidden="true"><i class="fa-solid fa-magnifying-glass"></i></span><span class="suite-main"><span class="suite-title">Tracking ID Lookup</span><span class="suite-desc">Retrieve the NIN record from an enrolment tracking ID.</span></span>
                <span class="suite-side">
                    @if(!empty($suitePrices['tracking']['is_discounted']))
                        <span class="suite-price"><del>₦{{ number_format($suitePrices['tracking']['standard'], 2) }}</del> ₦{{ number_format($suitePrices['tracking']['effective'], 2) }}</span>
                    @else
                        <span class="suite-price">₦{{ number_format($suitePrices['tracking']['effective'] ?? 200, 2) }}</span>
                    @endif
                    <span class="suite-action">Search <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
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

    /* Sample adaptation round 7: 2-col service cards, pill actions */
    .suite-page{background:transparent!important; border:0!important; padding:0!important;}
    .suite-page .suite-head{border-bottom:0; padding-bottom:6px;}
    .suite-page .suite-list{border-top:0; display:grid; grid-template-columns:repeat(2,1fr); gap:14px;}
    .suite-page .suite-row{flex-direction:column; align-items:center; text-align:center; gap:6px;
        background:#ffffff; border:1px solid var(--fuwa-line); border-radius:22px; padding:20px 14px 16px;
        box-shadow:0 8px 22px rgba(13,27,52,.06);}
    .suite-page .suite-row:hover{background:#ffffff; border-color:var(--fuwa-teal);}
    .suite-page .suite-icon{font-size:34px; line-height:1; color:var(--fuwa-navy);}
    .suite-page .suite-row:nth-child(3n+2) .suite-icon{color:var(--fuwa-teal-ink);}
    .suite-page .suite-row:nth-child(3n) .suite-icon{color:var(--fuwa-gold-ink);}
    .suite-page .suite-title{font-size:16px; font-weight:800;}
    .suite-page .suite-desc{display:none;}
    .suite-page .suite-side{align-items:center; text-align:center; gap:10px; width:100%;}
    .suite-page .suite-price{font-size:18px; font-weight:800;}
    .suite-page .suite-action{display:flex; align-items:center; justify-content:center; gap:8px; width:100%;
        background:var(--fuwa-navy); color:#ffffff; border-radius:999px; padding:10px 12px; font-size:14px; font-weight:750;}
    .suite-page .suite-row:nth-child(3n+2) .suite-action{background:var(--fuwa-teal); color:var(--fuwa-navy);}
    .suite-page .suite-row:nth-child(3n) .suite-action{background:var(--fuwa-gold); color:var(--fuwa-navy);}
    html[data-theme="dark"] .suite-page .suite-row{background:#202D44; border-color:rgba(255,255,255,.14); box-shadow:none;}
    html[data-theme="dark"] .suite-page .suite-title,html[data-theme="dark"] .suite-page .suite-price{color:#ffffff;}
    html[data-theme="dark"] .suite-page .suite-icon{color:#2DC4AF;}
    html[data-theme="dark"] .suite-page .suite-row:nth-child(3n) .suite-icon{color:#E8B74C;}
    html[data-theme="dark"] .suite-page h1{color:#ffffff;}
    @media (max-width:360px){.suite-page .suite-list{gap:10px;} .suite-page .suite-title{font-size:15px;}}

    /* Round 9 sample match: bigger icons, taller pills, roomier cards */
    .suite-page .suite-list{gap:16px;}
    .suite-page .suite-row{border-radius:24px; padding:24px 14px 18px; gap:8px; box-shadow:0 10px 26px rgba(13,27,52,.07);}
    .suite-page .suite-icon{font-size:42px; margin-bottom:2px;}
    .suite-page .suite-title{font-size:17px; line-height:1.25;}
    .suite-page .suite-price{font-size:20px;}
    .suite-page .suite-side{gap:12px;}
    .suite-page .suite-action{min-height:48px; font-size:15px; padding:12px;}
    .suite-page .suite-head{margin-bottom:14px;}

    .suite-page .suite-icon{width:56px; height:56px; border-radius:16px; display:grid; place-items:center;
        background:var(--fuwa-navy-tint,#E7EAF0); font-size:27px; margin-bottom:4px;}
    .suite-page .suite-row:nth-child(3n+2) .suite-icon{background:var(--fuwa-teal-tint,#E6F8F5);}
    .suite-page .suite-row:nth-child(3n) .suite-icon{background:var(--fuwa-gold-tint,#FBF3DF);}
    html[data-theme="dark"] .suite-page .suite-icon{background:#0D1B34;}

    /* Round 11 compact (owner: cards too big, icons too big) */
    .suite-page .suite-list{gap:10px;}
    .suite-page .suite-row{border-radius:18px; padding:14px 12px 12px; gap:5px;}
    .suite-page .suite-icon{width:36px; height:36px; border-radius:11px; font-size:18px; margin-bottom:2px;}
    .suite-page .suite-title{font-size:14px; line-height:1.3;}
    .suite-page .suite-price{font-size:15px;}
    .suite-page .suite-side{gap:8px;}
    .suite-page .suite-action{min-height:40px; font-size:13.5px; padding:8px 10px; gap:6px;}
    .suite-page h1{font-size:24px;}
    .suite-page .suite-lede{font-size:14px;}
    .suite-page .suite-head{margin-bottom:10px;}
</style>
@endpush
@endsection

@extends('layouts.nexus')

@section('title', $docs['title'])

@section('content')
@php
    $sampleFor = fn ($endpoint) => \App\Services\DeveloperApi\DeveloperDocs::samples($endpoint, $baseUrl);
    $priceFor = function ($endpoint) use ($developerPricing) {
        if (!empty($endpoint['price_key'])) {
            return '₦' . number_format($developerPricing[$endpoint['price_key']] ?? 0, 2) . ' / call';
        }
        return $endpoint['price'] ?? 'Free';
    };
    $pretty = fn ($value) => isset($value['_raw']) ? $value['_raw'] : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
@endphp
<div class="dd">
    <div class="dd-hero">
        <div class="dd-hero-badge">Developer API v{{ $docsVersion }}</div>
        <h2>{{ $docs['title'] }}</h2>
        <p>{{ $docs['intro'] }}</p>
        <div class="dd-base"><span>Base URL</span><code>{{ $baseUrl }}</code>
            <button type="button" class="dd-copy" data-copy="{{ $baseUrl }}">Copy</button>
        </div>
        <div class="dd-hero-actions">
            <a href="{{ route('developer.sandbox') }}" class="dd-btn dd-btn-gold">API Sandbox</a>
            <a href="{{ route('developer.docs.pdf') }}" class="dd-btn dd-btn-ghost">Download PDF</a>
            <a href="{{ route('developer.docs.guide') }}" target="_blank" rel="noopener" class="dd-btn dd-btn-ghost">Integration Guide</a>
            <a href="{{ route('developer.openapi.v1') }}" target="_blank" rel="noopener" class="dd-btn dd-btn-ghost">OpenAPI Spec</a>
            <a href="{{ route('developer.postman.v1') }}" target="_blank" rel="noopener" class="dd-btn dd-btn-ghost">Postman Collection</a>
            <a href="{{ route('developer.portal') }}" class="dd-btn dd-btn-ghost">Portal</a>
        </div>
    </div>

    <nav class="dd-chips" aria-label="Documentation contents">
        <a href="#quickstart">Quickstart</a><a href="#auth">Auth</a><a href="#consent">Consent</a>
        <a href="#test-keys">Test Keys</a><a href="#idempotency">Idempotency</a><a href="#errors">Errors</a>
        <a href="#rate-limits">Rate Limits</a><a href="#pricing">Pricing</a><a href="#endpoints">Endpoints</a>
        <a href="#webhooks">Webhooks</a><a href="#reconciliation">Reconciliation</a><a href="#changelog">Changelog</a>
    </nav>

    <div class="dd-langbar">
        <span>Code samples</span>
        @foreach(['curl' => 'cURL', 'php' => 'PHP', 'node' => 'Node', 'python' => 'Python'] as $lang => $label)
            <button type="button" class="dd-lang {{ $lang === 'curl' ? 'active' : '' }}" data-lang="{{ $lang }}">{{ $label }}</button>
        @endforeach
    </div>

    <section id="quickstart" class="dd-card">
        <h3>Quickstart, first call in five minutes</h3>
        <ol class="dd-steps">
            <li><strong>Apply</strong> for API access in the portal and accept the data-processing terms.</li>
            <li><strong>Create a test key</strong> (<code>nx_test_</code>) and run the NIN sample below. No wallet debit.</li>
            <li><strong>Fund your wallet</strong> and create a live key (<code>nx_</code>). Keys are shown once; store server-side only.</li>
            <li><strong>Send consent and reason</strong> with every verification, plus an <code>Idempotency-Key</code> header.</li>
            <li><strong>Reconcile</strong> with <code>GET /charges</code> and register a webhook for async results.</li>
        </ol>
        @php $nin = collect($richGroups['Identity Verification'])->firstWhere('path', '/verifications/nin'); @endphp
        @include('developer.partials.code-samples', ['samples' => $sampleFor($nin), 'id' => 'quickstart'])
    </section>

    <section id="auth" class="dd-card">
        <h3>Authentication</h3>
        <p>{{ $docs['auth'] }}</p>
        <ul>
            <li>Send <code>Authorization: Bearer nx_&lt;YOUR_TOKEN&gt;</code> on every request, from your backend only.</li>
            <li>Live keys start <code>nx_</code>, test keys <code>nx_test_</code>. A key is shown once at creation.</li>
            <li>Keys can be scoped (verifications, VTU, account), IP-allowlisted, rotated with a 24-hour grace period, and revoked instantly.</li>
            <li>Until access is approved, calls return <code>403 api_access_denied</code> with your <code>access_status</code>.</li>
            <li>Billable calls need wallet balance. Low balance returns <code>402 fund_not_sufficient</code>; the key is never suspended for that.</li>
        </ul>
    </section>

    <section id="consent" class="dd-card">
        <h3>Consent and statutory reason</h3>
        <p>Every verification POST must carry the subject consent you obtained and your statutory purpose. Without them the call is rejected <code>422 consent_required</code> before any debit, test keys included. Your attestation is logged with the result.</p>
        <pre class="dd-code">{
  "consent": { "obtained": true, "method": "online_checkbox", "timestamp": "2026-12-23T10:15:00Z" },
  "reason": "kycVerification"
}</pre>
        <p><strong>Methods:</strong> in_person, online_checkbox, signed_form, otp, ussd, voice_recording, written.<br>
        <strong>Reasons:</strong> financialProducts, accountOpening, kycVerification, creditAssessment, fraudPrevention, regulatoryCompliance, employmentScreening, tenantScreening, insuranceUnderwriting, ageVerification.</p>
        <p>Verification personal data is erased after 90 days, or sooner with <code>DELETE /verifications/{id}</code>. Reference, status and charge remain for reconciliation.</p>
    </section>

    <section id="test-keys" class="dd-card">
        <h3>Test keys and sandbox</h3>
        <p><code>nx_test_</code> keys return deterministic results in the exact live response shape, with no wallet debit and no balance gate. Consent and reason are still required, so your integration is production-shaped from day one.</p>
        <div class="dd-table-wrap"><table class="dd-table">
            <tr><th>Identifier</th><th>Result</th></tr>
            <tr><td>All zeros, e.g. <code>00000000000</code></td><td>404 not_found</td></tr>
            <tr><td>All nines, e.g. <code>99999999999</code></td><td>202 waiting_for_review</td></tr>
            <tr><td><code>51515151515</code></td><td>502 provider_error, refunded shape</td></tr>
            <tr><td>Any other valid identifier</td><td>200 verified sample record</td></tr>
        </table></div>
    </section>

    <section id="idempotency" class="dd-card">
        <h3>Idempotency and safe retries</h3>
        <p>Send a unique <code>Idempotency-Key</code> header on every billable POST, one per logical operation. A retry with the same key and payload replays the original result without a second debit. The same key with a different payload returns <code>409 idempotency_conflict</code>. Keys are honoured for 48 hours. VTU purchases also accept a <code>request_id</code> body field.</p>
        <p>Retry only on 429, 502 and 503, with exponential backoff and the same Idempotency-Key. Never retry a 4xx validation or consent error unchanged.</p>
    </section>

    <section id="errors" class="dd-card">
        <h3>Errors</h3>
        <p>Every error uses one envelope. Code against <code>error.code</code>, show <code>message</code> to humans, quote <code>error.request_id</code> to support.</p>
        <pre class="dd-code">{
  "status": false,
  "message": "No record found for the supplied NIN.",
  "error": { "code": "not_found", "message": "No record found for the supplied NIN.", "request_id": "req_01JXYZABCDEF" }
}</pre>
        <div class="dd-table-wrap"><table class="dd-table">
            <tr><th>HTTP</th><th>Code</th><th>Meaning</th></tr>
            @foreach($errorTable as [$http, $code, $meaning])
                <tr><td>{{ $http }}</td><td><code>{{ $code }}</code></td><td>{{ $meaning }}</td></tr>
            @endforeach
        </table></div>
    </section>

    <section id="rate-limits" class="dd-card">
        <h3>Rate limits and spend caps</h3>
        <ul>
            <li>Default <strong>60 requests per minute per key</strong>. Responses carry <code>X-RateLimit-Limit</code>, <code>X-RateLimit-Remaining</code> and <code>X-RateLimit-Reset</code>.</li>
            <li>Over the limit: <code>429 rate_limited</code> with <code>Retry-After</code>. Honour it; do not hammer.</li>
            <li>Each key has a <strong>daily spend cap</strong>, default ₦50,000, settable per key in the portal. Over it: <code>429 spend_cap_exceeded</code> before debit. Refunds restore cap room.</li>
            <li>Repeated abuse velocity can suspend a key automatically. Keep one key per environment and rotate on suspicion.</li>
        </ul>
    </section>

    <section id="pricing" class="dd-card">
        <h3>Pricing @if($user && $user->hasCustomApiPricing()) <span class="dd-badge">Custom rates</span> @endif</h3>
        <p>Your current developer rates. Money in responses is integer kobo: <code>amount_charged_kobo</code>, <code>balance_after_kobo</code>, <code>currency: NGN</code>. Failed checks are refunded in full.</p>
        <div class="dd-table-wrap"><table class="dd-table">
            <tr><th>Service</th><th class="dd-right">Price</th></tr>
            @foreach([
                'NIN Verification' => 'developer_api_nin_price', 'NIN by Share Code' => 'developer_api_share_code_price',
                'Selfie NIN' => 'developer_api_selfie_price', 'Phone Lookup' => 'developer_api_phone_price',
                'BVN Basic' => 'developer_api_bvn_basic_price', 'BVN Premium' => 'developer_api_bvn_premium_price',
                'NIN Validation' => 'developer_api_nin_validation_price', 'IPE Clearance' => 'developer_api_ipe_clearance_price',
                'CAC Verification' => 'developer_api_cac_price', 'TIN Verification' => 'developer_api_tin_price',
                "Driver's Licence" => 'developer_api_drivers_license_price', "Voter's Card" => 'developer_api_voters_card_price',
            ] as $label => $key)
                <tr><td>{{ $label }}</td><td class="dd-right"><strong>₦{{ number_format($developerPricing[$key] ?? 0, 2) }}</strong></td></tr>
            @endforeach
            <tr><td>Airtime</td><td class="dd-right"><strong>{{ number_format($developerPricing['developer_api_vtu_airtime_discount'], 1) }}% discount</strong></td></tr>
            <tr><td>Data</td><td class="dd-right"><strong>{{ number_format($developerPricing['developer_api_vtu_data_discount'], 1) }}% discount</strong></td></tr>
            <tr><td>Cable TV</td><td class="dd-right"><strong>₦{{ number_format($developerPricing['developer_api_vtu_cable_fee'], 2) }} fee</strong></td></tr>
            <tr><td>Electricity</td><td class="dd-right"><strong>₦{{ number_format($developerPricing['developer_api_vtu_electricity_fee'], 2) }} fee</strong></td></tr>
        </table></div>
    </section>

    <section id="endpoints">
        <h3 class="dd-section-title">Endpoint reference</h3>
        <p class="dd-muted">Every endpoint with request, success and error examples. Switch language once above; every sample follows.</p>
        @foreach($richGroups as $groupName => $groupEndpoints)
            <h4 class="dd-group">{{ $groupName }}</h4>
            @foreach($groupEndpoints as $endpoint)
                <article class="dd-card dd-endpoint" id="ep-{{ Str::slug($endpoint['method'] . '-' . $endpoint['path']) }}">
                    <div class="dd-ep-head">
                        <span class="dd-method dd-{{ strtolower($endpoint['method']) }}">{{ $endpoint['method'] }}</span>
                        <code class="dd-path">{{ $endpoint['path'] }}</code>
                        <span class="dd-price">{{ $priceFor($endpoint) }}</span>
                    </div>
                    <h5>{{ $endpoint['name'] }}</h5>
                    <p>{{ $endpoint['summary'] }}</p>
                    @if(!empty($endpoint['notes']))<p class="dd-note">{{ $endpoint['notes'] }}</p>@endif
                    @include('developer.partials.code-samples', ['samples' => $sampleFor($endpoint), 'id' => Str::slug($endpoint['method'] . $endpoint['path'])])
                    <div class="dd-io">
                        <div>
                            <h6>Success response</h6>
                            <pre class="dd-code">{{ $pretty($endpoint['response']) }}</pre>
                        </div>
                        <div>
                            <h6>Error {{ $endpoint['error'][0] }}</h6>
                            <pre class="dd-code dd-code-error">{{ $pretty($endpoint['error'][1]) }}</pre>
                        </div>
                    </div>
                </article>
            @endforeach
        @endforeach
    </section>

    <section id="webhooks" class="dd-card">
        <h3>Webhooks, verify every delivery</h3>
        <p>Events: <code>clearance.completed</code>, <code>clearance.failed</code>, <code>validation.completed</code>, <code>validation.failed</code>, <code>wallet.refunded</code>, <code>wallet.low_balance</code>. Each delivery is signed <code>X-Fuwa-Signature: t=&lt;unix&gt;,v1=HMAC_SHA256(secret, t + "." + raw_body)</code>, retried up to 5 times with backoff. Verify against the exact raw body, reject stale timestamps, and return 2xx fast; do heavy work after responding. Polling <code>GET /verifications/{id}</code> remains the fallback.</p>
        @foreach($webhookSamples as $lang => $code)
            <div class="dd-sample" data-sample-lang="{{ $lang }}">
                <h6>{{ ucfirst($lang) }} verification</h6>
                <pre class="dd-code">{{ $code }}</pre>
            </div>
        @endforeach
        <pre class="dd-code">{
  "event": "clearance.completed",
  "data": { "id": "vrf_9f81a2b3c4d5e6f708192a3b4c5d6e7f", "reference_id": "CLR-9F81A2B3C4D5E6F7", "status": "successful", "new_tracking_id": "9876543210987654" }
}</pre>
    </section>

    <section id="reconciliation" class="dd-card">
        <h3>Reconciliation</h3>
        <ul>
            <li>Every billable response states <code>amount_charged_kobo</code> and <code>balance_after_kobo</code>. Store both with your own order reference.</li>
            <li><code>GET /charges</code> is the ledger of record: debits, refunds and balance after each, cursor paginated with <code>limit</code>, <code>starting_after</code>, <code>has_more</code>.</li>
            <li><code>GET /verifications</code> lists results; <code>GET /request-logs</code> shows status, latency and correlation id per call.</li>
            <li><code>GET /me</code> returns live <code>balance_kobo</code>. Alert yourself before it reaches your minimum.</li>
        </ul>
        <p>{{ $docs['best_practices'] }}</p>
    </section>

    <section id="changelog" class="dd-card">
        <h3>Changelog and versioning</h3>
        <p>The API is versioned in the URL (<code>/api/v1</code>). Breaking changes get a new version; removals inside v1 carry at least 90 days sunset notice here and in response headers.</p>
        @foreach($changelog as $release)
            <h5>v{{ $release['version'] }} <span class="dd-muted">{{ $release['date'] }}</span></h5>
            <ul>@foreach($release['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>
        @endforeach
    </section>

    <section id="support" class="dd-card">
        <h3>Support</h3>
        <p>{{ $docs['support'] }} Include the <code>request_id</code> or correlation id from the failing call and your key prefix, never the full key.</p>
    </section>
</div>
@endsection

@push('styles')
<style>
.dd{--navy:#0D1B34;--teal:#2DC4AF;--gold:#E8B74C;--ink:#0D1B34;--muted:#4A5467;--card:#fff;--line:#E2E4E7;max-width:980px;margin:0 auto;color:var(--ink)}
html.theme-dark .dd,[data-theme="dark"] .dd{--ink:#fff;--muted:rgba(255,255,255,.65);--card:rgba(255,255,255,.03);--line:rgba(255,255,255,.12)}
.dd-hero{background:linear-gradient(135deg,#0D1B34,#123058);color:#fff;border-radius:20px;padding:28px 22px;margin-bottom:16px}
.dd-hero h2{font-weight:800;margin:10px 0 8px;font-size:clamp(24px,5vw,36px)}
.dd-hero p{color:rgba(255,255,255,.75);max-width:640px}
.dd-hero-badge{display:inline-block;background:rgba(45,196,175,.18);color:var(--teal);border:1px solid rgba(45,196,175,.4);padding:4px 12px;border-radius:999px;font-size:12px;font-weight:700}
.dd-base{display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.14);border-radius:12px;padding:10px 12px;margin:16px 0}
.dd-base span{color:var(--gold);font-size:12px;font-weight:700;text-transform:uppercase}
.dd-base code{color:#fff;word-break:break-all}
.dd-copy{background:var(--teal);color:#0D1B34;border:0;border-radius:999px;padding:5px 14px;font-weight:700}
.dd-hero-actions{display:flex;flex-wrap:wrap;gap:8px}
.dd-btn{border-radius:999px;padding:9px 18px;font-weight:700;text-decoration:none}
.dd-btn-gold{background:var(--gold);color:#0D1B34}
.dd-btn-ghost{border:1px solid rgba(255,255,255,.35);color:#fff}
.dd-chips{display:flex;gap:8px;overflow-x:auto;padding:4px 2px 12px;scrollbar-width:none}
.dd-chips a{white-space:nowrap;border:1px solid var(--line);color:var(--ink);border-radius:999px;padding:7px 14px;text-decoration:none;font-size:13px;font-weight:600;background:var(--card)}
.dd-langbar{position:sticky;top:76px;z-index:5;display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:10px 12px;margin-bottom:16px}
.dd-langbar span{font-size:12px;font-weight:700;text-transform:uppercase;color:var(--muted)}
.dd-lang{border:1px solid var(--line);background:transparent;color:var(--ink);border-radius:999px;padding:6px 16px;font-weight:700}
.dd-lang.active{background:var(--teal);border-color:var(--teal);color:#0D1B34}
.dd-card{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:22px;margin-bottom:16px}
.dd-card h3{font-weight:800;margin-bottom:12px}
.dd-card p,.dd-card li{color:var(--muted);line-height:1.65}
.dd-card code{color:var(--teal);font-weight:600}
.dd-steps li{margin-bottom:8px}
.dd-code{background:#0D1B34;color:#E8F6F3;border-radius:12px;padding:14px;font-size:12.5px;line-height:1.55;overflow-x:auto;white-space:pre}
.dd-code-error{border-left:4px solid var(--gold)}
.dd-table-wrap{overflow-x:auto}
.dd-table{width:100%;border-collapse:collapse;font-size:14px}
.dd-table th,.dd-table td{padding:9px 10px;border-bottom:1px solid var(--line);text-align:left;color:var(--muted);vertical-align:top}
.dd-table th{color:var(--ink)}
.dd-right{text-align:right!important}
.dd-badge{background:var(--gold);color:#0D1B34;border-radius:999px;padding:3px 12px;font-size:12px;vertical-align:middle}
.dd-section-title{font-weight:800;margin:26px 0 6px}
.dd-muted{color:var(--muted)}
.dd-group{color:var(--teal);font-weight:800;margin:22px 0 12px}
.dd-ep-head{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:10px}
.dd-method{font-weight:800;font-size:12px;padding:4px 12px;border-radius:999px;color:#0D1B34}
.dd-get{background:var(--teal)}.dd-post{background:var(--gold)}.dd-delete{background:#fff;border:1px solid var(--line)}
.dd-path{font-size:15px;font-weight:700;color:var(--ink)!important;word-break:break-all}
.dd-price{margin-left:auto;font-weight:800;color:var(--teal)}
.dd-endpoint h5{font-weight:800}
.dd-note{border-left:4px solid var(--gold);padding-left:12px}
.dd-io{display:grid;grid-template-columns:1fr;gap:14px;margin-top:14px}
@media(min-width:820px){.dd-io{grid-template-columns:1fr 1fr}}
.dd-io h6,.dd-sample h6{font-weight:700;color:var(--ink)}
.dd-sample{display:none}
.dd-sample.show{display:block}
@media(max-width:480px){.dd-card{padding:16px}.dd-hero{padding:22px 16px}.dd-langbar{top:64px}.dd-price{margin-left:0}}
</style>
@endpush

@push('scripts')
<script>
(function () {
    function setLang(lang) {
        document.querySelectorAll('.dd-lang').forEach(b => b.classList.toggle('active', b.dataset.lang === lang));
        document.querySelectorAll('[data-sample-lang]').forEach(el => {
            const show = el.dataset.sampleLang === lang || (lang === 'curl' && el.dataset.sampleLang === 'php' && el.closest('#webhooks'));
            el.classList.toggle('show', show);
        });
    }
    document.querySelectorAll('.dd-lang').forEach(b => b.addEventListener('click', () => setLang(b.dataset.lang)));
    setLang('curl');
    document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(b.dataset.copy); b.textContent = 'Copied'; } catch (e) { b.textContent = 'Copy failed'; }
        setTimeout(() => b.textContent = 'Copy', 1400);
    }));
})();
</script>
@endpush

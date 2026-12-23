@extends('layouts.nexus')

@section('title', 'Developer API | ' . config('app.name'))

@section('content')
<div class="container py-4">
    @php
        $apiStatus = $user->api_access_status ?: 'none';
        $statusBadge = match($apiStatus) {
            'approved' => ['bg-success', 'Approved'],
            'pending' => ['bg-warning text-dark', 'Pending Review'],
            'rejected' => ['bg-danger', 'Rejected'],
            default => ['bg-secondary', 'Not Applied'],
        };
        $cardStyle = 'background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08) !important;';
    @endphp

    <div class="mb-3">
        <a href="{{ route('agent.dashboard') }}" class="text-white-50 text-decoration-none small"><i class="fa-solid fa-arrow-left me-1"></i>Back to Agency Dashboard</a>
    </div>

    @if(session('success'))
        <div class="alert alert-success border-0 rounded-4 p-3 mb-4">{{ session('success') }}</div>
    @endif
    @if(session('info'))
        <div class="alert alert-info border-0 rounded-4 p-3 mb-4">{{ session('info') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger border-0 rounded-4 p-3 mb-4">{{ $errors->first() }}</div>
    @endif

    <!-- Header -->
    <div class="card border-0 rounded-4 p-4 mb-4" style="background: #ffffff; border: 1px solid rgba(59, 130, 246, 0.3) !important;">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-circle p-3 text-center" style="background: rgba(59, 130, 246, 0.2); width: 56px; height: 56px; display: flex; align-items: center; justify-content: center;">
                    <i class="fa-solid fa-code text-primary fa-xl"></i>
                </div>
                <div>
                    <h3 class="text-white fw-bold mb-1">Developer API</h3>
                    <p class="text-white-50 small mb-0">Plug Fuwa verification and VTU services into your own app or website. Calls are billed from your Fuwa wallet.</p>
                </div>
            </div>
            <span class="badge {{ $statusBadge[0] }} px-3 py-2 rounded-pill fs-6"><i class="fa-solid fa-key me-1"></i>API Access: {{ $statusBadge[1] }}</span>
        </div>
    </div>

    @if($apiStatus !== 'approved')
        <div class="card border-0 rounded-4 p-4 mb-4" style="{{ $cardStyle }}">
            @if($apiStatus === 'pending')
                <h5 class="text-white fw-bold mb-2"><i class="fa-solid fa-hourglass-half text-warning me-2"></i>Application under review</h5>
                <p class="text-white-50 mb-0">Your developer API application has been submitted and is waiting for review. Once it is approved, you will be able to generate API keys here. You will keep your current access status on your dashboard.</p>
            @else
                <h5 class="text-white fw-bold mb-2"><i class="fa-solid fa-file-signature text-primary me-2"></i>Apply for API access</h5>
                <p class="text-white-50">Tell us what you are building. Approved agents can generate API keys and call the verification and VTU endpoints, billed from their wallet balance.</p>
                <form method="POST" action="{{ route('agent.developer.apply') }}">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label text-white-50 small">Website or app link <span class="text-danger">*</span></label>
                            <input type="text" name="website" class="form-control" placeholder="https://yourapp.com" value="{{ old('website', $user->api_application_details['website'] ?? '') }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-white-50 small">Company or business name</label>
                            <input type="text" name="company_name" class="form-control" placeholder="Your business name" value="{{ old('company_name', $user->api_application_details['company_name'] ?? '') }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-white-50 small">Estimated monthly volume</label>
                            <input type="text" name="estimated_monthly_volume" class="form-control" placeholder="e.g. 500 verifications" value="{{ old('estimated_monthly_volume', $user->api_application_details['estimated_monthly_volume'] ?? '') }}">
                        </div>
                        <div class="col-12">
                            <label class="form-label text-white-50 small">What will you use the API for? <span class="text-danger">*</span></label>
                            <textarea name="intended_use" class="form-control" rows="3" placeholder="Describe your app and the services you plan to call" required>{{ old('intended_use', $user->api_application_details['intended_use'] ?? '') }}</textarea>
                        </div>
                    </div>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" name="accept_dpa_terms" value="1" id="acceptDpaTerms" required>
                        <label class="form-check-label text-white-50 small" for="acceptDpaTerms">I accept the Developer Terms and Data Processing Agreement (version {{ \App\Services\DeveloperApi\DeveloperApiGuard::DPA_VERSION }}). I will only verify people who have given me their consent and state a statutory reason on every call.</label>
                    </div>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 py-2 fw-bold mt-3"><i class="fa-solid fa-paper-plane me-2"></i>Submit Application</button>
                </form>
            @endif
        </div>
    @else
        <!-- Base URL and wallet -->
        <div class="row g-3 mb-4">
            <div class="col-lg-7">
                <div class="card border-0 rounded-4 p-4 h-100" style="{{ $cardStyle }}">
                    <h5 class="text-white fw-bold mb-3"><i class="fa-solid fa-link text-primary me-2"></i>Base URL</h5>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <code class="p-2 rounded-3 text-white flex-grow-1" style="background: rgba(0,0,0,0.3);">{{ $baseUrl }}</code>
                        <button type="button" class="btn btn-outline-light rounded-pill px-3" onclick="copyText('{{ $baseUrl }}', this)"><i class="fa-solid fa-copy me-1"></i>Copy</button>
                    </div>
                    <p class="text-white-50 small mt-3 mb-0">Send your key on every request as a Bearer token: <code class="text-white">Authorization: Bearer <redacted></code></p>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card border-0 rounded-4 p-4 h-100" style="{{ $cardStyle }}">
                    <h5 class="text-white fw-bold mb-3"><i class="fa-solid fa-wallet text-success me-2"></i>API Wallet</h5>
                    <div class="d-flex justify-content-between text-white-50 small"><span>Wallet balance</span><span class="text-white fw-bold">₦{{ number_format($walletBalance, 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small mt-1"><span>Minimum for live calls</span><span class="text-white fw-bold">₦{{ number_format($minBalance, 2) }}</span></div>
                    @if($walletBalance < $minBalance)
                        <p class="text-warning small mt-3 mb-0"><i class="fa-solid fa-triangle-exclamation me-1"></i>Your balance is below the minimum for live billable calls. Fund your wallet to run live requests, or test free in the sandbox.</p>
                    @else
                        <p class="text-success small mt-3 mb-0"><i class="fa-solid fa-circle-check me-1"></i>Your wallet can run live API calls.</p>
                    @endif
                </div>
            </div>
        </div>

        <!-- API keys -->
        <div class="card border-0 rounded-4 p-4 mb-4" style="{{ $cardStyle }}">
            <h5 class="text-white fw-bold mb-3"><i class="fa-solid fa-key text-warning me-2"></i>Your API Keys</h5>
            <form id="createKeyForm" class="d-flex align-items-center gap-2 flex-wrap mb-3">
                <input type="text" id="keyName" class="form-control" style="max-width: 320px;" placeholder="Key name (e.g. My shop app)" maxlength="120">
                <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold"><i class="fa-solid fa-plus me-1"></i>Generate New Key</button>
            </form>
            <div id="newKeyBox" class="alert border-0 rounded-3 p-3 mb-3 d-none" style="background: rgba(34, 197, 94, 0.15); color: #bbf7d0;">
                <div class="fw-bold mb-1">Copy your new key now. It will not be shown again. Refresh the page when you are done to see it in your key list.</div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <code id="newKeyValue" class="p-2 rounded-3 text-white flex-grow-1" style="background: rgba(0,0,0,0.3); word-break: break-all;"></code>
                    <button type="button" class="btn btn-success btn-sm rounded-pill px-3" onclick="copyText(document.getElementById('newKeyValue').textContent, this)"><i class="fa-solid fa-copy me-1"></i>Copy</button>
                </div>
            </div>
            <div id="keyError" class="alert alert-danger border-0 rounded-3 p-3 mb-3 d-none"></div>

            @if($tokens->isEmpty())
                <p class="text-white-50 mb-0">You have not generated any API keys yet.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-dark table-borderless align-middle mb-0" style="background: transparent;">
                        <thead>
                            <tr class="text-white-50 small">
                                <th>Name</th>
                                <th>Key</th>
                                <th>Created</th>
                                <th>Last Used</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($tokens as $token)
                                @php
                                    $isRevoked = (bool) $token->revoked_at;
                                    $isExpired = $token->expires_at && $token->expires_at->isPast();
                                @endphp
                                <tr>
                                    <td class="text-white">{{ $token->name }}</td>
                                    <td><code class="text-white-50">nx_••••{{ $token->last_four }}</code></td>
                                    <td class="text-white-50 small">{{ $token->created_at?->format('d M Y, H:i') }}</td>
                                    <td class="text-white-50 small">{{ $token->last_used_at ? $token->last_used_at->diffForHumans() : 'Never' }}</td>
                                    <td>
                                        @if($isRevoked)
                                            <span class="badge bg-danger rounded-pill">Revoked</span>
                                        @elseif($isExpired)
                                            <span class="badge bg-secondary rounded-pill">Expired</span>
                                        @else
                                            <span class="badge bg-success rounded-pill">Active</span>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        @unless($isRevoked)
                                            <button type="button" class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick="revokeKey({{ $token->id }}, this)">Revoke</button>
                                        @endunless
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <!-- Endpoints and pricing -->
        <div class="row g-3 mb-4">
            <div class="col-lg-7">
                <div class="card border-0 rounded-4 p-4 h-100" style="{{ $cardStyle }}">
                    <h5 class="text-white fw-bold mb-3"><i class="fa-solid fa-list text-primary me-2"></i>Available Endpoints</h5>
                    @foreach($endpoints as $group => $items)
                        <div class="text-white-50 small text-uppercase fw-bold mt-3 mb-2">{{ $group }}</div>
                        @foreach($items as $endpoint)
                            <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                                <span class="badge {{ strtoupper($endpoint->method) === 'GET' ? 'bg-info text-dark' : 'bg-warning text-dark' }} rounded-pill" style="min-width: 52px;">{{ strtoupper($endpoint->method) }}</span>
                                <code class="text-white small">/{{ $endpoint->path_pattern }}</code>
                                <span class="text-white-50 small">{{ $endpoint->name }}</span>
                            </div>
                        @endforeach
                    @endforeach
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card border-0 rounded-4 p-4 h-100" style="{{ $cardStyle }}">
                    <h5 class="text-white fw-bold mb-3"><i class="fa-solid fa-tags text-success me-2"></i>Your API Prices</h5>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>NIN Verification</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_nin_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>NIN Validation</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_nin_validation_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>IPE Clearance</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_ipe_clearance_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>BVN Basic</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_bvn_basic_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>BVN Premium</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_bvn_premium_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>CAC Verification</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_cac_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>Driver's Licence</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_drivers_license_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>TIN Verification</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_tin_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>Voter's Card</span><span class="text-white fw-bold">₦{{ number_format($developerPricing['developer_api_voters_card_price'], 2) }}</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>VTU Airtime Discount</span><span class="text-white fw-bold">{{ number_format($developerPricing['developer_api_vtu_airtime_discount'], 1) }}%</span></div>
                    <div class="d-flex justify-content-between text-white-50 small py-1"><span>VTU Data Discount</span><span class="text-white fw-bold">{{ number_format($developerPricing['developer_api_vtu_data_discount'], 1) }}%</span></div>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <a href="{{ route('developer.docs') }}" class="btn btn-outline-light rounded-pill px-3 py-2"><i class="fa-solid fa-book me-1"></i>Documentation</a>
                        <a href="{{ route('developer.sandbox') }}" class="btn btn-outline-light rounded-pill px-3 py-2"><i class="fa-solid fa-flask me-1"></i>Sandbox</a>
                        <a href="{{ route('developer.postman.v1') }}" class="btn btn-outline-light rounded-pill px-3 py-2"><i class="fa-solid fa-download me-1"></i>Postman</a>
                        <a href="{{ route('developer.openapi.v1') }}" class="btn btn-outline-light rounded-pill px-3 py-2"><i class="fa-solid fa-file-code me-1"></i>OpenAPI</a>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
    const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

    function copyText(text, btn) {
        const done = () => {
            if (!btn) return;
            const original = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-check me-1"></i>Copied';
            setTimeout(() => { btn.innerHTML = original; }, 1600);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(done);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
            done();
        }
    }

    const createForm = document.getElementById('createKeyForm');
    if (createForm) {
        createForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const errorBox = document.getElementById('keyError');
            errorBox.classList.add('d-none');
            try {
                const res = await fetch('{{ route('agent.developer.tokens.create') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ name: document.getElementById('keyName').value || null })
                });
                const data = await res.json();
                if (!res.ok || !data.status) {
                    throw new Error(data.message || 'Unable to create the key.');
                }
                document.getElementById('newKeyValue').textContent = data.token;
                document.getElementById('newKeyBox').classList.remove('d-none');
            } catch (err) {
                errorBox.textContent = err.message;
                errorBox.classList.remove('d-none');
            }
        });
    }

    async function revokeKey(id, btn) {
        if (!confirm('Revoke this API key? Apps using it will stop working immediately.')) return;
        btn.disabled = true;
        try {
            const res = await fetch('/agent/developer/tokens/' + id + '/revoke', {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
            });
            const data = await res.json();
            if (!res.ok || !data.status) throw new Error(data.message || 'Unable to revoke the key.');
            window.location.reload();
        } catch (err) {
            alert(err.message);
            btn.disabled = false;
        }
    }
</script>
@endpush

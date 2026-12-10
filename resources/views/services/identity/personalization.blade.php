@extends('layouts.nexus')

@section('title', 'Personalization Services | ' . config('app.name'))

@section('content')
@include('services.identity._desk_styles')
<div class="service-page desk">
    <header class="desk-head">
        <p class="desk-kicker">NIN services</p>
        <h1>Personalization</h1>
        <p class="desk-lede">Send a tracking ID for personalization. The tracking ID stays the same. When it completes, you get the printable NIN slip here.</p>
        <dl class="desk-facts">
            <div class="desk-fact"><dt>Fee</dt><dd>₦{{ number_format($price ?? 100, 2) }}</dd></div>
            <div class="desk-fact"><dt>You need</dt><dd>NIMC tracking ID</dd></div>
            <div class="desk-fact"><dt>You get</dt><dd>Printable NIN slip</dd></div>
            <div class="desk-fact"><dt>Tracking ID</dt><dd>Stays the same</dd></div>
        </dl>
    </header>

    <div class="row">
        <div class="col-lg-12">
            <div class="tab-strip mb-4">
                <button class="s-tab active" onclick="switchMainPanel('verify', this)">New request</button>
                <button class="s-tab" onclick="switchMainPanel('vault', this)">History ({{ $history->count() }})</button>
            </div>

            <div id="panel-verify" class="main-panel active">
                <div id="searchPanel">
                    <h2 class="h5 fw-bold">Submit a tracking ID</h2>
                    <p class="desk-note">Enter it exactly as printed on the enrolment slip.</p>

                    <form id="personalizationForm" action="{{ route('services.personalization.verify') }}" method="POST">
                        @csrf
                        <div class="row">
                            <div class="col-md-6 mb-4">
                                <label for="tracking_id" class="form-label">NIMC Tracking ID</label>
                                <div class="input-wrap">
                                    <i class="fa-solid fa-hashtag"></i>
                                    <input type="text" id="tracking_id" name="tracking_id" class="form-control" value="{{ request('tracking_id') ?? request('number') }}" placeholder="ABC12345XYZ" autocomplete="off" required>
                                </div>
                            </div>
                            <div class="col-md-6 mb-4">
                                <label for="network_band" class="form-label">Route</label>
                                <div class="input-wrap">
                                    <i class="fa-solid fa-server"></i>
                                    <select id="network_band" name="network_band" class="form-control">
                                        <option value="auto" selected>Automatic (recommended)</option>
                                        <option value="band_1">Band 1</option>
                                        <option value="band_2">Band 2</option>
                                    </select>
                                </div>
                                <small class="desk-note d-block mt-1">Automatic tries another route if the first one does not respond.</small>
                            </div>
                            <div class="col-12">
                                <div class="desk-fee">
                                    <span class="amount">₦{{ number_format($price ?? 100, 2) }}</span>
                                    <span class="hint">Charged from your wallet when you submit. Refunded if it fails.</span>
                                    <button type="submit" class="btn btn-primary px-4 ms-auto" id="submit-btn">Submit for personalization</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Result Area -->
            <div class="col-lg-12" id="resultArea" style="display: none;">
                <div>
                    <div id="resultContent">
                        <!-- Dynamic Result & Printable NIN Slip rendered here -->
                    </div>
                </div>
            </div>

            <!-- Vault Panel -->
            <div id="panel-vault" class="main-panel col-lg-12" style="display: none;">
                <div>
                    <h2 class="h5 fw-bold">Your requests</h2>
                    <p class="desk-note">Completed requests keep their slip here.</p>
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>Tracking ID</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($history as $res)
                                    @php
                                        $isSucc = $res->isSuccessful();
                                        $isPend = $res->isPendingLike();
                                        $rd = is_array($res->response_data) ? $res->response_data : [];
                                        $ud = is_array($rd['user_data'] ?? null) ? $rd['user_data'] : [];
                                        $safeKeys = ['nin','firstname','first_name','lastname','last_name','surname','middlename','middle_name','birthdate','dob','gender','sex','photo','image','telephoneno','phone'];
                                        $safeResult = array_intersect_key($rd, array_flip($safeKeys));
                                        $safeResult['user_data'] = array_intersect_key($ud, array_flip($safeKeys));
                                    @endphp
                                    <tr>
                                        <td><code>{{ $res->reference_id }}</code></td>
                                        <td><strong>{{ $res->identifier }}</strong></td>
                                        <td>
                                            @if($isSucc)
                                                <span class="badge badge-success">Completed</span>
                                            @elseif($isPend)
                                                <span class="badge badge-warning">Processing</span>
                                            @else
                                                <span class="badge badge-danger">Failed</span>
                                            @endif
                                        </td>
                                        <td>{{ $res->created_at->format('M d, Y H:i') }}</td>
                                        <td class="text-end">
                                            <div class="d-flex flex-wrap gap-1 justify-content-end">
                                                <button class="btn btn-sm btn-outline-primary" onclick='viewResult(@json($safeResult), "{{ $res->reference_id }}", "{{ $res->identifier }}", "{{ $res->created_at->format('M d, Y H:i') }}", "{{ route('services.personalization.report', $res->id) }}", {{ $res->id }}, "{{ $res->canonical() ?? $res->status }}")'>
                                                    View
                                                </button>
                                                @if($isPend)
                                                    <button class="btn btn-sm btn-outline-primary" onclick='checkVaultItemStatus({{ $res->id }}, "{{ $res->identifier }}", this)' title="Check live status">
                                                        Check status
                                                    </button>
                                                @endif
                                                <a href="{{ route('services.personalization.report', $res->id) }}" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">Report</a>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="py-4">Nothing submitted yet. Your requests will appear here.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>.main-panel{display:none}.main-panel.active{display:block}.tab-strip{display:flex}
    /* Printable Slip Styling inside Nexus Dark Theme */
    .slip-box {
        background: #ffffff;
        color: #0f172a;
        border: 2px solid #008751;
        border-radius: 14px;
        padding: 22px;
        box-shadow: 0 10px 30px rgba(0, 135, 81, 0.15);
    }
    .slip-box-header {
        text-align: center;
        border-bottom: 2px solid #008751;
        padding-bottom: 12px;
        margin-bottom: 18px;
    }
    .slip-box-country {
        font-size: 14px;
        font-weight: 800;
        color: #008751;
        letter-spacing: 0.05em;
    }
    .slip-box-sub {
        font-size: 11px;
        font-weight: 700;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.06em;
    }
    .slip-photo-box {
        width: 100px;
        height: 120px;
        border-radius: 6px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .slip-nin-strip {
        background: #ecfdf5;
        border: 1px solid #a7f3d0;
        border-radius: 8px;
        padding: 10px 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-top: 10px;
    }
    .slip-nin-digits {
        font-family: 'JetBrains Mono', monospace;
        font-size: 22px;
        font-weight: 800;
        letter-spacing: 2px;
        color: #047857;
    }

</style>
@endpush

@push('scripts')
<script>
    let activePollInterval = null;

    function switchMainPanel(panel, btn) {
        $('.main-panel').hide().removeClass('active');
        $('#panel-' + panel).show().addClass('active');
        $('.s-tab').removeClass('active');
        $(btn).addClass('active');
    }

    function copyText(text, msg = 'Copied to clipboard!') {
        if (!text) return;
        navigator.clipboard.writeText(text.trim()).then(function() {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: msg,
                showConfirmButton: false,
                timer: 2000,
                background: '#0d1b34',
                color: '#fff'
            });
        });
    }

    function resetPersonalization() {
        if (activePollInterval) clearInterval(activePollInterval);
        $('#resultArea').hide();
        $('#searchPanel').fadeIn();
        $('#tracking_id').val('').focus();
    }

    function checkVaultItemStatus(resId, trackingId, btnEl) {
        let original = $(btnEl).html();
        $(btnEl).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i>');

        $.ajax({
            url: "{{ route('services.personalization.verify') }}",
            method: 'POST',
            data: {
                _token: "{{ csrf_token() }}",
                mode: 'status',
                tracking_id: trackingId,
                result_id: resId
            },
            success: function(resp) {
                $(btnEl).prop('disabled', false).html(original);
                if (resp.status) {
                    if (resp.is_completed || resp.request_status === 'completed') {
                        Swal.fire({
                            title: 'Personalization completed',
                            text: 'Your identity record and NIN slip are now ready.',
                            icon: 'success',
                            confirmButtonText: 'View Slip',
                            confirmButtonColor: '#0d1b34',
                            background: '#0d1b34',
                            color: '#fff'
                        }).then(() => {
                            viewResult(resp.data, resp.reference_id, resp.tracking_id, 'Just now', resp.report_url, resp.result_id, 'successful');
                        });
                    } else if (resp.is_pending) {
                        Swal.fire({
                            title: 'Still processing',
                            text: 'Your request was accepted and is still being processed.',
                            icon: 'info',
                            background: '#0d1b34',
                            color: '#fff'
                        });
                    } else {
                        Swal.fire({
                            title: 'Status Update',
                            text: resp.message || 'Processing status checked.',
                            icon: 'info',
                            background: '#0d1b34',
                            color: '#fff'
                        });
                    }
                } else {
                    Swal.fire({ title: 'Check Failed', text: resp.message, icon: 'error', background: '#0d1b34', color: '#fff' });
                }
            },
            error: function() {
                $(btnEl).prop('disabled', false).html(original);
                Swal.fire({ title: 'Error', text: 'Gateway timeout while checking status.', icon: 'error', background: '#0d1b34', color: '#fff' });
            }
        });
    }

    function viewResult(data, refId = null, trackingId = null, dateStr = null, reportUrl = null, resultId = null, rawStatus = null) {
        if (activePollInterval) clearInterval(activePollInterval);

        let tid = trackingId || (data && (data.tracking_id || data.number)) || $('#tracking_id').val() || 'N/A';
        let ref = refId || (data && data.reference_id) || 'CONFIRMED';
        let resId = resultId || (data && data.result_id) || null;
        let repUrl = reportUrl || (resId ? `{{ url('/services/personalization/report') }}/${resId}` : null);
        let dateDisplay = dateStr || 'Just now';

        let statusStr = (rawStatus || (data && (data.request_status || data.status)) || 'pending').toLowerCase();
        let isSuccess = ['successful', 'success', 'cleared', 'active', 'completed'].includes(statusStr);
        let isPending = ['pending', 'waiting_for_review', 'processing', 'in_progress', 'accepted', 'submitted'].includes(statusStr);

        // Check nested candidates
        let userData = (data && typeof data === 'object') ? (data.user_data || (data.data && data.data.user_data) || data.data || data) : {};
        if (typeof userData !== 'object' || userData === null) userData = {};

        let nin = data?.nin || userData?.nin || (data?.data && data?.data?.nin) || null;
        let firstname = userData?.firstname || userData?.first_name || data?.firstname || '';
        let lastname = userData?.lastname || userData?.last_name || userData?.surname || data?.lastname || '';
        let middlename = userData?.middlename || userData?.middle_name || data?.middlename || '';
        let dob = userData?.birthdate || userData?.dob || data?.dob || 'N/A';
        let gender = userData?.gender || userData?.sex || data?.gender || 'N/A';
        let photo = userData?.photo || userData?.image || data?.photo || null;

        // An echoed NIN never completes a pending or failed
        // request. Only the server status decides.

        let formattedNin = nin ? String(nin).replace(/\D+/g, '') : '';
        if (formattedNin.length === 11) {
            formattedNin = formattedNin.substring(0, 4) + ' ' + formattedNin.substring(4, 7) + ' ' + formattedNin.substring(7);
        } else {
            formattedNin = nin || 'Generating...';
        }

        let regularSlipUrl = resId ? `{{ url('/services/nin/slip') }}/${resId}/regular_slip?print=1` : null;
        let premiumSlipUrl = resId ? `{{ url('/services/nin/slip') }}/${resId}/premium_slip?print=1` : null;
        let downloadSlipUrl = resId ? `{{ url('/services/nin/slip') }}/${resId}/regular_slip?download=1` : null;

        let html = '';

        if (isPending) {
            // Live Polling / Pending Card
            html = `
                <div class="desk-result">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 pb-3 border-bottom border-white-10">
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge badge-warning">Processing</span>
                            <span class="desk-note mb-0">${dateDisplay}</span>
                        </div>
                        <code class="font-monospace">${ref}</code>
                    </div>

                    <div class="py-3">
                        <h3 class="mb-2">Submitted. Waiting for the outcome</h3>
                        <p class="desk-note" id="pollStatusMsg">
                            Your tracking ID <strong>${tid}</strong> has been submitted. Your printable NIN slip will appear here when it completes. This page checks on its own.
                        </p>
                        <div class="d-flex gap-2 flex-wrap">
                            <button type="button" class="btn btn-primary px-4" id="manualPollBtn" onclick="pollStatusNow('${tid}', '${ref}', ${resId})">
                                Check status now
                            </button>
                            <button type="button" class="btn btn-outline-primary px-3" onclick="resetPersonalization()">Submit another</button>
                        </div>
                    </div>
                </div>
            `;

            // Start auto-poll every 5 seconds
            activePollInterval = setInterval(() => {
                pollStatusNow(tid, ref, resId);
            }, 5000);

        } else if (!isSuccess) {
            html = `
                <div class="desk-result">
                    <span class="badge badge-danger">Failed</span>
                    <h3 class="mt-2 mb-2">This request could not be completed</h3>
                    <p class="desk-note">No printable NIN slip was returned for <strong>${tid}</strong>. Check the tracking ID and submit again, or contact support with reference <code>${ref}</code>.</p>
                    <button type="button" class="btn btn-outline-primary px-3" onclick="resetPersonalization()">Submit another</button>
                </div>
            `;
        } else {
            // SUCCESSFUL / COMPLETED VIEW WITH PRINTABLE NIN SLIP
            html = `
                <div class="desk-result">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 pb-3 border-bottom border-white-10">
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge badge-success">Completed</span>
                            <span class="desk-note mb-0">${dateDisplay}</span>
                        </div>
                        <code class="font-monospace">${ref}</code>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                        <p class="mb-0">Your printable NIN slip is ready below.</p>
                        <div class="d-flex gap-2 flex-wrap">
                            ${regularSlipUrl ? `<a href="${regularSlipUrl}" target="_blank" rel="noopener" class="btn btn-success px-3">Print regular slip</a>` : ''}
                            ${premiumSlipUrl ? `<a href="${premiumSlipUrl}" target="_blank" rel="noopener" class="btn btn-primary px-3">Print premium slip</a>` : ''}
                        </div>
                    </div>

                    <!-- EMBEDDED PRINTABLE NIN SLIP (The actual result expected) -->
                    <div class="slip-box mb-4">
                        <div class="slip-box-header">
                            <div class="slip-box-country">FEDERAL REPUBLIC OF NIGERIA</div>
                            <div class="slip-box-sub">NATIONAL IDENTITY MANAGEMENT COMMISSION • REGULAR NIN SLIP</div>
                        </div>

                        <div class="row align-items-start g-3">
                            <div class="col-auto">
                                <div class="slip-photo-box">
                                    ${photo ? `<img alt="" src="${photo.startsWith('http') || photo.startsWith('data:') ? photo : 'data:image/jpeg;base64,' + photo}" style="width:100%;height:100%;object-fit:cover;">` : `<i class="fa-solid fa-user" style="font-size: 42px; color: #cbd5e1;"></i>`}
                                </div>
                            </div>
                            <div class="col">
                                <div class="row g-2">
                                    <div class="col-sm-6">
                                        <small class="text-muted d-block fw-bold text-uppercase" style="font-size: 10px;">Surname / Nom</small>
                                        <span class="fw-bold text-dark fs-6">${(lastname || 'N/A').toUpperCase()}</span>
                                    </div>
                                    <div class="col-sm-6">
                                        <small class="text-muted d-block fw-bold text-uppercase" style="font-size: 10px;">Given Names / Prénoms</small>
                                        <span class="fw-bold text-dark fs-6">${(`${firstname} ${middlename}`.trim() || 'N/A').toUpperCase()}</span>
                                    </div>
                                    <div class="col-sm-4 mt-2">
                                        <small class="text-muted d-block fw-bold text-uppercase" style="font-size: 10px;">Date of Birth</small>
                                        <span class="fw-bold text-dark">${dob.toUpperCase()}</span>
                                    </div>
                                    <div class="col-sm-4 mt-2">
                                        <small class="text-muted d-block fw-bold text-uppercase" style="font-size: 10px;">Sex / Sexe</small>
                                        <span class="fw-bold text-dark">${gender.toUpperCase().substring(0, 1)}</span>
                                    </div>
                                    <div class="col-sm-4 mt-2">
                                        <small class="text-muted d-block fw-bold text-uppercase" style="font-size: 10px;">Tracking ID</small>
                                        <span class="font-monospace fw-bold text-dark">${tid}</span>
                                    </div>
                                </div>

                                <div class="slip-nin-strip">
                                    <span class="fw-bold text-success" style="font-size: 12px; text-transform: uppercase;">
                                        <i class="fa-solid fa-fingerprint me-1"></i> National Identification Number (NIN)
                                    </span>
                                    <span class="slip-nin-digits">${formattedNin}</span>
                                </div>
                            </div>
                        </div>

                        <!-- 1-Click Print & Download Actions -->
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-3 pt-3 border-top border-light">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                ${regularSlipUrl ? `
                                    <a href="${regularSlipUrl}" target="_blank" rel="noopener" class="btn btn-success fw-bold px-3 py-2">
                                        <i class="fa-solid fa-print me-1"></i> Print Regular NIN Slip
                                    </a>
                                ` : ''}
                                ${premiumSlipUrl ? `
                                    <a href="${premiumSlipUrl}" target="_blank" rel="noopener" class="btn btn-primary fw-bold px-3 py-2">
                                        <i class="fa-solid fa-id-card me-1"></i> Print Premium Plastic ID
                                    </a>
                                ` : ''}
                                ${downloadSlipUrl ? `
                                    <a href="${downloadSlipUrl}" class="btn btn-dark fw-bold px-3 py-2">
                                        <i class="fa-solid fa-download me-1"></i> Download PDF Slip
                                    </a>
                                ` : ''}
                            </div>
                            <button type="button" class="btn btn-outline-secondary px-3 py-2" onclick="copyText('${formattedNin}', 'NIN copied!')">
                                <i class="fa-solid fa-copy me-1"></i> Copy NIN
                            </button>
                        </div>
                    </div>

                    <!-- Footer Actions: NO REDIRECT - stays on page -->
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 pt-3 border-top border-white-10">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            ${repUrl ? `
                                <a href="${repUrl}" target="_blank" rel="noopener" class="btn btn-outline-info fw-bold px-3 py-2">
                                    <i class="fa-solid fa-file-invoice me-1"></i> View Full Certificate
                                </a>
                            ` : ''}
                            <button type="button" class="btn btn-outline-light px-3 py-2" onclick="copyText('${tid}', 'Tracking ID copied!')">
                                <i class="fa-solid fa-copy me-1"></i> Copy Tracking ID
                            </button>
                        </div>
                        <button type="button" class="btn btn-outline-light px-3 py-2" onclick="resetPersonalization()">
                            <i class="fa-solid fa-plus me-1"></i> Personalize Another ID
                        </button>
                    </div>
                </div>
            `;
        }

        $('#searchPanel').hide();
        $('#panel-vault').hide();
        $('#resultContent').html(html);
        $('#resultArea').fadeIn();
    }

    function pollStatusNow(tid, ref, resId) {
        let btn = $('#manualPollBtn');
        if (btn.length) {
            btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Checking...');
        }

        $.ajax({
            url: "{{ route('services.personalization.verify') }}",
            method: 'POST',
            data: {
                _token: "{{ csrf_token() }}",
                mode: 'status',
                tracking_id: tid,
                result_id: resId
            },
            success: function(resp) {
                if (btn.length) {
                    btn.prop('disabled', false).html('Check status now');
                }

                if (resp.status) {
                    if (resp.is_completed || resp.request_status === 'completed') {
                        if (activePollInterval) clearInterval(activePollInterval);
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: 'Personalization Completed! Loading NIN Slip...',
                            showConfirmButton: false,
                            timer: 2500,
                            background: '#0d1b34',
                            color: '#fff'
                        });
                        viewResult(resp.data, resp.reference_id, resp.tracking_id, 'Just now', resp.report_url, resp.result_id, 'successful');
                    } else if (resp.is_failed || resp.request_status === 'failed') {
                        if (activePollInterval) clearInterval(activePollInterval);
                        $('#pollStatusMsg').html('<span class="text-danger">Personalization request failed on gateway: ' + (resp.message || 'Record not found.') + '</span>');
                    } else {
                        $('#pollStatusMsg').html(`Last checked: <strong>${new Date().toLocaleTimeString()}</strong>. Status is still processing...`);
                    }
                }
            },
            error: function() {
                if (btn.length) {
                    btn.prop('disabled', false).html('Check status now');
                }
            }
        });
    }

    $(document).ready(function() {
        $('#personalizationForm').on('submit', function(e) {
            e.preventDefault();
            let btn = $('#submit-btn');
            let originalHtml = btn.html();
            let submittedTid = $('#tracking_id').val().trim();

            Swal.fire({
                title: 'Confirm Personalization',
                text: 'A fee of ₦{{ number_format($price, 2) }} will be charged on submission. Continue?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#0d1b34',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Yes, Personalize ID',
                background: '#0d1b34',
                color: '#fff'
            }).then((result) => {
                if (result.isConfirmed) {
                    btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-2"></i> Submitting...');
                    
                    $.ajax({
                        url: $(this).attr('action'),
                        method: 'POST',
                        data: $(this).serialize(),
                        success: function(response) {
                            btn.prop('disabled', false).html(originalHtml);
                            if (response.status) {
                                let repUrl = response.report_url || (response.result_id ? `{{ url('/services/personalization/report') }}/${response.result_id}` : null);
                                let isDone = response.is_completed || response.request_status === 'completed';

                                // Render result on page (no redirect anywhere)
                                viewResult(
                                    response.data, 
                                    response.reference_id, 
                                    response.tracking_id || submittedTid, 
                                    'Just now', 
                                    repUrl, 
                                    response.result_id, 
                                    response.request_status
                                );

                                // Smooth scroll down to result area
                                $('html, body').animate({
                                    scrollTop: $("#resultArea").offset().top - 80
                                }, 300);

                                Swal.fire({
                                    toast: true,
                                    position: 'top-end',
                                    icon: isDone ? 'success' : 'info',
                                    title: response.message || (isDone ? 'Personalization Successful' : 'Ticket Accepted for Processing'),
                                    showConfirmButton: false,
                                    timer: 3000,
                                    background: '#0d1b34',
                                    color: '#fff'
                                });
                            } else {
                                Swal.fire({ title: 'Personalization Failed', text: response.message, icon: 'error', background: '#0d1b34', color: '#fff' });
                            }
                        },
                        error: function(xhr) {
                            btn.prop('disabled', false).html(originalHtml);
                            let msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Personalization service is currently busy.';
                            Swal.fire({ title: 'Error', text: msg, icon: 'error', background: '#0d1b34', color: '#fff' });
                        }
                    });
                }
            });
        });
    });
</script>
@endpush

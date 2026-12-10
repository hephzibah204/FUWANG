@extends('layouts.nexus')

@section('title', 'IPE Clearance | ' . config('app.name'))

@section('content')
@include('services.identity._desk_styles')
<div class="service-page desk">
    <header class="desk-head">
        <p class="desk-kicker">NIN services</p>
        <h1>IPE clearance</h1>
        <p class="desk-lede">For records stuck on an in-processing error. Send the tracking ID from your enrolment slip and we submit it for clearance. You do not need the NIN itself. When clearance completes, you get a new tracking ID.</p>
        <dl class="desk-facts">
            <div class="desk-fact"><dt>Fee</dt><dd>₦{{ number_format($price ?? 700, 2) }}</dd></div>
            <div class="desk-fact"><dt>You need</dt><dd>NIMC tracking ID</dd></div>
            <div class="desk-fact"><dt>You get</dt><dd>A new tracking ID</dd></div>
            <div class="desk-fact"><dt>Timing</dt><dd>{{ ($ipeMode ?? 'manual') !== 'manual' ? 'Depends on the record' : 'Manual review' }}</dd></div>
        </dl>
    </header>

    @if(session('status') || session('success'))
        <div class="alert alert-success mb-4">
            <div>{{ session('status') ?? session('success') }}</div>
        </div>
    @endif

    @if(session('error'))
        <div class="alert alert-danger mb-4">
            <div>{{ session('error') }}</div>
        </div>
    @endif

    <!-- Main Panel Card with Tabs -->
    <section id="mainCard">
        <!-- Tab Navigation -->
        <ul class="nav nav-pills mb-4" id="clearanceTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="submit-tab" data-bs-toggle="pill" data-bs-target="#submitPane" type="button" role="tab" onclick="switchTab('submit')">
                    New clearance
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="track-tab" data-bs-toggle="pill" data-bs-target="#trackPane" type="button" role="tab" onclick="switchTab('track')">
                    Check status
                </button>
            </li>
        </ul>

        <!-- Submit Tab Pane -->
        <div id="submitPane">
            <h2 class="h5 fw-bold">Submit a tracking ID</h2>
            <p class="desk-note">Pick the error shown on the record, then enter the tracking ID exactly as printed on the enrolment slip, for example <code>BTX947E60001020</code>.</p>

            <form id="clearanceForm" action="{{ route('services.clearance.verify') }}" method="POST">
                @csrf
                <input type="hidden" name="mode" id="formMode" value="submit">

                <div class="row">
                    <!-- Select IPE Category -->
                    <div class="col-md-6 mb-3">
                        <label for="category" class="form-label">Error on the record</label>
                        <select id="category" name="category" class="form-control form-control-lg custom-select-styled" required>
                            <option value="">Select the error</option>
                            <option value="New Enrollment for ID Retrieval">New Enrollment for ID Retrieval</option>
                            <option value="Improcessing Error" selected>In-processing Error</option>
                            <option value="Enrollment Is still Being Processed">Enrollment Is still Being Processed</option>
                        </select>
                    </div>

                    <!-- Enter Tracking ID -->
                    <div class="col-md-6 mb-3">
                        <label for="number" class="form-label">Tracking ID</label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-hashtag"></i>
                            <input type="text" id="number" name="number" class="form-control form-control-lg" placeholder="BTX947E60001020" required autocomplete="off">
                        </div>
                    </div>

                    <div class="col-md-6 mb-3" id="bandSelectionGroup">
                        <label for="network_band" class="form-label">Route</label>
                        <select id="network_band" name="network_band" class="form-control form-control-lg custom-select-styled">
                            <option value="" selected>Automatic (recommended)</option>
                            @if(isset($ipeProviders) && $ipeProviders->count() > 0)
                                @foreach($ipeProviders as $provider)
                                    <option value="{{ $provider->id }}">Band {{ $loop->iteration }}</option>
                                @endforeach
                            @else
                                <option value="band_1">Band 1</option>
                                <option value="band_2">Band 2</option>
                            @endif
                        </select>
                        <small class="desk-note d-block mt-1" id="bandHint">Automatic tries another route if the first one does not respond.</small>
                    </div>

                    <!-- Optional Remarks -->
                    <div class="col-md-6 mb-3">
                        <label for="remarks" class="form-label">Note (optional)</label>
                        <input type="text" id="remarks" name="remarks" class="form-control form-control-lg" placeholder="Anything we should know about this record">
                    </div>

                    <div class="col-12">
                        <div class="desk-fee">
                            <span class="amount" id="priceBadge">₦{{ number_format($price ?? 700, 2) }}</span>
                            <span class="hint">Charged from your wallet when you submit. Refunded if clearance fails.</span>
                            <button type="submit" class="btn btn-primary px-4 ms-auto" id="submitBtn"><span id="btnText">Submit for clearance</span></button>
                        </div>
                        <p class="desk-note mt-3 mb-0">
                            <a href="{{ route('services.nin.suite') }}">Back to NIN services</a>
                            <span aria-hidden="true"> · </span>
                            <a href="#" onclick="quickCheckFromInput(); return false;">Check this tracking ID instead</a>
                        </p>
                    </div>
                </div>
            </form>
        </div>

        <!-- Track Status Tab Pane -->
        <div id="trackPane" style="display: none;">
            <div class="mb-3">
                <h2 class="h5 fw-bold m-0 text-white">
                    Check a clearance
                </h2>
                <p class="text-muted small mb-0 mt-1">
                    Enter the tracking ID you submitted, or the reference from your history below.
                </p>
            </div>

            <div class="row align-items-end g-3">
                <div class="col-md-9 mb-2">
                    <label for="trackLookupInput" class="form-label">Tracking ID or reference</label>
                    <div class="input-wrap">
                        <i class="fa-solid fa-barcode"></i>
                        <input type="text" id="trackLookupInput" class="form-control form-control-lg" placeholder="BTX947E60001020">
                    </div>
                </div>
                <div class="col-md-3 mb-2">
                    <button type="button" class="btn btn-primary w-100" onclick="trackStatusFromSearch()">Check status</button>
                </div>
            </div>
        </div>
    </section>

    <!-- Live Status Preview Card (Shown after submit or lookup) -->
    <section id="statusResultCard" class="desk-result" style="display: none;" aria-live="polite">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-2">
            <h3 class="h6 fw-bold text-white m-0">
                Clearance status
            </h3>
            <div class="d-flex align-items-center gap-2">
                <span id="cardStatusBadge" class="badge"></span>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="refreshCurrentCardStatus()">Refresh
                </button>
            </div>
        </div>
        <div class="row g-3 desk-kv">
            <div class="col-md-3 mb-2">
                <dt>Submitted tracking ID</dt>
                <div class="d-flex align-items-center gap-1">
                    <dd id="cardTrackingId" class="font-monospace"></dd>
                    <button class="btn btn-xs btn-link text-white-50 p-0" onclick="copyText($('#cardTrackingId').text())" title="Copy">
                        <i class="fa-solid fa-copy"></i>
                    </button>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <dt>Error</dt>
                <dd id="cardCategory"></dd>
            </div>
            <div class="col-md-2 mb-2">
                <dt>Reference</dt>
                <dd><code id="cardRefId"></code></dd>
            </div>
            <div class="col-md-2 mb-2">
                <dt>Submitted</dt>
                <dd id="cardSubmittedAt"></dd>
            </div>

            <div class="col-12" id="newTrackingCardWrap" style="display: none;">
                <div class="desk-newid">
                    <p class="desk-note mb-1" id="cardNewTrackingLabel">Your new tracking ID</p>
                    <p class="value mb-3" id="cardNewTrackingId"></p>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-success px-3" onclick="copyText($('#cardNewTrackingId').text(), 'Tracking ID copied')"><span id="cardCopyBtnText">Copy tracking ID</span></button>
                        <a id="cardPersonalizeBtn" href="{{ route('services.personalization') }}" class="btn btn-primary px-3">Continue to personalization</a>
                        <a href="{{ route('services.nin.suite') }}" class="btn btn-outline-primary px-3">Retrieve slip</a>
                    </div>
                </div>
            </div>

            <div class="col-12">
                <dt>Note</dt>
                <dd id="cardAdminNote" class="mb-0"></dd>
            </div>

            <!-- Action Buttons for Result Card -->
            <div class="col-12 mt-3 d-flex gap-2">
                <a id="cardReportBtn" href="#" target="_blank" rel="noopener" class="btn btn-outline-primary px-3" style="display: none;">View report</a>
            </div>
        </div>
    </section>

    <section class="desk-section" aria-labelledby="historyHeading">
        <h2 id="historyHeading">Your clearances</h2>
        <p class="desk-note"><span id="totalRecordsBadge">{{ $history->count() }} submitted</span>. <a href="#" onclick="window.location.reload(); return false;">Reload list</a></p>
        <div>

            <!-- Search & Filter Controls -->
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                <div class="d-flex align-items-center gap-2 flex-grow-1" style="max-width: 480px;">
                    <div class="input-wrap flex-grow-1">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="tableSearchInput" class="form-control" placeholder="Search tracking ID or reference" onkeyup="filterResultsTable()">
                    </div>
                </div>

                <!-- Status Filter Badges -->
                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="btn btn-sm btn-outline-primary status-filter-btn active" onclick="filterByStatus('all', this)">All</button>
                    <button type="button" class="btn btn-sm btn-outline-success status-filter-btn" onclick="filterByStatus('successful', this)">Cleared</button>
                    <button type="button" class="btn btn-sm btn-outline-warning status-filter-btn" onclick="filterByStatus('waiting_for_review', this)">Processing</button>
                    <button type="button" class="btn btn-sm btn-outline-danger status-filter-btn" onclick="filterByStatus('failed', this)">Failed</button>
                </div>
            </div>

            <!-- Results Table -->
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="ipeResultsTable">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Submitted ID</th>
                            <th>New Tracking ID</th>
                            <th>Error</th>
                            <th>Status</th>
                            <th>Note</th>
                            <th>Submitted</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($history as $res)
                            @php 
                                $d = $res->response_data ?? [];
                                $rowStatus = $res->canonical() ?? 'waiting_for_review';
                                $rowCategory = str_replace('Improcessing Error', 'In-processing Error', (string) ($d['category'] ?? 'In-processing Error'));
                                $rowNote = $rowStatus === 'successful' ? 'Cleared successfully.' : ($rowStatus === 'failed' ? 'Clearance was not successful.' : 'Your clearance is being processed.');
                                $newTid = $res->resolved_new_tracking_id ?? ($d['new_tracking_id'] ?? null);
                                $cardData = ['id' => $res->id, 'reference_id' => $res->reference_id, 'identifier' => $res->identifier, 'status' => $rowStatus, 'category' => $rowCategory, 'new_tracking_id' => $newTid, 'note' => $rowNote, 'created_at' => $res->created_at->format('M d, Y H:i')];
                            @endphp
                            <tr class="result-row" data-status="{{ $rowStatus }}" id="row-{{ $res->id }}">
                                <td><code>{{ $res->reference_id }}</code></td>
                                <td>
                                    <div class="d-flex align-items-center gap-1">
                                        <span class="font-monospace tracking-cell">{{ $res->identifier }}</span>
                                        <button class="btn btn-sm btn-outline-primary" onclick="copyText('{{ $res->identifier }}')">Copy</button>
                                    </div>
                                </td>
                                <td class="new-tracking-cell">
                                    @if(!empty($newTid))
                                        <div class="d-flex align-items-center gap-1">
                                            <span class="font-monospace">{{ $newTid }}</span>
                                            <button class="btn btn-sm btn-outline-primary" onclick="copyText('{{ $newTid }}', 'New tracking ID copied')">Copy</button>
                                        </div>
                                    @else
                                        @if($rowStatus === 'successful')
                                            <span class="badge badge-success">Original ID cleared</span>
                                        @elseif($rowStatus === 'failed')
                                            <span class="badge badge-danger">None</span>
                                        @else
                                            <span class="badge badge-warning">Waiting</span>
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    {{ $rowCategory }}
                                </td>
                                <td class="status-cell">
                                    @if($rowStatus === 'successful')
                                        <span class="badge badge-success">Cleared</span>
                                    @elseif($rowStatus === 'failed')
                                        <span class="badge badge-danger">Failed, refunded</span>
                                    @else
                                        <span class="badge badge-warning">Processing</span>
                                    @endif
                                </td>
                                <td class="admin-note-cell">
                                    <span>
                                        {{ $rowNote }}
                                    </small>
                                </td>
                                <td>{{ $res->created_at->format('M d, Y H:i') }}</td>
                                <td class="text-end">
                                    <div class="d-flex flex-wrap gap-1 justify-content-end">
                                        <button class="btn btn-sm btn-outline-primary" onclick='displayCardDetails(@json($cardData))'>View</button>
                                        <a href="{{ route('services.clearance.report', $res->id) }}" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">Report</a>
                                        @if($rowStatus !== 'successful' && $rowStatus !== 'failed')
                                            <button class="btn btn-sm btn-outline-primary" onclick="checkRowStatus('{{ $res->identifier }}', {{ $res->id }})">Check status</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr id="emptyRow">
                                <td colspan="8" class="py-4">Nothing submitted yet. Your clearances will appear here.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<!-- Detailed Status Result Modal -->
<div class="modal fade desk-modal" id="ipeDetailsModal" tabindex="-1" aria-labelledby="ipeDetailsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header border-bottom border-white-10 py-3 px-4">
                <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="ipeDetailsModalLabel">
                    Clearance details
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Status Banner -->
                <div id="modalStatusBanner" class="p-3 rounded-3 mb-3 d-flex align-items-center justify-content-between">
                    <div>
                        <small class="text-uppercase fw-bold d-block text-white-50" id="modalStatusCaption">Clearance Status</small>
                        <h4 class="fw-bold mb-0 text-white" id="modalStatusTitle">Processing</h4>
                    </div>
                    <span id="modalStatusBadge" class="badge py-2 px-3 fs-6"></span>
                </div>

                <!-- Spotlight New Tracking ID (if available) -->
                <div id="modalNewTrackingWrap" class="p-3.5 rounded-3 mb-3" style="display: none; background: rgba(16, 185, 129, 0.15); border: 1px solid rgba(16, 185, 129, 0.4);">
                    <small class="text-success-emphasis text-uppercase fw-bold d-block mb-1" id="modalNewTrackingLabel">
                        <i class="fa-solid fa-key me-1"></i> Your New Tracking ID:
                    </small>
                    <div class="d-flex align-items-center justify-content-between gap-2">
                        <span id="modalNewTrackingId" class="font-monospace fs-3 text-white fw-bold tracking-wider"></span>
                        <button type="button" class="btn btn-success btn-sm fw-bold" onclick="copyText($('#modalNewTrackingId').text(), 'Tracking ID copied!')">
                            <i class="fa-solid fa-copy me-1"></i> <span id="modalCopyBtnText">Copy</span>
                        </button>
                    </div>
                    <small class="text-white-50 mt-1 d-block" id="modalNewTrackingHelp">
                        Use this new Tracking ID to print your standard or premium slip from the NIN Suite.
                    </small>
                </div>

                <!-- Application Metadata Table -->
                <div class="table-responsive rounded-3 mb-3" style="border: 1px solid rgba(255,255,255,0.08);">
                    <table class="table table-sm table-borderless text-white mb-0" style="background: rgba(255,255,255,0.02);">
                        <tbody>
                            <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                                <td class="text-muted py-2 px-3" style="width: 35%;">Submitted Tracking ID</td>
                                <td class="py-2 px-3 fw-bold">
                                    <span id="modalTrackingId" class="text-warning font-monospace"></span>
                                    <button class="btn btn-xs btn-link text-white-50 p-0 ms-1" onclick="copyText($('#modalTrackingId').text())" title="Copy">
                                        <i class="fa-solid fa-copy"></i>
                                    </button>
                                </td>
                            </tr>
                            <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                                <td class="text-muted py-2 px-3">IPE Category</td>
                                <td class="py-2 px-3" id="modalCategory"></td>
                            </tr>
                            <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                                <td class="text-muted py-2 px-3">System Reference</td>
                                <td class="py-2 px-3"><code id="modalRefId" class="text-primary fw-bold"></code></td>
                            </tr>
                            <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                                <td class="text-muted py-2 px-3">Submitted Timestamp</td>
                                <td class="py-2 px-3 text-white-50" id="modalSubmittedAt"></td>
                            </tr>
                            <tr>
                                <td class="text-muted py-2 px-3">Note</td>
                                <td class="py-2 px-3 font-weight-500 text-info" id="modalAdminNote"></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-top border-white-10 py-3 px-4 d-flex justify-content-between align-items-center">
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-outline-warning btn-sm" id="modalLiveCheckBtn" onclick="modalLiveCheck()">
                        <i class="fa-solid fa-arrows-rotate me-1"></i> Refresh Live Status
                    </button>
                    <a href="#" id="modalReportBtn" target="_blank" rel="noopener" class="btn btn-info btn-sm fw-bold" style="display: none;">
                        <i class="fa-solid fa-file-invoice me-1"></i> Print / View Report
                    </a>
                </div>
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@endsection



@push('scripts')
<script>
    let currentActiveTrackingId = '';

    function switchTab(tab) {
        if (tab === 'submit') {
            $('#submit-tab').addClass('active');
            $('#track-tab').removeClass('active');
            $('#submitPane').show();
            $('#trackPane').hide();
        } else {
            $('#track-tab').addClass('active');
            $('#submit-tab').removeClass('active');
            $('#trackPane').show();
            $('#submitPane').hide();
            $('#trackLookupInput').focus();
        }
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

    function displayCardDetails(data) {
        let trackingId = data.identifier || data.tracking_id || 'N/A';
        let refId = data.reference_id || 'N/A';
        let category = (data.category || 'In-processing Error').replace('Improcessing Error', 'In-processing Error');
        let newTrackingId = data.new_tracking_id || null;
        let status = data.status || 'waiting_for_review';
        let adminNote = data.note || (status === 'successful' ? 'Cleared successfully.' : (status === 'failed' ? 'Clearance was not successful.' : 'Your clearance is being processed.'));
        let submittedAt = data.created_at || data.submitted_at || 'Just now';
        let resultId = data.result_id || data.id;
        let reportUrl = data.report_url || (resultId ? `{{ url('/services/clearance/report') }}/${resultId}` : null);

        currentActiveTrackingId = trackingId;

        // In-page summary card
        $('#cardTrackingId').text(trackingId);
        $('#cardRefId').text(refId);
        $('#cardCategory').text(category);
        $('#cardSubmittedAt').text(submittedAt);
        $('#cardAdminNote').text(adminNote);

        if (reportUrl) {
            $('#cardReportBtn').attr('href', reportUrl).show();
            $('#modalReportBtn').attr('href', reportUrl).show();
        } else {
            $('#cardReportBtn').hide();
            $('#modalReportBtn').hide();
        }

        if (status === 'successful') {
            if (newTrackingId) {
                $('#cardNewTrackingLabel').text('Your new tracking ID');
                $('#cardNewTrackingId').text(newTrackingId);
                $('#cardCopyBtnText').text('Copy New ID');
                $('#cardPersonalizeBtn').attr('href', `{{ route('services.personalization') }}?tracking_id=${encodeURIComponent(newTrackingId)}`);
            } else {
                $('#cardNewTrackingLabel').text('Your cleared tracking ID');
                $('#cardNewTrackingId').text(trackingId);
                $('#cardCopyBtnText').text('Copy Cleared ID');
                $('#cardPersonalizeBtn').attr('href', `{{ route('services.personalization') }}?tracking_id=${encodeURIComponent(trackingId)}`);
            }
            $('#newTrackingCardWrap').show();
        } else {
            $('#newTrackingCardWrap').hide();
        }

        let cardBadge = $('#cardStatusBadge');
        if (status === 'successful') {
            cardBadge.removeClass('badge-warning badge-danger text-dark').addClass('badge-success text-white').text('Cleared');
        } else if (status === 'failed') {
            cardBadge.removeClass('badge-warning badge-success text-dark').addClass('badge-danger text-white').text('Failed, refunded');
        } else {
            cardBadge.removeClass('badge-success badge-danger text-white').addClass('badge-warning text-dark').text('Processing');
        }

        $('#statusResultCard').fadeIn();

        // Populate Modal
        $('#modalTrackingId').text(trackingId);
        $('#modalRefId').text(refId);
        $('#modalCategory').text(category);
        $('#modalSubmittedAt').text(submittedAt);
        $('#modalAdminNote').text(adminNote);

        let banner = $('#modalStatusBanner');
        let modalBadge = $('#modalStatusBadge');

        if (status === 'successful') {
            banner.css('background','transparent').css('border','0').css('border-bottom','1px solid #ddd6c7');
            $('#modalStatusTitle').text('Cleared / Ready');
            modalBadge.removeClass('badge-warning badge-danger text-dark').addClass('badge-success text-white').text('Cleared');
            if (newTrackingId) {
                $('#modalNewTrackingLabel').text('Your new tracking ID');
                $('#modalNewTrackingId').text(newTrackingId);
                $('#modalNewTrackingHelp').text('Use this newly issued Tracking ID to personalize or retrieve your standard/premium slip.');
                $('#modalCopyBtnText').text('Copy New ID');
            } else {
                // Successful without a new tracking ID is not a completed
                // clearance; it is still in progress.
                banner.css('background','transparent').css('border','0').css('border-bottom','1px solid #ddd6c7');
                $('#modalStatusTitle').text('In Progress / Under Review');
                modalBadge.removeClass('badge-success badge-danger text-white').addClass('badge-warning text-dark').text('Processing');
                $('#modalNewTrackingLabel').text('Submitted tracking ID');
                $('#modalNewTrackingId').text(trackingId);
                $('#modalNewTrackingHelp').text('Your clearance is still being processed. A new Tracking ID will be issued when it completes.');
                $('#modalCopyBtnText').text('Copy Tracking ID');
            }
            $('#modalNewTrackingWrap').show();
            $('#modalLiveCheckBtn').hide();
        } else if (status === 'failed') {
            banner.css('background','transparent').css('border','0').css('border-bottom','1px solid #ddd6c7');
            $('#modalStatusTitle').text('Failed / Rejected');
            modalBadge.removeClass('badge-warning badge-success text-dark').addClass('badge-danger text-white').text('Failed, refunded');
            $('#modalNewTrackingWrap').hide();
            $('#modalLiveCheckBtn').hide();
        } else {
            banner.css('background','transparent').css('border','0').css('border-bottom','1px solid #ddd6c7');
            $('#modalStatusTitle').text('In Progress / Under Review');
            modalBadge.removeClass('badge-success badge-danger text-white').addClass('badge-warning text-dark').text('Processing');
            $('#modalNewTrackingWrap').hide();
            $('#modalLiveCheckBtn').show();
        }

        let modalEl = document.getElementById('ipeDetailsModal');
        if (window.bootstrap && bootstrap.Modal) {
            let modalInstance = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
            modalInstance.show();
        } else if (window.jQuery) {
            $('#ipeDetailsModal').modal('show');
        }
    }

    function quickCheckFromInput() {
        let tid = $('#number').val().trim();
        if (!tid) {
            Swal.fire({
                title: 'Enter Tracking ID',
                text: 'Please input your NIMC Tracking ID in the box first.',
                icon: 'info',
                background: '#0d1b34',
                color: '#fff'
            });
            $('#number').focus();
            return;
        }
        executeLiveStatusQuery(tid);
    }

    function trackStatusFromSearch() {
        let tid = $('#trackLookupInput').val().trim();
        if (!tid) {
            Swal.fire({
                title: 'Enter Tracking ID',
                text: 'Please enter a Tracking ID or Reference ID to query.',
                icon: 'info',
                background: '#0d1b34',
                color: '#fff'
            });
            $('#trackLookupInput').focus();
            return;
        }
        executeLiveStatusQuery(tid);
    }

    function refreshCurrentCardStatus() {
        if (currentActiveTrackingId) {
            executeLiveStatusQuery(currentActiveTrackingId);
        }
    }

    function modalLiveCheck() {
        if (currentActiveTrackingId) {
            executeLiveStatusQuery(currentActiveTrackingId);
        }
    }

    function checkRowStatus(trackingId, rowId) {
        executeLiveStatusQuery(trackingId, rowId);
    }

    function executeLiveStatusQuery(trackingId, rowId = null) {
        Swal.fire({
            title: 'Querying Status...',
            html: `Fetching live clearance record for <strong>${trackingId}</strong>`,
            didOpen: () => { Swal.showLoading(); },
            background: '#0d1b34',
            color: '#fff',
            allowOutsideClick: false
        });

        $.ajax({
            url: "{{ route('services.clearance.verify') }}",
            method: 'POST',
            data: {
                _token: "{{ csrf_token() }}",
                mode: 'status',
                number: trackingId
            },
            success: function(res) {
                Swal.close();
                if (res.status && res.data) {
                    displayCardDetails(res.data);

                    // Update corresponding row in table if present
                    let targetRow = rowId ? $('#row-' + rowId) : $('.result-row').filter(function() {
                        return $(this).find('.tracking-cell').text().trim() === trackingId;
                    });

                    if (targetRow.length > 0) {
                        let st = res.data.status;
                        let newTid = res.data.new_tracking_id;
                        targetRow.attr('data-status', st);

                        if (st === 'successful') {
                            targetRow.find('.status-cell').html('<span class="badge badge-success">Cleared</span>');
                            if (newTid) {
                                targetRow.find('.new-tracking-cell').html(`
                                    <div class="d-flex align-items-center gap-1">
                                        <span class="badge bg-success font-monospace px-2.5 py-1 text-white fw-bold">
                                            <i class="fa-solid fa-key me-1"></i> ${newTid}
                                        </span>
                                        <button class="btn btn-xs btn-link text-success p-0" onclick="copyText('${newTid}', 'New Tracking ID copied!')">
                                            <i class="fa-solid fa-copy"></i>
                                        </button>
                                    </div>
                                `);
                            } else {
                                targetRow.find('.new-tracking-cell').html(`
                                    <span class="badge badge-success">Original ID cleared</span>
                                `);
                            }
                        } else if (st === 'failed') {
                            targetRow.find('.status-cell').html('<span class="badge badge-danger">Failed, refunded</span>');
                        }

                        if (res.data.note) {
                            targetRow.find('.admin-note-cell small').text(res.data.note);
                        }
                    }
                } else {
                    Swal.fire({
                        title: 'Record Not Found',
                        text: res.message || 'No clearance record found with that Tracking ID.',
                        icon: 'warning',
                        background: '#0d1b34',
                        color: '#fff'
                    });
                }
            },
            error: function(xhr) {
                Swal.close();
                let msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Error retrieving status.';
                Swal.fire({ title: 'Status Check Error', text: msg, icon: 'error', background: '#0d1b34', color: '#fff' });
            }
        });
    }

    function filterResultsTable() {
        let query = $('#tableSearchInput').val().toLowerCase().trim();
        let rows = $('.result-row');
        let matched = 0;
        rows.each(function() {
            let text = $(this).text().toLowerCase();
            if (text.indexOf(query) !== -1) {
                $(this).show();
                matched++;
            } else {
                $(this).hide();
            }
        });

        if (matched === 0 && rows.length > 0) {
            if ($('#noMatchRow').length === 0) {
                $('#ipeResultsTable tbody').append('<tr id="noMatchRow"><td colspan="9" class="text-center py-4 text-muted">No matching records found.</td></tr>');
            }
        } else {
            $('#noMatchRow').remove();
        }
    }

    function filterByStatus(status, btn) {
        $('.status-filter-btn').removeClass('active');
        $(btn).addClass('active');

        let rows = $('.result-row');
        let matched = 0;
        rows.each(function() {
            let rowStatus = $(this).attr('data-status');
            if (status === 'all' || rowStatus === status) {
                $(this).show();
                matched++;
            } else {
                $(this).hide();
            }
        });

        if (matched === 0 && rows.length > 0) {
            if ($('#noMatchRow').length === 0) {
                $('#ipeResultsTable tbody').append('<tr id="noMatchRow"><td colspan="9" class="text-center py-4 text-muted">No records matching the selected status filter.</td></tr>');
            }
        } else {
            $('#noMatchRow').remove();
        }
    }

    $(document).ready(function() {
        @if(session('ipe_result'))
            displayCardDetails(@json(session('ipe_result')));
        @endif

        $('#clearanceForm').on('submit', function(e) {
            e.preventDefault();
            let btn = $('#submitBtn');
            let originalHtml = btn.html();
            let category = $('#category').val();
            let trackingId = $('#number').val().trim();
            let bandText = $('#network_band option:selected').text().trim() || 'Automatic';

            if (!category) {
                Swal.fire({ title: 'Pick the error', text: 'Select the error shown on the record.', icon: 'warning', background: '#0d1b34', color: '#fff' });
                return;
            }

            if (!trackingId) {
                Swal.fire({ title: 'Enter the tracking ID', text: 'Type the tracking ID from the enrolment slip.', icon: 'warning', background: '#0d1b34', color: '#fff' });
                return;
            }

            Swal.fire({
                title: 'Submit for clearance?',
                html: `
                    <div class="text-start p-2">
                        <p class="mb-2"><strong>₦{{ number_format($price ?? 700, 2) }}</strong> will be charged from your wallet. It is refunded if clearance fails.</p>
                        <div class="p-2.5 rounded bg-black bg-opacity-25 border border-white-10 small">
                            <div>Error: ${category}</div>
                            <div>Tracking ID: <span class="font-monospace">${trackingId}</span></div>
                            <div>Route: ${bandText}</div>
                        </div>
                    </div>
                `,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#0e7c66',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Submit',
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
                                let reportUrl = response.report_url || (response.data && response.data.report_url) || (response.result_id ? `{{ url('/services/clearance/report') }}/${response.result_id}` : null);

                                Swal.fire({
                                    title: 'Submitted',
                                    text: response.message,
                                    icon: 'success',
                                    showCancelButton: true,
                                    confirmButtonColor: '#059669',
                                    cancelButtonColor: '#2563eb',
                                    confirmButtonText: '<i class="fa-solid fa-file-invoice me-1"></i> View Official Report',
                                    cancelButtonText: 'View Status on Portal',
                                    background: '#0d1b34',
                                    color: '#fff'
                                }).then((choice) => {
                                    if (choice.isConfirmed && reportUrl) {
                                        window.open(reportUrl, '_blank');
                                    }
                                    if (response.data) {
                                        displayCardDetails(response.data);
                                    } else {
                                        window.location.reload();
                                    }
                                });
                            } else {
                                Swal.fire({ title: 'Notice', text: response.message, icon: 'warning', background: '#0d1b34', color: '#fff' });
                            }
                        },
                        error: function(xhr) {
                            btn.prop('disabled', false).html(originalHtml);
                            let msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Unable to complete clearance submission.';
                            Swal.fire({ title: 'Submission Error', text: msg, icon: 'error', background: '#0d1b34', color: '#fff' });
                        }
                    });
                }
            });
        });
    });
</script>
@endpush

@extends('layouts.nexus')

@section('title', 'Document Validation | ' . config('app.name'))

@section('content')
@include('services.identity._desk_styles')
<div class="service-page desk">
    @if(session('status'))
        <div class="alert alert-success mb-4">
            <strong>{{ session('status') }}</strong>
            @if(session('validation_reference_id'))
                <span class="d-block small">Reference: {{ session('validation_reference_id') }}</span>
            @endif
        </div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger mb-4">
            {{ $errors->first() }}
        </div>
    @endif

    <header class="desk-head">
        <p class="desk-kicker">NIN services</p>
        <h1>NIN validation</h1>
        <p class="desk-lede">For a NIN that banks, SIM registration or other checks cannot find. Send the NIN and the problem you are seeing. We submit it for validation and tell you the outcome here.</p>
        <dl class="desk-facts">
            <div class="desk-fact"><dt>Fee</dt><dd>₦{{ number_format($price ?? 700, 2) }}</dd></div>
            <div class="desk-fact"><dt>You need</dt><dd>The 11-digit NIN</dd></div>
            <div class="desk-fact"><dt>You get</dt><dd>Validated, or refunded</dd></div>
            <div class="desk-fact"><dt>Timing</dt><dd>{{ ($validationMode ?? 'manual') !== 'manual' ? 'Depends on the record' : 'Manual review' }}</dd></div>
        </dl>
    </header>

    <div class="row">
        <div class="col-lg-12">
            <div class="tab-strip mb-4">
                <button class="s-tab active" onclick="switchMainPanel('verify', this)">New validation</button>
                <button class="s-tab" onclick="switchMainPanel('status', this)">Check Status</button>
                <button class="s-tab" onclick="switchMainPanel('vault', this)">History ({{ $history->count() }})</button>
            </div>

            <!-- Submit Panel -->
            <div id="panel-verify" class="main-panel active">
                <div id="searchPanel">
                    <h2 class="h5 fw-bold">Submit a NIN</h2>
                    <p class="desk-note">Use the NIN exactly as issued. Pick the problem that matches what the bank or network told you.</p>

                    <form id="validationForm" action="{{ route('services.validation.verify') }}" method="POST">
                        @csrf
                        <input type="hidden" name="mode" value="submit">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="number" class="form-label">NIN</label>
                                <div class="input-wrap">
                                    <i class="fa-solid fa-id-card"></i>
                                    <input type="text" id="number" name="number" class="form-control" placeholder="11 digits" inputmode="numeric" autocomplete="off" maxlength="11" required>
                                </div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="validation_reason" class="form-label">Problem</label>
                                <div class="input-wrap">
                                    <i class="fa-solid fa-tag"></i>
                                    <select id="validation_reason" name="validation_reason" class="form-control" required>
                                        <option value="no_record_found" selected>No record found</option>
                                        <option value="sim_validation">SIM registration cannot find it</option>
                                        <option value="bank_validation">Bank or BVN link problem</option>
                                        <option value="modification_validation">After a data modification</option>
                                        <option value="photographic_error">Photographic error</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-12 mb-3">
                                <label for="remarks" class="form-label">Note (optional)</label>
                                <textarea name="remarks" id="remarks" rows="2" class="form-control" placeholder="Anything we should know"></textarea>
                            </div>
                            <div class="col-12">
                                <div class="desk-fee">
                                    <span class="amount">₦{{ number_format($price ?? 700, 2) }}</span>
                                    <span class="hint">Charged from your wallet when you submit. Refunded if validation fails.</span>
                                    <button type="submit" class="btn btn-primary px-4 ms-auto" id="submit-btn">Submit for validation</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Check Status Panel -->
            <div id="panel-status" class="main-panel" style="display: none;">
                <div>
                    <h2 class="h5 fw-bold">Check a validation</h2>
                    <p class="desk-note">Enter the NIN you submitted, or the reference from your history.</p>

                    <form id="statusForm" action="{{ route('services.validation.verify') }}" method="POST">
                        @csrf
                        <input type="hidden" name="mode" value="status">
                        <div class="row align-items-end">
                            <div class="col-md-8 mb-3">
                                <label for="statusLookupInput" class="form-label">NIN or reference</label>
                                <div class="input-wrap">
                                    <i class="fa-solid fa-hashtag"></i>
                                    <input type="text" id="statusLookupInput" name="number" class="form-control font-monospace" placeholder="NIN or VAL reference" required>
                                </div>
                            </div>
                            <div class="col-md-4 mb-3">
                                <button type="submit" class="btn btn-primary w-100" id="status-btn">Check status</button>
                            </div>
                        </div>
                    </form>

                    <div id="statusResultCard" class="desk-result" style="display: none;" aria-live="polite">
                        <h3 class="d-flex justify-content-between align-items-center mb-3">
                            <span>Result</span>
                            <span id="statusBadge" class="badge"></span>
                        </h5>
                        <div class="row g-3">
                            <div class="col-md-6 mb-2">
                                <span class="desk-note d-block mb-0">Reference</span>
                                <strong id="statusRef" class="font-monospace"></strong>
                            </div>
                            <div class="col-md-6 mb-2">
                                <span class="desk-note d-block mb-0">NIN</span>
                                <strong id="statusNin" class="font-monospace"></strong>
                            </div>
                            <div class="col-12 mb-3">
                                <span class="desk-note d-block mb-0">Note</span>
                                <p id="statusNote" class="mb-0"></p>
                            </div>
                            <div class="col-12" id="statusSlipAction" style="display: none;">
                                <div class="desk-newid d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <p class="mb-0">This NIN is validated. You can print a slip now.</p>
                                    <a href="#" id="statusSlipBtn" class="btn btn-success px-3">Print slip</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Vault Panel -->
            <div id="panel-vault" class="main-panel col-lg-12" style="display: none;">
                <div>
                    <h2 class="h5 fw-bold">Your validations</h2>
                    <p class="desk-note">Use Check status on a processing record to refresh it.</p>
                    <div class="table-responsive">
                        <table class="table admin-table align-middle">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>NIN</th>
                                    <th>Problem</th>
                                    <th>Status</th>
                                    <th>Note</th>
                                    <th>Date</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($history as $res)
                                    @php 
                                        $rd = $res->response_data ?? [];
                                        $cat = $rd['validation_reason'] ?? ($rd['validation_type'] ?? 'NIN Validation');
                                        $rowStatus = $res->canonical() ?? 'waiting_for_review';
                                        $rowNote = $rowStatus === 'successful' ? 'Validated successfully.' : ($rowStatus === 'failed' ? 'Validation was not successful.' : 'Your validation is being processed.');
                                        $cardData = ['id' => $res->id, 'reference_id' => $res->reference_id, 'identifier' => $res->identifier, 'status' => $rowStatus, 'created_at' => $res->created_at->toIso8601String(), 'note' => $rowNote];
                                        $cardMeta = ['validation_reason' => $cat];
                                    @endphp
                                    <tr id="row-{{ $res->id }}">
                                        <td><code>{{ $res->reference_id ?? ('VAL-' . $res->id) }}</code></td>
                                        <td><span class="font-monospace">{{ $res->identifier }}</span></td>
                                        <td>{{ $cat }}</td>
                                        <td class="status-cell">
                                            @if($rowStatus === 'successful')
                                                <span class="badge badge-success">Validated</span>
                                            @elseif($rowStatus === 'failed')
                                                <span class="badge badge-danger">Failed, refunded</span>
                                            @else
                                                <span class="badge badge-warning">Processing</span>
                                            @endif
                                        </td>
                                        <td class="note-cell">
                                            <span title="{{ $rowNote }}">
                                                {{ $rowNote }}
                                            </span>
                                        </td>
                                        <td>{{ $res->created_at->format('M d, Y H:i') }}</td>
                                        <td class="text-end">
                                            <div class="d-flex justify-content-end gap-1">
                                                @if($rowStatus === 'successful')
                                                    <a href="{{ route('services.nin', ['nin' => $res->identifier]) }}" class="btn btn-sm btn-outline-primary">Slip</a>
                                                @elseif($rowStatus !== 'failed')
                                                    <button class="btn btn-sm btn-outline-primary" onclick="syncRowStatus('{{ $res->identifier }}', {{ $res->id }}, this)">Check status</button>
                                                @endif
                                                <button class="btn btn-sm btn-outline-primary" onclick='openReportModal(@json($cardData), @json($cardMeta))'>View</button>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="py-4">Nothing submitted yet. Your validations will appear here.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Report Detail Modal -->
            <div class="modal fade desk-modal" id="reportModal" tabindex="-1" role="dialog" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="modalTitle">Validation details</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" onclick="$('#reportModal').modal('hide')" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom border-secondary">
                                <div>
                                    <span class="small d-block">Reference</span>
                                    <code id="modalRef"></code>
                                </div>
                                <span id="modalBadge" class="badge"></span>
                            </div>
                            <div class="row g-3 mb-3">
                                <div class="col-6">
                                    <span class="small d-block">NIN</span>
                                    <strong id="modalNin" class="font-monospace"></strong>
                                </div>
                                <div class="col-6">
                                    <span class="small d-block">Problem</span>
                                    <strong id="modalCategory"></strong>
                                </div>
                                <div class="col-6">
                                    <span class="small d-block">Submitted</span>
                                    <span id="modalDate"></span>
                                </div>
                            </div>
                            <div class="mb-3">
                                <span class="small d-block mb-1">Note</span>
                                <p id="modalNote" class="mb-0"></p>
                            </div>
                            <div id="modalValidatedAction" class="mt-3" style="display: none;">
                                <p class="mb-2">This NIN is validated. You can print a slip now.</p>
                                <a href="#" id="modalSlipLink" class="btn btn-success px-3">Print slip</a>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-primary" onclick="$('#reportModal').modal('hide')">Close</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>.main-panel{display:none}.main-panel.active{display:block}.tab-strip{display:flex}</style>
@endpush

@push('scripts')
<script>
    function switchMainPanel(panel, btn) {
        $('.main-panel').hide().removeClass('active');
        $('#panel-' + panel).show().addClass('active');
        $('.s-tab').removeClass('active');
        $(btn).addClass('active');
    }

    function openReportModal(record, details) {
        details = details || {};
        $('#modalRef').text(record.reference_id || ('VAL-' + record.id));
        $('#modalNin').text(record.identifier || details.nin || 'N/A');
        $('#modalCategory').text(details.validation_reason || details.validation_type || 'NIN Validation');
        
        let dateStr = record.created_at ? new Date(record.created_at).toLocaleString() : 'Recent';
        $('#modalDate').text(dateStr);

        let note = record.note || 'Your validation is being processed.';
        $('#modalNote').text(note);

        let badge = $('#modalBadge');
        let slipAction = $('#modalValidatedAction');
        let slipLink = $('#modalSlipLink');

        if (record.status === 'successful') {
            badge.attr('class','badge badge-success').text('Validated');
            slipLink.attr('href', '{{ route("services.nin") }}?nin=' + encodeURIComponent(record.identifier));
            slipAction.show();
        } else if (record.status === 'failed') {
            badge.attr('class','badge badge-danger').text('Failed, refunded');
            slipAction.hide();
        } else {
            badge.attr('class','badge badge-warning').text('Processing');
            slipAction.hide();
        }

        $('#reportModal').modal('show');
    }

    function syncRowStatus(nin, resultId, btn) {
        let $btn = $(btn);
        let orig = $btn.html();
        $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i>');

        $.ajax({
            url: '{{ route("services.validation.verify") }}',
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            data: {
                _token: '{{ csrf_token() }}',
                mode: 'status',
                number: nin
            },
            success: function(res) {
                $btn.prop('disabled', false).html(orig);
                if (res.status && res.data) {
                    let row = $('#row-' + resultId);
                    let statusCell = row.find('.status-cell');
                    let noteCell = row.find('.note-cell');

                    if (res.data.status === 'successful') {
                        statusCell.html('<span class="badge badge-success">Validated</span>');
                        noteCell.html('<span class="text-truncate d-inline-block small text-muted" style="max-width: 200px;" title="' + (res.data.note || '') + '">' + (res.data.note || 'Validated') + '</span>');
                        $btn.replaceWith('<a href="{{ route("services.nin") }}?nin=' + encodeURIComponent(nin) + '" class="btn btn-sm btn-outline-primary">Slip</a>');
                        
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: 'Validated successfully on NIMC!',
                            showConfirmButton: false,
                            timer: 3500,
                            background: '#0a0a0f',
                            color: '#fff'
                        });
                    } else if (res.data.status === 'failed') {
                        statusCell.html('<span class="badge badge-danger">Failed, refunded</span>');
                        noteCell.html('<span class="text-truncate d-inline-block small text-muted" style="max-width: 200px;" title="' + (res.data.note || '') + '">' + (res.data.note || 'Failed') + '</span>');
                        $btn.remove();
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'error',
                            title: 'Validation rejected & refunded.',
                            showConfirmButton: false,
                            timer: 3500,
                            background: '#0a0a0f',
                            color: '#fff'
                        });
                    } else {
                        noteCell.html('<span class="text-truncate d-inline-block small text-muted" style="max-width: 200px;" title="' + (res.data.note || '') + '">' + (res.data.note || 'Under Review') + '</span>');
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'info',
                            title: 'Status: ' + (res.data.status_label || 'Under Review'),
                            showConfirmButton: false,
                            timer: 3000,
                            background: '#0a0a0f',
                            color: '#fff'
                        });
                    }
                } else {
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'info',
                        title: res.message || 'Status updated',
                        showConfirmButton: false,
                        timer: 3000,
                        background: '#0a0a0f',
                        color: '#fff'
                    });
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).html(orig);
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'error',
                    title: 'Unable to sync live status right now.',
                    showConfirmButton: false,
                    timer: 3000,
                    background: '#0a0a0f',
                    color: '#fff'
                });
            }
        });
    }

    $(document).ready(function() {
        $('#validationForm').on('submit', function(e) {
            e.preventDefault();
            let btn = $('#submit-btn');
            let originalHtml = btn.html();

            Swal.fire({
                title: 'Confirm Validation',
                text: 'A fee of ₦{{ number_format($price ?? 700, 2) }} will be charged. Continue?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#10b981',
                background: '#0a0a0f',
                color: '#fff'
            }).then((result) => {
                if (result.isConfirmed) {
                    btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-2"></i> Submitting...');
                    
                    $.ajax({
                        url: $(this).attr('action'),
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        data: $(this).serialize(),
                        success: function(response) {
                            if (response.status) {
                                Swal.fire({
                                    title: 'Submitted Successfully!',
                                    text: response.message || 'Validation request submitted.',
                                    icon: 'success',
                                    background: '#0a0a0f',
                                    color: '#fff'
                                }).then(() => {
                                    window.location.reload();
                                });
                            } else {
                                Swal.fire({
                                    title: 'Submission Failed',
                                    text: response.message || 'Unable to submit validation request.',
                                    icon: 'error',
                                    background: '#0a0a0f',
                                    color: '#fff'
                                });
                                btn.prop('disabled', false).html(originalHtml);
                            }
                        },
                        error: function(xhr) {
                            let msg = 'Validation service is currently busy.';
                            if (xhr.responseJSON && xhr.responseJSON.message) {
                                msg = xhr.responseJSON.message;
                            }
                            Swal.fire({ title: 'Error', text: msg, icon: 'error', background: '#0a0a0f', color: '#fff' });
                            btn.prop('disabled', false).html(originalHtml);
                        }
                    });
                }
            });
        });

        // Query Status Form
        $('#statusForm').on('submit', function(e) {
            e.preventDefault();
            let btn = $('#status-btn');
            let orig = btn.html();
            btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Checking...');

            $.ajax({
                url: $(this).attr('action'),
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                data: $(this).serialize(),
                success: function(res) {
                    btn.prop('disabled', false).html(orig);
                    if (res.status && res.data) {
                        $('#statusRef').text(res.data.reference_id || 'N/A');
                        $('#statusNin').text(res.data.nin || 'N/A');
                        $('#statusNote').text(res.data.note || 'Awaiting determination.');
                        
                        let badge = $('#statusBadge');
                        let slipAction = $('#statusSlipAction');
                        let slipBtn = $('#statusSlipBtn');

                        if (res.data.status === 'successful') {
                            badge.attr('class','badge badge-success').text('Validated');
                            slipBtn.attr('href', '{{ route("services.nin") }}?nin=' + encodeURIComponent(res.data.nin));
                            slipAction.fadeIn();
                        } else if (res.data.status === 'failed') {
                            badge.attr('class','badge badge-danger').text('Failed, refunded');
                            slipAction.hide();
                        } else {
                            badge.attr('class','badge badge-warning').text('Processing');
                            slipAction.hide();
                        }

                        $('#statusResultCard').fadeIn();
                    } else {
                        $('#statusResultCard').hide();
                        Swal.fire({
                            title: 'Not Found',
                            text: res.message || 'No validation record found.',
                            icon: 'info',
                            background: '#0a0a0f',
                            color: '#fff'
                        });
                    }
                },
                error: function(xhr) {
                    btn.prop('disabled', false).html(orig);
                    $('#statusResultCard').hide();
                    let msg = 'Unable to check status at this time.';
                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        msg = xhr.responseJSON.message;
                    }
                    Swal.fire({ title: 'Error', text: msg, icon: 'error', background: '#0a0a0f', color: '#fff' });
                }
            });
        });
    });
</script>
@endpush

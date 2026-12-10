@extends('layouts.nexus')

@section('title', 'Agency Banking')

@section('content')
<div class="service-page fade-in-up">
    <div class="service-header-card mb-4" style="background: linear-gradient(135deg, rgba(5, 150, 105, 0.1), rgba(16, 185, 129, 0.05)); border: 1px solid rgba(16, 185, 129, 0.2);">
        <div class="sh-icon" style="background: linear-gradient(135deg, #059669, #10b981); color: #fff;"><i class="fa-solid fa-building-columns"></i></div>
        <div class="sh-text">
            <h1 class="h3 font-weight-bold mb-1">Agency Banking</h1>
            <p class="text-white-50 small mb-0">Agency banking services are not available yet.</p>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-8">
            <div class="panel-card p-4">
                <div class="bank-card mb-4">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div class="bal-label">Fuwa.NG Wallet Balance</div>
                        <div class="nexus-chip">FUWA.NG</div>
                    </div>
                    <div class="bal-amount">₦{{ number_format(Auth::user()->balance?->user_balance ?? 0, 2) }}</div>
                    @if(!empty(Auth::user()->account_number))
                        <div class="mt-4">
                            <div class="small text-white-50 uppercase tracking-widest" style="font-size: 0.6rem;">Virtual Account Number</div>
                            <div class="font-weight-bold text-white h6 mb-0">{{ Auth::user()->account_number }}</div>
                        </div>
                    @endif
                </div>

                <div class="alert alert-info border-0" style="background: rgba(59, 130, 246, 0.1); border-radius: 12px;">
                    <i class="fa-solid fa-circle-info mr-2"></i>
                    Transfers, cash deposits, cash withdrawals and account opening are not available yet. No charge will be made for these services.
                </div>

                <h2 class="h6 font-weight-bold text-white mt-4 mb-3">History</h2>
                @if(($agencyHistory ?? collect())->isEmpty())
                    <div class="text-center py-5">
                        <i class="fa-solid fa-folder-open fa-3x text-muted mb-3"></i>
                        <p class="text-muted mb-0">No agency transactions yet.</p>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table admin-table mb-0">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>Type</th>
                                    <th>Date</th>
                                    <th class="text-right">Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($agencyHistory as $tx)
                                    <tr>
                                        <td><code class="text-primary">{{ $tx->transaction_id }}</code></td>
                                        <td>{{ $tx->order_type }}</td>
                                        <td>{{ $tx->created_at->format('M d, Y H:i') }}</td>
                                        <td class="text-right">₦{{ number_format(($tx->balance_before ?? 0) - ($tx->balance_after ?? 0), 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    .bank-card {
        background: linear-gradient(135deg, #10b981, #059669);
        border-radius: 24px;
        padding: 30px;
        position: relative;
        overflow: hidden;
        box-shadow: 0 20px 40px rgba(5, 150, 105, 0.2);
    }
    .bank-card::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -20%;
        width: 300px;
        height: 300px;
        background: rgba(255,255,255,0.1);
        border-radius: 50%;
    }
    .nexus-chip {
        background: rgba(255,255,255,0.2);
        padding: 4px 12px;
        border-radius: 8px;
        font-size: 0.7rem;
        font-weight: 800;
        color: #fff;
        letter-spacing: 2px;
    }
    .bal-label { font-size: 0.75rem; color: rgba(255, 255, 255, 0.8); text-transform: uppercase; letter-spacing: 1.5px; font-weight: 600; }
    .bal-amount { font-size: 2.8rem; font-weight: 800; color: #fff; margin: 10px 0; overflow-wrap: break-word; }
</style>
@endpush

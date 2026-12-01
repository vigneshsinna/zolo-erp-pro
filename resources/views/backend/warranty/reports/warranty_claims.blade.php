@extends('backend.layout.main')
@section('title', 'Warranty Claims & Resolution Report')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<section class="warranty-workspace-view">
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1><i class="dripicons-warning text-primary"></i> Warranty Claims &amp; Turnaround Analysis</h1>
            <span class="comm-title-badge">Claim volume, defect rates by product, and average resolution SLA</span>
        </div>
        <ul class="comm-nav-pills">
            <li><a class="nav-link" href="{{ route('warranty.reports.register') }}">Register &amp; Expiry</a></li>
            <li><a class="nav-link active" href="{{ route('warranty.reports.claims') }}">Claims &amp; TAT</a></li>
            <li><a class="nav-link" href="{{ route('warranty.reports.periodic_billing') }}">Periodic Billing</a></li>
        </ul>
        <div class="comm-actions">
            <a href="{{ request()->fullUrlWithQuery(['export' => 'excel']) }}" class="btn btn-outline-primary btn-action-pill"><i class="dripicons-document"></i> Excel</a>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'pdf']) }}" class="btn btn-primary btn-action-pill"><i class="dripicons-export"></i> PDF</a>
            <button type="button" onclick="window.print()" class="btn btn-secondary btn-action-pill"><i class="dripicons-print"></i> Print</button>
        </div>
    </div>

    <div class="kpi-summary-strip d-print-none">
        <div class="kpi-card">
            <div><div class="kpi-label">TOTAL CLAIMS</div><div class="kpi-number">{{ number_format($metrics['total_claims']) }}</div></div>
            <div class="z-icon-tile z-tone-primary"><i class="dripicons-warning u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">OPEN CLAIMS</div><div class="kpi-number text-warning">{{ number_format($metrics['open_claims']) }}</div></div>
            <div class="z-icon-tile z-tone-warning"><i class="dripicons-clock u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">RESOLUTION RATE</div><div class="kpi-number text-success">{{ number_format($metrics['resolution_rate'], 1) }}%</div></div>
            <div class="z-icon-tile z-tone-success"><i class="dripicons-checkmark u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">AVG TURNAROUND</div><div class="kpi-number text-info">{{ number_format($metrics['avg_tat_days'], 1) }} Days</div></div>
            <div class="z-icon-tile z-tone-info"><i class="dripicons-graph-bar u-fs-18px"></i></div>
        </div>
    </div>

    <div class="desk-filter-card d-print-none">
        <form method="GET" action="{{ route('warranty.reports.claims') }}" class="row g-2 align-items-end">
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Claim From</label>
                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ request('date_from') }}">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Claim To</label>
                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ request('date_to') }}">
            </div>
            <div class="col-md-3 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Claim Stage</label>
                <select name="status" class="form-control form-control-sm">
                    <option value="all">All Stages</option>
                    <option value="under_claim" @selected(request('status') === 'under_claim')>Under Claim</option>
                    <option value="approved" @selected(request('status') === 'approved')>Approved</option>
                    <option value="rejected" @selected(request('status') === 'rejected')>Rejected</option>
                    <option value="resolved" @selected(request('status') === 'resolved')>Resolved</option>
                </select>
            </div>
            <div class="col-md-3 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Retailer</label>
                <select name="customer_id" class="form-control form-control-sm">
                    <option value="">All Retailers</option>
                    @foreach($customers as $cust)
                        <option value="{{ $cust->id }}" @selected((int) request('customer_id') === (int) $cust->id)>{{ $cust->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary mr-2">Analyze</button>
                <a href="{{ route('warranty.reports.claims') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>

    <div class="warranty-grid-2">
        <div class="desk-card-wrapper">
            <h5 class="mb-3 font-weight-bold">Product Breakdown</h5>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Product</th><th class="text-right">Total</th><th class="text-right">Open</th><th class="text-right">Approved</th><th class="text-right">Resolved</th></tr></thead>
                    <tbody>
                        @forelse($productBreakdown as $pb)
                            <tr>
                                <td>{{ $pb['product_name'] }}</td>
                                <td class="text-right font-weight-bold">{{ $pb['total'] }}</td>
                                <td class="text-right">{{ $pb['open'] }}</td>
                                <td class="text-right">{{ $pb['approved'] }}</td>
                                <td class="text-right">{{ $pb['resolved'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No claims recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="desk-card-wrapper">
            <h5 class="mb-3 font-weight-bold">Detailed Claim Tickets</h5>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Serial No</th><th>Product</th><th>End User</th><th>Claim Date</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($claims as $claim)
                            <tr>
                                <td><a href="{{ route('warranties.show', $claim->id) }}" class="font-weight-bold">{{ $claim->serial_number }}</a></td>
                                <td>{{ $claim->product_name }}</td>
                                <td>{{ $claim->end_user_name }}</td>
                                <td>{{ $claim->claim_date?->format('Y-m-d') ?? '—' }}</td>
                                <td><span class="{{ $claim->status_badge_class }}">{{ $claim->status_label }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No matching claims found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>
@endsection

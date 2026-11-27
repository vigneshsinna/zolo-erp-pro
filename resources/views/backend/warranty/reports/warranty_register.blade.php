@extends('backend.layout.main')
@section('title', 'Warranty Register & Expiring Soon Report')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<section class="warranty-workspace-view">
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1><i class="dripicons-document text-primary"></i> Warranty Register &amp; Expiry Report</h1>
            <span class="comm-title-badge">Audit registered certificates, upcoming expiries, and retailer traceability</span>
        </div>
        <ul class="comm-nav-pills">
            <li><a class="nav-link active" href="{{ route('warranty.reports.register') }}">Register &amp; Expiry</a></li>
            <li><a class="nav-link" href="{{ route('warranty.reports.claims') }}">Claims &amp; TAT</a></li>
            <li><a class="nav-link" href="{{ route('warranty.reports.periodic_billing') }}">Periodic Billing</a></li>
        </ul>
        <div class="comm-actions">
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="btn btn-outline-secondary btn-action-pill"><i class="dripicons-download"></i> CSV</a>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'excel']) }}" class="btn btn-outline-primary btn-action-pill"><i class="dripicons-document"></i> Excel</a>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'pdf']) }}" class="btn btn-primary btn-action-pill"><i class="dripicons-export"></i> PDF</a>
            <button type="button" onclick="window.print()" class="btn btn-secondary btn-action-pill"><i class="dripicons-print"></i> Print</button>
        </div>
    </div>

    <div class="kpi-summary-strip d-print-none">
        <div class="kpi-card">
            <div><div class="kpi-label">TOTAL REGISTERED</div><div class="kpi-number">{{ number_format($summary['total']) }}</div></div>
            <div class="z-icon-tile z-tone-primary"><i class="dripicons-stack u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">CURRENTLY ACTIVE</div><div class="kpi-number text-success">{{ number_format($summary['active']) }}</div></div>
            <div class="z-icon-tile z-tone-success"><i class="dripicons-checkmark u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">EXPIRING IN 30 DAYS</div><div class="kpi-number text-warning">{{ number_format($summary['expiring_30']) }}</div></div>
            <div class="z-icon-tile z-tone-warning"><i class="dripicons-clock u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">EXPIRED</div><div class="kpi-number text-danger">{{ number_format($summary['expired']) }}</div></div>
            <div class="z-icon-tile z-tone-danger"><i class="dripicons-warning u-fs-18px"></i></div>
        </div>
    </div>

    <div class="desk-filter-card d-print-none">
        <form method="GET" action="{{ route('warranty.reports.register') }}" class="row g-2 align-items-end">
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">From Date</label>
                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ request('date_from') }}">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">To Date</label>
                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ request('date_to') }}">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Status / Expiry</label>
                <select name="status" class="form-control form-control-sm">
                    <option value="all">All Statuses</option>
                    <option value="active" @selected(request('status') === 'active')>Active</option>
                    <option value="expiring_30" @selected(request('status') === 'expiring_30')>Expiring in 30 Days</option>
                    <option value="expiring_60" @selected(request('status') === 'expiring_60')>Expiring in 60 Days</option>
                    <option value="expiring_90" @selected(request('status') === 'expiring_90')>Expiring in 90 Days</option>
                    <option value="expired" @selected(request('status') === 'expired')>Expired</option>
                    <option value="under_claim" @selected(request('status') === 'under_claim')>Under Claim</option>
                    <option value="resolved" @selected(request('status') === 'resolved')>Resolved</option>
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Category</label>
                <select name="category_id" class="form-control form-control-sm">
                    <option value="">All Categories</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat->id }}" @selected((int) request('category_id') === (int) $cat->id)>{{ $cat->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Retailer</label>
                <select name="customer_id" class="form-control form-control-sm">
                    <option value="">All Retailers</option>
                    @foreach($customers as $cust)
                        <option value="{{ $cust->id }}" @selected((int) request('customer_id') === (int) $cust->id)>{{ $cust->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary mr-2">Run Report</button>
                <a href="{{ route('warranty.reports.register') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>

    <div class="desk-card-wrapper">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th>Serial No</th>
                        <th>Product</th>
                        <th>Category</th>
                        <th>Retailer (Store)</th>
                        <th>End User</th>
                        <th>Order / Ref</th>
                        <th>Purchase Date</th>
                        <th>Expiry Date</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <td class="font-weight-bold"><a href="{{ route('warranties.show', $row->id) }}">{{ $row->serial_number }}</a></td>
                            <td>{{ $row->product_name }}</td>
                            <td>{{ $row->category?->name ?? '—' }}</td>
                            <td>{{ $row->retailer_display_name }}</td>
                            <td>{{ $row->end_user_name }} @if($row->end_user_phone)<small class="text-muted">({{ $row->end_user_phone }})</small>@endif</td>
                            <td>{{ $row->sale_order_no ?: '—' }}</td>
                            <td>{{ $row->purchase_date?->format('Y-m-d') }}</td>
                            <td>{{ $row->expiry_date?->format('Y-m-d') }}</td>
                            <td><span class="{{ $row->status_badge_class }}">{{ $row->status_label }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center text-muted py-4">No warranty rows matched the selected filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
            <div class="pt-3">{{ $rows->links() }}</div>
        @endif
    </div>
</section>
@endsection

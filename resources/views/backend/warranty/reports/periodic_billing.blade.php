@extends('backend.layout.main')
@section('title', 'Consolidated Periodic Billing Summary')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<section class="warranty-workspace-view">
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1><i class="dripicons-graph-bar text-primary"></i> Consolidated Periodic Billing Report</h1>
            <span class="comm-title-badge">Daily / Monthly / Yearly breakdown splitting GST Tax Invoices vs Non-GST Estimates less Returns</span>
        </div>
        <ul class="comm-nav-pills">
            <li><a class="nav-link" href="{{ route('warranty.reports.register') }}">Register &amp; Expiry</a></li>
            <li><a class="nav-link" href="{{ route('warranty.reports.claims') }}">Claims &amp; TAT</a></li>
            <li><a class="nav-link active" href="{{ route('warranty.reports.periodic_billing') }}">Periodic Billing</a></li>
        </ul>
        <div class="comm-actions">
            <a href="{{ request()->fullUrlWithQuery(['export' => 'excel']) }}" class="btn btn-outline-primary btn-action-pill"><i class="dripicons-document"></i> Excel</a>
            <a href="{{ request()->fullUrlWithQuery(['export' => 'pdf']) }}" class="btn btn-outline-primary btn-action-pill"><i class="dripicons-export"></i> PDF</a>
            <a href="{{ request()->fullUrlWithQuery(['print' => 1]) }}" target="_blank" class="btn btn-primary btn-action-pill"><i class="dripicons-print"></i> Printable Summary</a>
        </div>
    </div>

    <div class="kpi-summary-strip d-print-none">
        <div class="kpi-card">
            <div><div class="kpi-label">GST INVOICES</div><div class="kpi-number text-primary">{{ number_format($totals['gst_total'], 2) }}</div><div class="kpi-subtext">Tax: {{ number_format($totals['gst_tax'], 2) }}</div></div>
            <div class="z-icon-tile z-tone-primary"><i class="dripicons-document u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">ESTIMATE / NON-GST</div><div class="kpi-number text-info">{{ number_format($totals['estimate_total'], 2) }}</div></div>
            <div class="z-icon-tile z-tone-info"><i class="dripicons-tag u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">RETURNS DEDUCTED</div><div class="kpi-number text-danger">{{ number_format($totals['returns_total'], 2) }}</div></div>
            <div class="z-icon-tile z-tone-danger"><i class="dripicons-return u-fs-18px"></i></div>
        </div>
        <div class="kpi-card">
            <div><div class="kpi-label">NET BILLABLE</div><div class="kpi-number text-success">{{ number_format($totals['net_total'], 2) }}</div><div class="kpi-subtext">{{ $totals['bill_count'] }} bills</div></div>
            <div class="z-icon-tile z-tone-success"><i class="dripicons-wallet u-fs-18px"></i></div>
        </div>
    </div>

    <div class="desk-filter-card d-print-none">
        <form method="GET" action="{{ route('warranty.reports.periodic_billing') }}" class="row g-2 align-items-end">
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Period Mode</label>
                <select name="mode" class="form-control form-control-sm">
                    <option value="daily" @selected($mode === 'daily')>Daily</option>
                    <option value="monthly" @selected($mode === 'monthly')>Monthly</option>
                    <option value="yearly" @selected($mode === 'yearly')>Yearly</option>
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Start Date</label>
                <input type="date" name="start_date" class="form-control form-control-sm" value="{{ $startDate }}">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">End Date</label>
                <input type="date" name="end_date" class="form-control form-control-sm" value="{{ $endDate }}">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Customer Group</label>
                <select name="customer_group_id" class="form-control form-control-sm">
                    <option value="">All Groups</option>
                    @foreach($customerGroups as $cg)
                        <option value="{{ $cg->id }}" @selected((int) $customerGroupId === (int) $cg->id)>{{ $cg->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Customer / Retailer</label>
                <select name="customer_id" class="form-control form-control-sm">
                    <option value="">All Customers</option>
                    @foreach($customers as $cust)
                        <option value="{{ $cust->id }}" @selected((int) $customerId === (int) $cust->id)>{{ $cust->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <button type="submit" class="btn btn-sm btn-primary btn-block">Generate</button>
            </div>
        </form>
    </div>

    <div class="desk-card-wrapper">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th>Period ({{ ucfirst($mode) }})</th>
                        <th class="text-right">GST Bills</th>
                        <th class="text-right">GST Total</th>
                        <th class="text-right">Est / Non-GST Bills</th>
                        <th class="text-right">Estimate Total</th>
                        <th class="text-right">Returns</th>
                        <th class="text-right">Net Billable</th>
                        <th class="text-right">Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $r)
                        <tr>
                            <td class="font-weight-bold">{{ $r['period'] }}</td>
                            <td class="text-right">{{ $r['gst_count'] }}</td>
                            <td class="text-right">{{ number_format($r['gst_total'], 2) }}</td>
                            <td class="text-right">{{ $r['estimate_count'] }}</td>
                            <td class="text-right">{{ number_format($r['estimate_total'], 2) }}</td>
                            <td class="text-right text-danger">{{ number_format($r['returns_total'], 2) }}</td>
                            <td class="text-right font-weight-bold text-primary">{{ number_format($r['net_total'], 2) }}</td>
                            <td class="text-right text-success">{{ number_format($r['paid_total'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4">No billing records matched the selected period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</section>
@endsection

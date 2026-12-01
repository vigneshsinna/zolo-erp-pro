@extends('backend.layout.main')
@section('title', 'Warranty & Claims Register')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<x-error-message key="not_permitted" />
<x-success-message key="message" />

<section class="warranty-workspace-view">
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1><i class="dripicons-checkmark text-primary"></i> Warranty &amp; Claims Command Center</h1>
            <span class="comm-title-badge"><i class="dripicons-user"></i> End-User Manufacturer Warranties &bull; B2B Retailer Traceability</span>
        </div>
        <div class="comm-actions">
            <a href="{{ route('warranty.settings') }}" class="btn btn-outline-secondary btn-action-pill">
                <i class="dripicons-gear"></i> Settings
            </a>
            <a href="{{ route('warranty.reports.register') }}" class="btn btn-outline-secondary btn-action-pill">
                <i class="dripicons-graph-bar"></i> Reports
            </a>
            <a href="{{ route('warranties.create') }}" class="btn btn-primary btn-action-pill">
                <i class="dripicons-plus"></i> Register Warranty
            </a>
        </div>
    </div>

    @if(!($config->warranty_enabled ?? false))
        <div class="alert alert-warning d-flex align-items-center justify-content-between mb-3">
            <span><i class="dripicons-warning mr-1"></i> Warranty module is currently turned off for this company. Existing warranty records remain viewable.</span>
            <a href="{{ route('warranty.settings') }}" class="btn btn-sm btn-warning">Enable in Warranty Settings</a>
        </div>
    @endif

    <!-- KPI Summary Strip -->
    <div class="kpi-summary-strip d-print-none">
        <div class="kpi-card">
            <div>
                <div class="kpi-label">ACTIVE WARRANTIES</div>
                <div class="kpi-number text-success">{{ number_format($stats['total_active']) }}</div>
                <div class="kpi-subtext">Valid active coverage</div>
            </div>
            <div class="z-icon-tile z-tone-success">
                <i class="dripicons-checkmark u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">EXPIRING IN 30 DAYS</div>
                <div class="kpi-number text-warning">{{ number_format($stats['expiring_soon']) }}</div>
                <div class="kpi-subtext">Upcoming renewals</div>
            </div>
            <div class="z-icon-tile z-tone-warning">
                <i class="dripicons-clock u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">OPEN CLAIMS</div>
                <div class="kpi-number text-danger">{{ number_format($stats['under_claim']) }}</div>
                <div class="kpi-subtext">Pending inspection / decision</div>
            </div>
            <div class="z-icon-tile z-tone-danger">
                <i class="dripicons-warning u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">RESOLVED CLAIMS</div>
                <div class="kpi-number text-primary">{{ number_format($stats['resolved']) }}</div>
                <div class="kpi-subtext">Completed replacements / repairs</div>
            </div>
            <div class="z-icon-tile z-tone-primary">
                <i class="dripicons-thumbs-up u-fs-18px"></i>
            </div>
        </div>
    </div>

    <!-- Filter Card -->
    <div class="desk-filter-card d-print-none">
        <form method="GET" action="{{ route('warranties.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Search (Serial / End-User / Phone)</label>
                <input type="text" name="search" class="form-control form-control-sm" value="{{ request('search') }}" placeholder="Serial, name, phone, batch...">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Order / Lab Ref</label>
                <input type="text" name="order_no" class="form-control form-control-sm" value="{{ request('order_no') }}" placeholder="Invoice / PO / Lab No">
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Status</label>
                <select name="status" class="form-control form-control-sm">
                    <option value="all" @selected(request('status', 'all') === 'all')>All Statuses</option>
                    <option value="active" @selected(request('status') === 'active')>Active</option>
                    <option value="expiring_30" @selected(request('status') === 'expiring_30')>Expiring (30d)</option>
                    <option value="expired" @selected(request('status') === 'expired')>Expired</option>
                    <option value="under_claim" @selected(request('status') === 'under_claim')>Under Claim</option>
                    <option value="approved" @selected(request('status') === 'approved')>Approved</option>
                    <option value="rejected" @selected(request('status') === 'rejected')>Rejected</option>
                    <option value="resolved" @selected(request('status') === 'resolved')>Resolved</option>
                    <option value="void" @selected(request('status') === 'void')>Void</option>
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label class="small text-muted font-weight-bold mb-1">Retailer / Billed Party</label>
                <select name="customer_id" class="form-control form-control-sm">
                    <option value="">All Retailers</option>
                    @foreach($customers as $cust)
                        <option value="{{ $cust->id }}" @selected((int) request('customer_id') === (int) $cust->id)>{{ $cust->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 mb-2 d-flex align-items-end gap-2">
                <button type="submit" class="btn btn-sm btn-primary mr-2"><i class="dripicons-search"></i> Filter</button>
                <a href="{{ route('warranties.index') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>

    <!-- Warranty Register Table -->
    <div class="desk-card-wrapper">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th>Serial No.</th>
                        <th>End User (Beneficiary)</th>
                        <th>Retailer / Dealer</th>
                        <th>Product</th>
                        <th>Order / Ref</th>
                        <th>Purchase Date</th>
                        <th>Expiry Date</th>
                        <th>Status</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($warranties as $item)
                        <tr>
                            <td class="font-weight-bold text-primary">
                                <a href="{{ route('warranties.show', $item->id) }}">{{ $item->serial_number }}</a>
                                @if($item->lab_no)
                                    <div class="small text-muted">{{ $config->lab_no_label ?: 'Ref' }}: {{ $item->lab_no }}</div>
                                @endif
                            </td>
                            <td>
                                <div class="font-weight-bold">{{ $item->end_user_name }}</div>
                                @if($item->end_user_phone)
                                    <div class="small text-muted">{{ $item->end_user_phone }}</div>
                                @endif
                            </td>
                            <td>{{ $item->retailer_display_name }}</td>
                            <td>
                                <div>{{ $item->product_name }}</div>
                                @if($item->category)
                                    <span class="badge badge-light border">{{ $item->category->name }}</span>
                                @endif
                            </td>
                            <td>{{ $item->sale_order_no ?: ($item->sale?->reference_no ?: '—') }}</td>
                            <td>{{ $item->purchase_date?->format('Y-m-d') }}</td>
                            <td>
                                <div>{{ $item->expiry_date?->format('Y-m-d') }}</div>
                                <div class="small text-muted">{{ $item->warranty_months }} mo</div>
                            </td>
                            <td><span class="{{ $item->status_badge_class }}">{{ $item->status_label }}</span></td>
                            <td class="text-right text-nowrap">
                                <a href="{{ route('warranties.show', $item->id) }}" class="btn btn-sm btn-outline-primary" title="View & Manage Claims"><i class="dripicons-preview"></i></a>
                                <a href="{{ route('warranties.print_card', $item->id) }}" target="_blank" class="btn btn-sm btn-outline-secondary" title="Print Warranty Card"><i class="dripicons-print"></i></a>
                                <a href="{{ route('warranties.edit', $item->id) }}" class="btn btn-sm btn-outline-info" title="Edit"><i class="dripicons-document-edit"></i></a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center text-muted py-4">No warranty registrations found matching the selected filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($warranties->hasPages())
            <div class="pt-3">
                {{ $warranties->links() }}
            </div>
        @endif
    </div>
</section>
@endsection

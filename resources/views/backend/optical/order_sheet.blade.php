@extends('backend.layout.main')

@push('css')
<link rel="stylesheet" href="{{ asset('css/pages/optical-order-sheet.css') }}?v={{ filemtime(public_path('css/pages/optical-order-sheet.css')) }}">
@endpush

@section('content')
<div class="oos-page">
    <div class="oos-command-bar d-print-none">
        <div class="oos-command-title">
            <div class="z-icon-tile z-tone-primary">
                <i class="dripicons-list u-fs-18px"></i>
            </div>
            <div>
                <h1>Fast Optical Order Sheet</h1>
                <p>Live phone order intake &middot; Brand, Eye (RE/LE), SPH, CYL, AXIS (&deg;), ADD &middot; Instant offline auto-save</p>
            </div>
        </div>
        <div class="oos-command-actions">
            <span id="oos-autosave-status" class="oos-autosave-pill" aria-live="polite">Auto-save ON</span>
            <a href="{{ route('sales.index', ['orders' => 1]) }}" class="btn btn-sm btn-outline-light">
                <i class="dripicons-document mr-1"></i> Sales Orders
            </a>
            <button type="button" id="oos-add-row" class="btn btn-sm btn-outline-light">
                <i class="dripicons-plus mr-1"></i> Add Order <span class="oos-shortcut-pill">Alt+N</span>
            </button>
            @if($canCreate)
                <button type="button" id="oos-btn-create" class="btn btn-sm btn-primary oos-submit-btn">
                    <i class="dripicons-checkmark mr-1"></i> Create Order(s) <span class="oos-shortcut-pill">Ctrl+Enter</span>
                </button>
                @if($labReceiptEnabled)
                    <button type="button" id="oos-btn-create-print" class="btn btn-sm btn-success oos-submit-btn">
                        <i class="dripicons-print mr-1"></i> Create &amp; Print Lab
                    </button>
                @endif
            @endif
        </div>
    </div>

    <div id="oos-result-banner" class="oos-result-banner d-none"></div>
    <div id="oos-alert-box" class="oos-result-banner d-none"></div>

    <div class="desk-filter-card oos-filter-card d-print-none">
        <div class="oos-filter-grid">
            <div class="oos-filter-field">
                <label for="oos-date">Order Date</label>
                <input type="date" id="oos-date" class="form-control form-control-sm" value="{{ $businessDate }}">
            </div>
            <div class="oos-filter-field">
                <label for="oos-warehouse">Warehouse / Branch</label>
                <select id="oos-warehouse" class="form-control form-control-sm">
                    @foreach($warehouses as $wh)
                        <option value="{{ $wh->id }}" {{ (int) $wh->id === (int) $defaultWarehouseId ? 'selected' : '' }}>{{ $wh->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="oos-filter-field">
                <label for="oos-group-by">Order Creation Mode</label>
                <select id="oos-group-by" class="form-control form-control-sm">
                    <option value="order">1 Sales Order per Row</option>
                    <option value="customer">Group Same Customer into 1 Order</option>
                </select>
            </div>
            @if($labReceiptEnabled)
                <label class="oos-filter-toggle" for="oos-auto-lab">
                    <input type="checkbox" id="oos-auto-lab" {{ $labAutoOnCreate ? 'checked' : '' }}>
                    <span>Auto-assign {{ $labLabel }}</span>
                    @if($nextLabPreview)
                        <span class="badge badge-light">Next: {{ $nextLabPreview }}</span>
                    @endif
                </label>
            @endif
            <input type="hidden" id="oos-idempotency-key" value="{{ $idempotencySeed }}">
        </div>
    </div>

    <div class="desk-card-wrapper oos-sheet-card">
        <div class="oos-hints-bar d-print-none">
            <div class="oos-hints-group">
                <span><kbd>Enter</kbd> next / new row</span>
                <span><kbd>Alt+N</kbd> add order</span>
                <span><kbd>Ctrl+D</kbd> copy RE&rarr;LE</span>
                <span><kbd>Ctrl+Enter</kbd> create orders</span>
                <span>Shorthand: <code>-200</code>&rarr;<code>-2.00</code>, <code>200</code>&rarr;<code>+2.00</code>, <code>pl</code>&rarr;<code>0.00</code></span>
            </div>
            <div class="oos-hints-group">
                <span>Single eye = <strong>0.5P</strong> &middot; Both eyes = <strong>1.0P</strong></span>
            </div>
        </div>

        <div class="oos-table-wrap">
            <table class="table table-sm oos-table" id="oos-table">
                <thead>
                    <tr>
                        <th class="oos-col-ord">Ord</th>
                        <th class="oos-col-customer">Customer / Shop *</th>
                        <th class="oos-col-brand">Brand</th>
                        <th class="oos-col-type">Type</th>
                        <th class="oos-col-product">Lens / Product *</th>
                        <th class="oos-col-eye">Eye</th>
                        <th class="oos-col-rx text-center">SPH</th>
                        <th class="oos-col-rx text-center">CYL</th>
                        <th class="oos-col-axis text-center">AXIS &deg;</th>
                        <th class="oos-col-rx text-center">ADD</th>
                        <th class="oos-col-qty text-center">Qty (P)</th>
                        <th class="oos-col-spec">SRC / Dia</th>
                        <th class="oos-col-rate text-right">Rate</th>
                        <th class="oos-col-disc text-right">Disc &#8377;</th>
                        <th class="oos-col-remark">Ord # / Note</th>
                        <th class="oos-col-act">Act</th>
                    </tr>
                </thead>
                <tbody id="oos-tbody"></tbody>
            </table>
        </div>

        <div class="oos-footer-bar d-print-none">
            <div class="oos-totals-strip">
                <span>Active Orders: <strong id="oos-summary-orders">0</strong></span>
                <span>Total Pairs: <strong id="oos-summary-pairs">0P</strong></span>
                <span>Est. Total (ex. tax): <strong id="oos-summary-total">&#8377;0.00</strong></span>
            </div>
            <div class="oos-command-actions">
                <button type="button" id="oos-btn-clear" class="btn btn-sm btn-outline-secondary">
                    <i class="dripicons-trash mr-1"></i> Clear Sheet
                </button>
                @if($canCreate)
                    <button type="button" class="btn btn-sm btn-primary oos-submit-btn" onclick="document.getElementById('oos-btn-create').click()">
                        <i class="dripicons-checkmark mr-1"></i> Create Order(s)
                    </button>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
@php
    $activeContext = request()->attributes->get(\App\Services\Platform\CompanyContext::class)
        ?? app(\App\Services\Platform\CompanyContextResolver::class)->forActor();
    $oosConfig = [
        'companyId' => $activeContext?->companyId ?? 0,
        'draftKey' => sprintf(
            'zolo_optical_order_sheet_draft_v1_c%d_b%d_u%d',
            $activeContext?->companyId ?? 0,
            $activeContext?->branchId ?? 0,
            auth()->id() ?? 0
        ),
        'prodCacheKey' => sprintf('zolo_optical_order_sheet_products_v1_c%d', $activeContext?->companyId ?? 0),
        'productsUrl' => route('commercial.optical.order_sheet.products'),
        'storeUrl' => route('commercial.optical.order_sheet.store'),
        'labLabel' => $labLabel,
        'customers' => $customers->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'city' => $c->city])->values()->all(),
        'brands' => $brands->map(fn ($b) => ['id' => $b->id, 'title' => $b->title])->values()->all(),
        'productTypes' => collect($productTypes)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => (string) $name])->values()->all(),
    ];
@endphp
<script>
window.OPTICAL_ORDER_SHEET = @json($oosConfig);
</script>
<script src="{{ asset('js/optical-order-sheet.js') }}?v={{ filemtime(public_path('js/optical-order-sheet.js')) }}"></script>
@endpush

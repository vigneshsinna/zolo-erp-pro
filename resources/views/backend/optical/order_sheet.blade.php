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
                <p>Live phone order intake with Brand, Eye (RE/LE), SPH, CYL, AXIS (°), ADD &amp; one-click Sales Order creation</p>
            </div>
        </div>
        <div class="oos-command-actions">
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

    <div class="desk-filter-card d-print-none">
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

    <div class="desk-card-wrapper">
        <div class="oos-hints-bar d-print-none">
            <span><kbd>Enter</kbd> next field / new order row</span>
            <span><kbd>Alt+N</kbd> add order</span>
            <span><kbd>Ctrl+D</kbd> copy RE power &rarr; LE</span>
            <span><kbd>Ctrl+Enter</kbd> create orders</span>
            <span>Shorthand: <code>-200</code> &rarr; <code>-2.00</code>, <code>200</code> &rarr; <code>+2.00</code>, <code>pl</code> &rarr; <code>0.00</code></span>
            <span>Single eye = <strong>0.5P</strong> (half rate) &middot; Both eyes = <strong>1.0P</strong></span>
        </div>

        <div class="oos-table-wrap">
            <table class="table table-sm oos-table" id="oos-table">
                <thead>
                    <tr>
                        <th class="text-center">Ord #</th>
                        <th>Customer / Shop *</th>
                        <th>Brand</th>
                        <th>Lens Type / Product *</th>
                        <th class="text-center">Eye</th>
                        <th class="text-center">SPH</th>
                        <th class="text-center">CYL</th>
                        <th class="text-center">AXIS (&deg;)</th>
                        <th class="text-center">ADD</th>
                        <th class="text-center">Qty (P)</th>
                        <th>SRC/UNC &amp; Dia</th>
                        <th class="text-right">Pair Rate</th>
                        <th class="text-right">Disc &#8377;</th>
                        <th>Party Ord # / Remark</th>
                        <th class="text-center">Actions</th>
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

    <div class="desk-card-wrapper oos-recent-card">
        <div class="p-3 border-bottom d-flex align-items-center justify-content-between">
            <strong><i class="dripicons-clock mr-1"></i> Recent Sales Orders</strong>
            <span class="badge badge-secondary">{{ $recentOrders->count() }} shown</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th>SO Reference</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Party Ord #</th>
                        @if($labReceiptEnabled)
                            <th>{{ $labLabel }}</th>
                        @endif
                        <th class="text-center">Lines</th>
                        <th>Status</th>
                        <th class="text-right">Print</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentOrders as $order)
                        @php
                            $attrs = is_array($order->attributes_json ?? null) ? $order->attributes_json : [];
                            $partyRef = $attrs['customer_order_no'] ?? '';
                        @endphp
                        <tr>
                            <td><strong>{{ $order->reference_no }}</strong></td>
                            <td>{{ $order->business_date?->format('d-m-Y') }}</td>
                            <td>
                                {{ $order->customer?->name ?? '—' }}
                                @if(!empty($order->customer?->city))
                                    <span class="text-muted">({{ $order->customer->city }})</span>
                                @endif
                            </td>
                            <td>{{ $partyRef !== '' ? $partyRef : ($order->note ?: '—') }}</td>
                            @if($labReceiptEnabled)
                                <td>
                                    @if(!empty($order->lab_no))
                                        <span class="badge badge-warning">{{ $order->lab_no }}</span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            @endif
                            <td class="text-center">{{ $order->items->count() }}</td>
                            <td><span class="badge badge-primary">{{ ucfirst((string) $order->status) }}</span></td>
                            <td class="text-right">
                                @if($labReceiptEnabled)
                                    <a href="{{ route('sale.lab_receipt', ['id' => $order->id, 'order' => 1]) }}" target="_blank" class="btn btn-sm btn-outline-secondary oos-mini-btn">
                                        <i class="dripicons-print"></i> Lab Sticker
                                    </a>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $labReceiptEnabled ? 8 : 7 }}" class="text-center text-muted py-3">
                                No sales orders yet. Use the sheet above to create your first optical order.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('scripts')
@php
    $oosConfig = [
        'productsUrl' => route('commercial.optical.order_sheet.products'),
        'storeUrl' => route('commercial.optical.order_sheet.store'),
        'labLabel' => $labLabel,
        'customers' => $customers->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'city' => $c->city])->values()->all(),
        'brands' => $brands->map(fn ($b) => ['id' => $b->id, 'title' => $b->title])->values()->all(),
    ];
@endphp
<script>
window.OPTICAL_ORDER_SHEET = @json($oosConfig);
</script>
<script src="{{ asset('js/optical-order-sheet.js') }}?v={{ filemtime(public_path('js/optical-order-sheet.js')) }}"></script>
@endpush

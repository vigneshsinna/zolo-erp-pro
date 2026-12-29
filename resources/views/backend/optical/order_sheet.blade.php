@extends('backend.layout.main')

@push('css')
<link rel="stylesheet" href="{{ asset('css/pages/optical-order-sheet.css') }}?v={{ filemtime(public_path('css/pages/optical-order-sheet.css')) }}">
@endpush

@section('content')
<div class="oos-page">
    <dialog class="z-dialog" id="z-sheet-layout" aria-labelledby="z-layout-title">
        <form method="dialog">
            <h2 id="z-layout-title">Order sheet layout</h2>
            <label>Customer and brand width <input type="range" min="120" max="400" step="10" data-z-width="customer"></label>
            <label>Lens and type width <input type="range" min="120" max="400" step="10" data-z-width="product"></label>
            <label>Reference and notes width <input type="range" min="100" max="320" step="10" data-z-width="remark"></label>
            <div class="d-flex flex-wrap align-items-center justify-content-between">
                <button type="button" class="btn btn-secondary" data-z-density aria-pressed="false">Compact</button>
                <button type="button" class="btn btn-secondary" id="z-reset-widths">Auto widths</button>
                <button class="btn btn-primary">Done</button>
            </div>
        </form>
    </dialog>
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
            @if(!empty($intakeReady) && $canCreate)
                <button type="button" id="oos-btn-ai-import" class="btn btn-sm btn-outline-light" data-toggle="modal" data-target="#oos-intake-modal">
                    <i class="dripicons-camera mr-1"></i> AI Import / WhatsApp
                    <span id="oos-queue-badge" class="badge badge-warning ml-1 {{ ($pendingIntakeCount ?? 0) > 0 ? '' : 'd-none' }}">{{ $pendingIntakeCount ?? 0 }}</span>
                </button>
            @endif
            <a href="{{ route('sales.index', ['orders' => 1]) }}" class="btn btn-sm btn-outline-light">
                <i class="dripicons-document mr-1"></i> Sales Orders
            </a>
            <button type="button" class="btn btn-sm btn-outline-light" id="z-sheet-settings" aria-haspopup="dialog">Layout</button>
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
    <div id="oos-source-strip" class="oos-source-strip desk-card-wrapper d-none d-print-none">
        <div class="oos-source-strip-inner">
            <div id="oos-source-media" class="oos-source-media"></div>
            <div class="oos-source-info">
                <div class="oos-source-title">
                    <strong id="oos-source-label">Imported Draft</strong>
                    <span id="oos-source-meta" class="badge badge-light ml-2"></span>
                </div>
                <div id="oos-source-transcript" class="oos-source-transcript d-none"></div>
            </div>
            <button type="button" id="oos-source-close" class="btn btn-sm btn-outline-secondary oos-mini-btn">Hide Preview</button>
        </div>
    </div>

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
                        <th class="oos-col-product">Lens / Product</th>
                        <th class="oos-col-eye">Eye</th>
                        <th class="oos-col-rx text-center">SPH</th>
                        <th class="oos-col-rx text-center">CYL</th>
                        <th class="oos-col-axis text-center">AXIS &deg;</th>
                        <th class="oos-col-rx text-center">ADD</th>
                        <th class="oos-col-qty text-center">Pair?</th>
                        <th class="oos-col-spec">SRC / Dia</th>
                        <th class="oos-col-rate text-right">Rate</th>
                        <th class="oos-col-disc text-right">Disc &#8377;</th>
                        <th class="oos-col-costs">Costs / GST</th>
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
                <span>Est. GST: <strong id="oos-summary-gst">&#8377;0.00</strong></span>
                <span>Est. Total: <strong id="oos-summary-total">&#8377;0.00</strong></span>
            </div>
            <div class="oos-command-actions">
                <button type="button" id="oos-btn-clear" class="btn btn-sm btn-outline-danger">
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

@if(!empty($intakeReady) && $canCreate)
<div class="modal fade text-left" id="oos-intake-modal" tabindex="-1" role="dialog" aria-labelledby="oosIntakeModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header oos-modal-header">
                <h5 class="modal-title" id="oosIntakeModalTitle">
                    <i class="dripicons-camera mr-1"></i> AI Optical Intake &amp; WhatsApp Queue
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div class="oos-intake-upload-box mb-3">
                    <div class="row align-items-end">
                        <div class="col-md-5 mb-2 mb-md-0">
                            <label for="oos-intake-file" class="oos-intake-label">Photo / PDF Sheet / Voice Note</label>
                            <input type="file" id="oos-intake-file" class="form-control form-control-sm" accept="image/*,.pdf,audio/*,.ogg,.mp3,.wav,.mpeg,.m4a,.opus">
                        </div>
                        <div class="col-md-4 mb-2 mb-md-0">
                            <label for="oos-intake-provider" class="oos-intake-label">AI Model Tier</label>
                            <select id="oos-intake-provider" class="form-control form-control-sm">
                                <option value="auto">Auto (Best Configured)</option>
                                @foreach($aiProviders ?? [] as $prov)
                                    <option value="{{ $prov['key'] }}" {{ empty($prov['configured']) ? 'disabled' : '' }}>
                                        {{ $prov['label'] }}{{ empty($prov['configured']) ? ' — Key missing' : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="button" id="oos-btn-extract" class="btn btn-sm btn-primary btn-block">
                                <i class="dripicons-upload mr-1"></i> Extract Rows
                            </button>
                        </div>
                    </div>
                    <div id="oos-intake-status" class="oos-intake-status mt-2 d-none"></div>
                    <div class="oos-intake-note mt-2">
                        Supports handwritten order sheets (JPG/PNG/PDF) and Malayalam/Tamil/English WhatsApp voice notes (OGG/MP3/WAV/MPEG). Extracted rows always open in the Order Sheet for quick review before creating Sales Orders.
                    </div>
                </div>

                <div class="d-flex align-items-center justify-content-between mb-2">
                    <strong class="oos-intake-section-title">Pending Queue (WhatsApp &amp; Uploads)</strong>
                    <button type="button" id="oos-btn-refresh-queue" class="btn btn-sm btn-outline-secondary oos-mini-btn">
                        <i class="dripicons-clockwise mr-1"></i> Refresh
                    </button>
                </div>
                <div id="oos-queue-list" class="oos-queue-list">
                    <div class="text-muted text-center py-3">Click Refresh or open this dialog to load pending queue items.</div>
                </div>
            </div>
        </div>
    </div>
</div>
@endif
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
        'intakeExtractUrl' => route('commercial.optical.order_sheet.intake.extract'),
        'intakeQueueUrl' => route('commercial.optical.order_sheet.intake.queue'),
        'intakeDismissUrl' => route('commercial.optical.order_sheet.intake.dismiss', ['id' => '__ID__']),
        'intakeConvertedUrl' => route('commercial.optical.order_sheet.intake.converted', ['id' => '__ID__']),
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

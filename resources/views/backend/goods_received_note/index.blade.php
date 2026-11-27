@extends('backend.layout.main') 

@section('content')
<x-success-message key="message" />
<x-error-message key="not_permitted" />

@include('backend.partials.document-entry-layout')
<script>
    document.documentElement.classList.add('commercial-screen-lock');
    document.body.classList.add('commercial-screen-lock');
</script>
<div id="comm-progress-bar"></div>

<section class="commercial-workspace-view material-document-workspace">
    <div class="alert alert-danger" id="material-document-error" role="alert" style="display:none"></div>
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <!-- Top Command Bar -->
    <div class="comm-command-bar">
        <div class="comm-title-group">
            <h1><i class="dripicons-download text-primary"></i> Supplier GRN <small class="text-muted u-fs-60pct u-fw-500">{{ __('Goods Received Note') }} Command Center · goods from supplier before bill</small></h1>
            <span class="comm-title-badge"><i class="dripicons-import"></i> Inbound Material Receipt</span>
        </div>
        <ul class="comm-nav-pills">
            <li><a class="nav-link active" href="#desk-bill-list-panel" id="material-list-link"><i class="dripicons-list"></i> {{ __('All GRNs') }}</a></li>
            <li><a class="nav-link" href="{{ route('purchases.index') }}"><i class="dripicons-card"></i> Purchase Bills</a></li>
            @if(config('operations.enabled') && in_array('operations.job_work', app(\App\Services\Platform\CapabilityService::class)->forNavigation(), true))
            <li><a class="nav-link" href="{{ url('/operations/job-work') }}" title="Material coming back from a job worker is received as a Job Work GRN on its Material DC, not here."><i class="dripicons-network-3"></i> From a job worker? Job Work</a></li>
            @endif
        </ul>
        <div class="comm-actions d-flex align-items-center u-gap-6px">
            <button type="button" class="cc-fields-toggle-btn" data-bill-fields-trigger="grn" aria-expanded="false" title="Choose which fields stay visible above the items table">
                <i class="dripicons-toggles" aria-hidden="true"></i>
                <span>Fields</span>
                <span class="badge badge-light cc-fields-count-badge" data-bill-fields-count></span>
            </button>
            <button type="button" class="btn btn-primary py-1 px-3 u-bg-primary u-bc-primary u-c-xffffff" id="toggle-drawer-btn" title="Toggle GRN List Panel">
                <i class="dripicons-view-list"></i> GRN list
            </button>
        </div>
    </div>

    @include('backend.partials.document-draft-tabs', ['draftLabel' => 'goods receipt', 'draftKey' => 'Alt+F12'])

    <!-- 2-Column Command Center Grid: Main Entry Workspace + Side GRN List Panel -->
    <div class="comm-split-grid" id="comm-split-grid">
        <!-- Main: GRN Entry Workspace -->
        <div class="comm-entry-workspace" id="comm-entry-workspace">
            <form id="grn-entry-form" method="POST" action="{{ route('goods-received-notes.store') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="_method" id="form-method" value="POST">
                <input type="hidden" name="grn_id" id="edit-grn-id" value="">

                <!-- Header Strip Card -->
                <div class="entry-header-card">
                    <div class="entry-header-top d-flex align-items-center justify-content-between mb-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="entry-breadcrumb" id="entry-breadcrumb">Home / Buying / Supplier GRN / New</span>
                            <span class="badge badge-light-primary px-2 py-1 ml-2 u-fw-600 u-fs-11px u-bg-primary-soft u-c-primary u-b-1px-solid-primary-text u-r-4px" id="status-pill">Draft GRN</span>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                        </div>
                    </div>

                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <div class="entry-doc-icon"><i class="dripicons-download u-c-primary u-fs-20px"></i></div>
                            <h2 class="entry-title mb-0 u-fs-17px u-fw-700 u-c-text" id="entry-title-text">New Supplier GRN</h2>
                        </div>
                    </div>
                </div>

                @include('backend.partials.bill-fields-toggle-card', [
                    'scope' => 'grn',
                    'title' => 'Customize Supplier GRN Header Fields',
                ])

                <!-- Primary Fields Form Row -->
                <div class="entry-fields-card has-field-customization mt-2" data-bill-fields-container="grn">
                    <div class="row gx-2 gy-2">
                        <div class="col-md-2 col-sm-6" data-bill-field="grn_no" data-bill-field-label="GRN No" data-bill-group="Document & Supplier">
                            <div class="comm-field">
                                <label for="grn_no">GRN No <span class="text-danger">*</span></label>
                                <input type="text" name="grn_no" id="grn_no" class="form-control form-control-sm" placeholder="Auto / GRN-..." value="">
                                <small class="text-muted u-fs-10px">Leave blank for auto-numbering</small>
                            </div>
                        </div>

                        <div class="col-md-2 col-sm-6" data-bill-field="grn_date" data-bill-field-label="GRN Date" data-bill-group="Document & Supplier">
                            <div class="comm-field">
                                <label for="grn_date">GRN Date <span class="text-danger">*</span></label>
                                <input type="date" name="grn_date" id="grn_date" class="form-control form-control-sm" value="{{ date('Y-m-d') }}" required>
                            </div>
                        </div>

                        <div class="col-md-3 col-sm-6" data-bill-field="supplier_id" data-bill-field-label="Supplier *" data-bill-group="Document & Supplier" data-bill-required="1">
                            <div class="comm-field">
                                <div class="d-flex justify-content-between align-items-center">
                                    <label for="supplier_id">Supplier <span class="text-danger">*</span></label>
                                    <a href="javascript:void(0)" class="text-primary font-weight-bold u-fs-11px" id="btn-quick-supplier">+ New</a>
                                </div>
                                <select name="supplier_id" id="supplier_id" class="form-control form-control-sm" required>
                                    <option value="">Choose Supplier...</option>
                                    @foreach($lims_supplier_list as $sup)
                                        <option value="{{ $sup->id }}" data-city="{{ $sup->city }}" data-address="{{ $sup->address }}">{{ $sup->name }} ({{ $sup->phone_number }})</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-2 col-sm-6" data-bill-field="warehouse_id" data-bill-field-label="{{ \App\Services\Industry\IndustryProfileService::label('warehouse', 'Warehouse') }}" data-bill-group="Document & Supplier">
                            <div class="comm-field">
                                <label for="warehouse_id">{{ \App\Services\Industry\IndustryProfileService::label('warehouse', 'Warehouse') }} <span class="text-danger">*</span></label>
                                <select name="warehouse_id" id="warehouse_id" class="form-control form-control-sm" required>
                                    @foreach($lims_warehouse_list as $wh)
                                        <option value="{{ $wh->id }}">{{ $wh->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3 col-sm-6" data-bill-field="purchase_type_id" data-bill-field-label="Purchase Type" data-bill-group="Logistics & Tax">
                            <div class="comm-field">
                                <label for="purchase_type_id">Purchase Type</label>
                                <select name="purchase_type_id" id="purchase_type_id" class="form-control form-control-sm">
                                    <option value="">Standard Purchase</option>
                                    @foreach($purchaseTypes as $pt)
                                        <option value="{{ $pt->id }}">{{ $pt->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="row gx-2 gy-2 mt-1">
                        <div class="col-md-3 col-sm-6" data-bill-field="agent_id" data-bill-field-label="Through Agent" data-bill-group="Logistics & Tax">
                            <div class="comm-field">
                                <label for="agent_id">Through Agent</label>
                                <select name="agent_id" id="agent_id" class="form-control form-control-sm">
                                    <option value="">Direct Receipt</option>
                                    @foreach($agents as $ag)
                                        <option value="{{ $ag->id }}">{{ $ag->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3 col-sm-6" data-bill-field="order_no" data-bill-field-label="Purchase Order No" data-bill-group="Logistics & Tax">
                            <div class="comm-field">
                                <label for="order_no">Purchase Order No</label>
                                <input type="text" name="order_no" id="order_no" class="form-control form-control-sm" placeholder="PO-10023 / Reference">
                            </div>
                        </div>

                        <div class="col-md-3 col-sm-6" data-bill-field="transport_name" data-bill-field-label="Transporter" data-bill-group="Logistics & Tax">
                            <div class="comm-field">
                                <label for="transport_name">Transporter</label>
                                <input type="text" name="transport_name" id="transport_name" class="form-control form-control-sm" placeholder="e.g. VRL Logistics, Sri Ram">
                            </div>
                        </div>

                        <div class="col-md-3 col-sm-6" data-bill-field="lr_no" data-bill-field-label="LR / Bale No" data-bill-group="Logistics & Tax">
                            <div class="comm-field">
                                <label for="lr_no">LR / Bale No</label>
                                <input type="text" name="lr_no" id="lr_no" class="form-control form-control-sm" placeholder="LR No / Consignment No">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Items Grid Section -->
                <div class="items-grid-section mt-2">
                    <div class="items-toolbar d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                        <div class="items-toolbar-left">
                            <span class="items-counter font-weight-bold u-c-text u-fs-12px" id="items-counter">ITEMS 0 line(s)</span>
                            <div class="search-box-wrapper search-box-inline">
                                <div class="input-group input-group-sm">
                                    <div class="input-group-prepend">
                                        <span class="input-group-text u-bg-surface-2 u-bc-border-strong u-c-text-muted"><i class="dripicons-search"></i></span>
                                    </div>
                                    <input type="text" id="lims_productcodeSearch" class="form-control form-control-sm" placeholder="Scan barcode / item... (Alt+I)" autocomplete="off">
                                </div>
                            </div>
                            <div class="density-segmented">
                                <button type="button" class="density-btn" data-density="compact">Compact</button>
                                <button type="button" class="density-btn active" data-density="cozy">Cozy</button>
                                <button type="button" class="density-btn" data-density="large">Large</button>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-compact" id="btn-multi-item" data-toggle="modal" data-target="#multi-item-modal">
                                <i class="dripicons-checklist"></i> Multi item
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary btn-compact" id="btn-create-item-modal" data-toggle="modal" data-target="#quick-create-item-modal">
                                <i class="dripicons-plus"></i> Create item
                            </button>
                            <button type="button" class="btn btn-sm btn-primary btn-compact u-bg-primary u-bc-primary" id="btn-add-row">
                                <i class="dripicons-plus"></i> Add row
                            </button>
                        </div>
                    </div>

                    <!-- Purple Header 10-Column Items Table -->
                    <div class="table-responsive order-table-responsive u-b-1px-solid-border u-r-6px u-ov-hidden u-bg-surface">
                        <table class="table order-table mb-0 cozy u-w-100pct" id="order-table">
                            <thead class="u-bg-primary u-c-xffffff">
                                <tr>
                                    <th class="u-w-40px u-ta-center">#</th>
                                    <th>ITEM</th>
                                    <th class="u-w-130px">PURCHASE TYPE</th>
                                    <th class="u-w-80px">UNIT</th>
                                    <th class="u-w-90px u-ta-right">COST</th>
                                    <th class="u-w-80px u-ta-right">QTY</th>
                                    <th class="u-w-100px u-ta-right">AMOUNT</th>
                                    <th class="u-w-70px u-ta-right">TAX %</th>
                                    <th class="u-w-110px u-ta-right">TOTAL</th>
                                    <th class="u-w-60px u-ta-center">ACTIONS</th>
                                </tr>
                            </thead>
                            <tbody id="order-table-body">
                                <tr class="empty-row-placeholder" id="empty-row-placeholder">
                                    <td colspan="10" class="text-center py-4 text-muted u-fs-13px">
                                        <i class="dripicons-download mr-1"></i> No items added yet. Search or scan above or click "+ Add row".
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Slide-over Drawer for Transport & Remarks -->
                <div class="comm-drawer" id="comm-drawer" hidden>
                    <div class="comm-drawer-header d-flex align-items-center justify-content-between p-3 u-bg-surface-2 u-bb-1px-solid-border">
                        <h4 class="mb-0 font-weight-bold u-fs-14px u-c-text"><i class="dripicons-truck text-primary mr-1"></i> Inward Transport & Logistics Details</h4>
                        <button type="button" class="close u-fs-18px" id="close-drawer-btn">&times;</button>
                    </div>
                    <div class="comm-drawer-body p-3">
                        <div class="form-group mb-2">
                            <label class="font-weight-bold u-fs-11px">LR Date</label>
                            <input type="date" name="lr_date" id="lr_date" class="form-control form-control-sm">
                        </div>
                        <div class="form-group mb-2">
                            <label class="font-weight-bold u-fs-11px">Remarks & Inspection Notes</label>
                            <textarea name="remarks" id="remarks" class="form-control form-control-sm" rows="3" placeholder="Condition upon receipt, carton damage, quality notes..."></textarea>
                        </div>
                    </div>
                </div>

                <!-- Hidden Financial Input Fields -->
                <input type="hidden" name="total_qty" id="input_total_qty" value="0">
                <input type="hidden" name="total_cost" id="input_total_cost" value="0">
                <input type="hidden" name="total_tax" id="input_total_tax" value="0">
                <input type="hidden" name="grand_total" id="input_grand_total" value="0">

                <!-- Fixed Bottom Summary & Action Bar -->
                <div class="entry-bottom-bar mt-3 p-2 d-flex align-items-center justify-content-between flex-wrap gap-2 u-bg-surface u-bt-1px-solid-border u-r-6px u-sh-0-2px-8px-rgba-0-0-0-0_03">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-bottom-transport">
                            <i class="dripicons-truck"></i> Transport Details
                        </button>
                    </div>

                    <div class="d-flex align-items-center gap-3">
                        <div class="summary-metric text-right">
                            <span class="text-muted u-fs-10px u-tt-uppercase">NET</span>
                            <span class="font-weight-bold ml-1 u-fs-13px u-c-text" id="disp-net">₹ 0.00</span>
                        </div>
                        <div class="summary-metric text-right">
                            <span class="text-muted u-fs-10px u-tt-uppercase">TAX</span>
                            <span class="font-weight-bold ml-1 u-fs-13px u-c-text" id="disp-tax">₹ 0.00</span>
                        </div>
                        <div class="summary-metric text-right">
                            <span class="text-muted u-fs-10px u-tt-uppercase">GRAND TOTAL</span>
                            <span class="font-weight-bold ml-1 u-fs-15px u-c-primary" id="disp-grand">₹ 0.00</span>
                        </div>

                        <div class="d-flex align-items-center gap-2 ml-3">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-discard" title="Discard Changes">
                                <i class="dripicons-trash"></i> Discard
                            </button>
                            <button type="submit" class="btn btn-sm btn-primary u-bg-primary u-bc-primary u-fw-600 u-p-6px-16px" id="btn-save">
                                <i class="dripicons-checkmark"></i> Save GRN
                            </button>
                            <button type="button" class="btn btn-sm btn-success u-fw-600" id="btn-convert-purchase" style="display:none">
                                <i class="dripicons-card"></i> Convert to Purchase
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary u-fw-600" id="btn-return-open" style="display:none" title="Send back the goods not yet billed; stock and the accrual are reversed for that quantity.">
                                <i class="dripicons-return"></i> Return to supplier
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <!-- Side GRN List Panel -->
        <div class="comm-drawer-card desk-bill-list-panel" id="desk-bill-list-panel">
            <div class="side-panel-header d-flex align-items-center justify-content-between p-2 u-bb-1px-solid-border u-bg-surface-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="font-weight-bold text-dark u-fs-13px"><i class="dripicons-download text-primary mr-1"></i> Supplier GRN list</span>
                    <span class="badge badge-secondary u-fs-10px">{{ count($recent_grns) }}</span>
                </div>
                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="btn btn-xs btn-outline-secondary" id="btn-dock-toggle" title="Dock Left/Right">⇄ Dock</button>
                    <button type="button" class="btn btn-xs btn-outline-secondary" id="btn-close-panel" title="Close Panel">✕</button>
                </div>
            </div>

            <!-- Side Search Box -->
            <div class="side-search-box p-2 u-bg-surface u-bb-1px-solid-border">
                <input type="text" id="side-search-input" class="form-control form-control-sm" placeholder="Find a GRN by no or supplier...">
            </div>

            <!-- GRN Cards List -->
            <div class="side-challan-cards u-ovy-auto u-maxh-calc-100vh-220px u-p-8px" id="side-grn-cards">
                @forelse($recent_grns as $gn)
                    <div class="bill-card p-2 mb-2 u-b-1px-solid-border u-r-6px u-bg-surface u-cur-pointer u-tr-all-0_15s-ease" data-id="{{ $gn->id }}" data-no="{{ strtolower($gn->grn_no) }}" data-supplier="{{ strtolower($gn->supplier ? $gn->supplier->name : '') }}">
                        <div class="d-flex align-items-center justify-content-between mb-1">
                            <span class="font-weight-bold text-primary u-fs-12px">{{ $gn->grn_no }}</span>
                            <span class="font-weight-bold u-fs-12px u-c-text">₹ {{ number_format((float)$gn->grand_total, 2) }}</span>
                        </div>
                        <div class="d-flex align-items-center justify-content-between text-muted u-fs-11px">
                            <span>{{ $gn->supplier ? $gn->supplier->name : 'N/A' }}</span>
                            <span>{{ \Carbon\Carbon::parse($gn->grn_date)->format('d M Y') }}</span>
                        </div>
                        <div class="d-flex align-items-center justify-content-between mt-2 pt-1 u-bt-1px-dashed-border">
                            <span class="badge {{ $gn->status === 'converted_to_purchase' ? 'badge-success' : ($gn->status === 'cancelled' ? 'badge-danger' : ($gn->status === 'partially_billed' ? 'badge-info' : ($gn->status === 'returned' ? 'badge-secondary' : 'badge-warning'))) }} u-fs-10px">
                                {{ ucfirst(str_replace('_', ' ', $gn->status)) }}
                            </span>
                            <div class="d-flex align-items-center gap-1">
                                <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 btn-load-grn" data-id="{{ $gn->id }}" title="Edit in Form">✎ Edit</button>
                                @if(in_array($gn->status, ['pending', 'partially_billed'], true))
                                    <a href="{{ route('purchases.index', ['from_grn' => $gn->id]) }}" class="btn btn-xs btn-outline-success py-0 px-2" title="Convert to Purchase Bill">🗲 Convert</a>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="text-center py-4 text-muted u-fs-12px">
                        No goods received notes recorded yet.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</section>

<!-- Fast Multi-Item Batch Picker Modal -->
<div class="modal fade" id="multi-item-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content u-r-8px u-b-1px-solid-border-strong">
            <div class="modal-header py-2 px-3 u-bg-primary u-c-xffffff">
                <h5 class="modal-title font-weight-bold u-fs-14px"><i class="dripicons-checklist mr-1"></i> Fast Batch Item Picker</h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body p-3">
                <input type="text" id="multi-item-search" class="form-control form-control-sm mb-2" placeholder="Search item by name or code...">
                <div class="table-responsive u-maxh-340px u-ovy-auto u-b-1px-solid-border u-r-6px">
                    <table class="table table-hover table-sm mb-0">
                        <thead class="u-bg-surface-2">
                            <tr>
                                <th class="u-w-30px"><input type="checkbox" id="select-all-multi"></th>
                                <th>Item Code</th>
                                <th>Item Name</th>
                                <th>Unit</th>
                                <th class="text-right">Cost Rate</th>
                            </tr>
                        </thead>
                        <tbody id="multi-item-tbody">
                            @foreach(collect($lims_product_list_without_variant)->merge($lims_product_list_with_variant)->unique('id') as $prod)
                                <tr class="multi-item-row" data-id="{{ $prod->id }}" data-name="{{ $prod->name }}" data-code="{{ $prod->code }}" data-price="{{ $prod->price }}" data-cost="{{ $prod->cost }}" data-unit="{{ $prod->unit_code ?? ($prod->unit_name ?? 'Unit') }}">
                                    <td><input type="checkbox" class="multi-item-cb" value="{{ $prod->id }}"></td>
                                    <td><code>{{ $prod->code }}</code></td>
                                    <td>{{ $prod->name }}</td>
                                    <td>{{ $prod->unit_code ?? ($prod->unit_name ?? 'Unit') }}</td>
                                    <td class="text-right font-weight-bold text-success">₹ {{ number_format((float)$prod->cost, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer py-2 px-3 u-bg-surface-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary u-bg-primary u-bc-primary" id="btn-add-selected-items">Add Selected Items</button>
            </div>
        </div>
    </div>
</div>

<!-- Unified Executive Add Product Modal (Catalog Master) -->
@include('backend.product.partials.quick_create_modal')

@include('backend.partials.material-party-modal', ['partyType' => 'supplier'])
@endsection

@push('scripts')
    @php
        $jsProductList = [];
        foreach(collect($lims_product_list_without_variant)->merge($lims_product_list_with_variant)->unique('id') as $prod) {
            $taxVal = 0;
            if (!empty($prod->tax_id)) {
                $taxObj = collect($lims_tax_list)->firstWhere('id', $prod->tax_id);
                $taxVal = $taxObj ? (float)$taxObj->rate : 0;
            }
            $jsProductList[] = [
                'id' => (int)$prod->id,
                'name' => (string)$prod->name,
                'code' => (string)$prod->code,
                'price' => (float)($prod->price ?? 0),
                'cost' => (float)($prod->cost ?? 0),
                'tax_rate' => $taxVal,
                'unit_id' => (int)$prod->unit_id,
                'is_variant' => (bool)$prod->is_variant,
                'variants' => ($materialVariants[$prod->id] ?? collect())->map(fn ($variant) => ['id' => (int)$variant->variant_id, 'name' => $variant->name, 'code' => $variant->item_code])->values()->all(),
                'unit' => (string)($prod->unit_code ?? ($prod->unit_name ?? 'Unit')),
                'value' => (string)$prod->code . '|' . (string)$prod->name,
                'label' => (string)$prod->code . ' - ' . (string)$prod->name,
            ];
        }
    @endphp

    @php
        $materialConfig = [
            'form' => 'grn-entry-form', 'documentKey' => 'grn', 'idField' => 'grn_id',
            'numberField' => 'grn_no', 'totalField' => 'total_cost', 'rateField' => 'cost',
            'purchase' => true, 'products' => $jsProductList, 'decimals' => $general_setting->decimal ?? 2,
            'typeLabel' => 'Purchase', 'label' => 'Supplier GRN', 'title' => 'New Supplier GRN',
            'breadcrumb' => 'Home / Buying / Supplier GRN / New',
            'storeUrl' => route('goods-received-notes.store'), 'productUrl' => route('products.quick-store'),
            'partyUrl' => route('parties.quick-store'), 'token' => csrf_token(),
            'partyType' => 'supplier', 'partySelect' => '#supplier_id', 'partyButton' => '#btn-quick-supplier',
            'convertButton' => '#btn-convert-purchase', 'convertUrl' => route('purchases.index'), 'convertParam' => 'from_grn', 'returnButton' => '#btn-return-open',
            'editId' => request('edit'),
            'draftKind' => 'grn', 'draftUrl' => url('documents/grn'), 'shortcut' => 'grn',
        ];
    @endphp
    <script type="application/json" id="material-document-data">@json($materialConfig)</script>
    <script src="{{ asset('js/unknown-product.js') }}?v={{ filemtime(public_path('js/unknown-product.js')) }}"></script>
    <script src="{{ asset('js/document-drafts.js') }}?v={{ filemtime(public_path('js/document-drafts.js')) }}"></script>
    <script src="{{ asset('js/material-document.js') }}?v={{ filemtime(public_path('js/material-document.js')) }}"></script>
    <script src="{{ versioned_asset('js/quick-product-modal.js') }}"></script>
@endpush

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/commercial-assistance.css') }}">
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/shared-purchase-index.css') }}">
    <link rel="stylesheet" href="<?php echo asset('css/commercial-entry.css') . '?v=' . (file_exists(public_path('css/commercial-entry.css')) ? filemtime(public_path('css/commercial-entry.css')) : time()) ?>" type="text/css">
    <link rel="stylesheet" href="<?php echo asset('css/commercial-workspace.css') . '?v=' . (file_exists(public_path('css/commercial-workspace.css')) ? filemtime(public_path('css/commercial-workspace.css')) : time()) ?>" type="text/css">
@endpush

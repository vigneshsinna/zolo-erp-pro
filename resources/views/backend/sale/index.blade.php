@extends('backend.layout.main') 

@section('navbar-center')
<div class="comm-navbar-center-wrap d-flex align-items-center justify-content-between w-100 u-minw-0 u-gap-8px">
    <!-- Left Title & Mode Toggles -->
    <div class="comm-navbar-title-group">
        <span class="badge comm-title-badge">
            <i class="dripicons-cart text-primary"></i> Sales Command Center
        </span>
        <span class="u-c-xcbd5e1 u-fs-12px u-fw-600">/</span>
        <span id="doc-title-text" class="comm-doc-title">New Sales Bill</span>
        <span id="doc-breadcrumb-mode" class="badge badge-primary doc-mode-pill">New</span>

    </div>

    <!-- Center Navigation Register Pills (Only on ultra-wide screens) -->
    <div class="d-none d-xxl-flex align-items-center u-gap-3px u-shrink-0">
        <a class="comm-nav-btn comm-nav-btn-secondary active" id="tab-all-sales" href="javascript:void(0)"><i class="dripicons-list"></i> All</a>
        <a class="comm-nav-btn comm-nav-btn-secondary" href="{{ route('sale.pos') }}"><i class="dripicons-shopping-bag"></i> POS</a>
        <a class="comm-nav-btn comm-nav-btn-secondary" href="{{ route('delivery-challans.index') }}"><i class="dripicons-box"></i> Customer DC</a>
        <a class="comm-nav-btn comm-nav-btn-secondary" href="{{ route('quotations.index') }}"><i class="dripicons-document-edit"></i> Quotations</a>
    </div>

    <!-- Right Controls: Live Total, Details, Bill List, Add New, Hide Bar -->
    <div class="comm-navbar-actions">
        <div class="header-grand-total-badge px-2">
            <span class="u-fs-9px u-c-warning u-fw-700">TOTAL:</span>
            <span id="header-grand-total-display">₹ 0.00</span>
        </div>
        <button type="button" class="comm-nav-btn comm-nav-btn-secondary" id="btn-navbar-bill-fields" aria-expanded="false" aria-controls="bill-fields-toggle-card" title="Choose which fields stay visible above the product table">
            <i class="dripicons-toggles"></i> Fields
        </button>
        <button type="button" class="comm-nav-btn comm-nav-btn-secondary" id="btn-navbar-workspace-toggle" title="Toggle between Split View (Voucher + List) and Full Width Register">
            <span id="nav-mode-icon">⛶</span> <span id="nav-mode-text">Full Width</span>
        </button>
        <button type="button" class="comm-nav-btn comm-nav-btn-secondary" id="btn-header-toggle-list" title="Toggle Bill List Panel">
            <i class="dripicons-list"></i> Bill list
        </button>
        @unless(config('commercial.enabled'))
        <button type="button" class="comm-nav-btn comm-nav-btn-primary" id="btn-top-new" title="Add New Sale">
            <i class="dripicons-plus"></i> New
        </button>
        @endunless
        <button type="button" class="comm-nav-btn comm-nav-btn-secondary btn-toggle-topbar" id="btn-toggle-topbar" title="Hide top bar (Focus mode • Shortcut: Ctrl+Shift+F)">
            ▲ Hide
        </button>
    </div>
</div>
@endsection

@section('content')

<x-success-message key="message" />
<x-error-message key="not_permitted" />

<script>
    document.documentElement.classList.add('commercial-screen-lock');
    document.body.classList.add('commercial-screen-lock');
</script>
<div id="comm-progress-bar"></div>

<dialog class="z-dialog" id="z-invoice" aria-labelledby="z-invoice-title">
    <form method="dialog">
        <h2 id="z-invoice-title">Bill summary</h2>
        <p>Current bill values. Use Review to confirm totals with the server.</p>
        <dl class="z-money-list"></dl>
        <button class="btn btn-primary">Close</button>
    </form>
</dialog>
<section class="commercial-workspace-view">
@include('backend.partials.command-center-nav', ['kind' => 'sale', 'showFieldCustomizer' => request('orders') != 1 && request('view') !== 'orders'])
    <!-- 2-Column Command Center Grid: Main Entry Workspace + Side Bill List Panel -->
    @php
        // Returns tab (debit / credit note against a posted bill) lives in this workspace when shared commercial + compliance are on.
        $returnsTab = config('commercial.enabled') && config('compliance.enabled') && (function () {
            try {
                return app(\App\Services\Commercial\CommercialPermission::class)->allows('returns-add',
                    app(\App\Services\Platform\CompanyContextResolver::class)->forActor(), (int) auth()->id());
            } catch (\Throwable) { return false; }
        })();
        // Under GST a malformed GSTIN makes the party unregistered (no tax), so the party card flags it.
        $usesGst = \App\Services\Tax\GstSetupService::usesGst();
        $gstinInvalid = fn ($value) => $usesGst && trim((string) $value) !== ''
            && !\App\Services\Tax\Gstin::parse($value)['is_valid'];
        $reqContext = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        $isOpticalProfile = $isOpticalProfile ?? \App\Services\Industry\IndustryProfileService::isOptical($reqContext);
        $isTextileProfile = $isTextileProfile ?? \App\Services\Industry\IndustryProfileService::isTextile($reqContext);
        $warrantySettings = (\Illuminate\Support\Facades\Schema::hasTable('company_warranty_settings') && $reqContext)
            ? app(\App\Services\Warranty\WarrantySettingsService::class)->forCompany($reqContext)
            : null;
        $warrantyEnabled = (bool) ($warrantySettings->warranty_enabled ?? false);
        $labReceiptEnabled = (bool) ($warrantySettings->lab_no_enabled ?? false);
        $shippingLabelsEnabled = (bool) ($warrantySettings->shipping_labels_enabled ?? true);
        $bulkPrintEnabled = (bool) ($warrantySettings->bulk_print_enabled ?? false);
        $labNoLabel = trim((string) ($warrantySettings->lab_no_label ?? '')) ?: 'Job / Lab No.';
        $warrantyCustomSpecs = is_array($warrantySettings->custom_spec_schema_json ?? null) ? $warrantySettings->custom_spec_schema_json : [];
    @endphp
    <div class="comm-split-grid{{ $returnsTab && request('returns') == 1 ? ' is-returns' : '' }}" id="comm-split-grid">
        <!-- Main: Sales Entry Workspace (Matching Screenshot 3) -->
        <div class="comm-entry-workspace" id="comm-entry-workspace">
            <form id="sale-entry-form" method="POST" action="{{ route('sales.store') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="_method" id="entry-form-method" value="POST">
                <input type="hidden" name="sale_id" id="edit-sale-id" value="">
                <input type="hidden" name="sale_status" id="sale-status-val" value="1">
                <input type="hidden" name="exchange_rate" id="exchange-rate-val" value="{{ $currency->exchange_rate ?? 1 }}">
                <input type="hidden" name="currency_id" id="currency-id-val" value="{{ $currency->id ?? 1 }}">
                <input type="hidden" name="paying_method" id="input-paying-method" value="Credit">
                <input type="hidden" name="pos" value="0">
                <input type="hidden" name="total_qty" id="hidden-total-qty" value="0">
                <input type="hidden" name="total_discount" id="hidden-total-discount" value="0">
                <input type="hidden" name="total_tax" id="hidden-total-tax" value="0">
                <input type="hidden" name="total_price" id="hidden-total-price" value="0">
                <input type="hidden" name="order_tax" id="hidden-order-tax" value="0">
                <input type="hidden" name="grand_total" id="hidden-grand-total" value="0">
                <input type="hidden" name="payment_status" id="hidden-payment-status" value="1">
                <input type="hidden" name="paid_amount" id="hidden-paid-amount" value="0">
                @if(config('commercial.enabled'))<input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">@endif

                @include('backend.partials.bill-fields-toggle-card', [
                    'scope' => 'sale',
                    'id' => 'bill-fields-toggle-card',
                    'title' => 'Customize Bill Header Fields',
                    'companyId' => $reqContext->companyId ?? 0,
                ])

                <!-- 2. Primary Document Fields (Customizable Header Rows + Inline Warranty & End-User Capture) -->
                <div class="desk-card doc-primary-fields compact-fields has-field-customization mb-1" data-bill-fields-container="sale" id="z-bill-fields">
                    <!-- Compact Row 1: Bill No, Customer PO, Dates, Party & Inline Info -->
                    <div class="fields-compact-row doc-row-a">
                        <div class="field-compact-item u-w-140px u-shrink-0" data-bill-field="reference_no" data-bill-field-label="Our Bill No" data-bill-group="Document & Party">
                            <label for="reference_no" data-help="Your invoice number for this sale, given by the Series. Leave blank to auto-number.|MJ-00004">Our Bill No</label>
                            <input type="text" id="reference_no" name="reference_no" class="form-control" placeholder="Auto series" autocomplete="off">
                        </div>
                        <div class="field-compact-item u-w-165px u-shrink-0" data-bill-field="customer_po_no" data-bill-field-label="Customer PO / Ref" data-bill-group="Document & Party">
                            <label for="customer_po_no" data-help="The customer's purchase order or reference number, printed on the invoice.|PO/2026/118">Customer PO / Ref</label>
                            <input type="text" id="customer_po_no" name="customer_po_no" class="form-control" placeholder="From purchase order">
                        </div>
                        <div class="field-compact-item u-w-150px u-shrink-0" data-bill-field="lot_number" data-bill-field-label="Lot / Batch No" data-bill-group="Document & Party">
                            <div class="d-flex align-items-center justify-content-between">
                                <label for="lot_number" data-help="Lot or Batch number for inventory tracking. Auto-syncs with Customer PO or Bill No by default, but can be overridden anytime.|LOT-1001">Lot / Batch No</label>
                                <span class="badge badge-light border text-primary u-fs-9px px-1 py-0 rounded u-cur-pointer" id="sale-lot-mode" title="Click to reset to Auto sync">Auto</span>
                            </div>
                            <input type="text" id="lot_number" name="lot_number" class="form-control" placeholder="Auto lot / batch" autocomplete="off">
                        </div>
                        <div class="field-compact-item u-w-125px u-shrink-0" data-bill-field="bill_date" data-bill-field-label="Bill Date" data-bill-group="Document & Party">
                            <label for="bill_date" data-help="Invoice date. GST, stock and accounts post on this date and the credit due date counts from it.|Today">Bill Date</label>
                            <input type="date" id="bill_date" name="created_at" class="form-control" value="{{ date('Y-m-d') }}">
                        </div>
                        <div class="field-compact-item u-w-125px u-shrink-0" data-bill-field="entry_date" data-bill-field-label="Entry Date" data-bill-group="Document & Party">
                            <label for="entry_date" data-help="Date the bill was keyed in. Normally the same as the bill date.|Today">Entry Date</label>
                            <input type="date" id="entry_date" name="entry_date" class="form-control" value="{{ date('Y-m-d') }}">
                        </div>
                        <div class="field-compact-item u-w-250px u-shrink-0" data-bill-field="customer_id" data-bill-field-label="Party *" data-bill-group="Document & Party" data-bill-required="1">
                            <div class="d-flex align-items-center justify-content-between">
                                <label for="customer_id" data-help="Customer you are billing. Picking one fills GSTIN, address and the customer's standard credit days.|Trendline Garments">Party *</label>
                                <button type="button" class="btn btn-link p-0 btn-open-party-modal u-fs-9_5px u-c-primary u-fw-700 u-tdec-none u-b-none u-bg-none u-cur-pointer" id="btn-quick-new-party" data-party-type="customer">+ New Party</button>
                            </div>
                            <select id="customer_id" name="customer_id" class="form-control selectpicker" data-live-search="true" data-container="body" title="Select Customer" required>
                                @foreach($lims_customer_list as $customer)
                                    <option value="{{ $customer->id }}"
                                        data-tax-no="{{ $customer->tax_no ?? '' }}"
                                        @if($gstinInvalid($customer->tax_no)) data-gstin-invalid="1" @endif
                                        data-address="{{ $customer->address ?? '' }}"
                                        data-city="{{ $customer->city ?? '' }}"
                                        data-state="{{ $customer->state ?? '' }}"
                                        data-postal="{{ $customer->postal_code ?? '' }}"
                                        data-credit-days="{{ $customer->credit_days ?? 0 }}">
                                        {{ $customer->name }} ({{ $customer->phone_number ?? 'No Phone' }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field-compact-item doc-party-details" data-bill-field="party_details" data-bill-field-label="Party Details" data-bill-group="Document & Party">
                        <label data-help="Read from the customer master. Credit = the customer's standard credit days. Edit the customer to change them.|GSTIN 33AAPFS9902L1ZM · Tiruppur">Party details</label>
                        <div class="party-info-compact-inline u-d-flex" id="party-info-card">
                            <span class="u-fs-10px u-fw-700 u-c-text-2 u-ws-nowrap">GSTIN: <span class="party-gst-badge" id="party-gst-badge">—</span></span>
                            <span id="party-address-text" class="u-fs-10_5px u-c-text-2 u-ov-hidden u-tov-ellipsis u-ws-nowrap u-flex-1">Select a party to see GSTIN and address</span>
                            <span class="badge u-bg-info-soft u-c-info u-fs-9_5px u-fw-600 u-ws-nowrap" id="party-credit-badge">Credit: 0 days</span>
                        </div>
                        </div>
                    </div>

                    <!-- Compact Row 2: Payment, Items Mode, Bill Mode, Place of Supply / Tax, Series, Warehouse, Biller, Terms -->
                    <div class="fields-compact-row doc-row-b has-biller">
                        <div class="field-compact-item doc-seg-item" data-bill-field="payment_mode" data-bill-field-label="Payment" data-bill-group="Billing & Tax">
                            <label data-help="Cash = paid now, no due date. Credit = customer pays later within the Terms days.|Credit for regular customers, Cash for counter sales">Payment</label>
                            <div class="pill-segmented-compact doc-segment" role="group" aria-label="Payment Mode">
                                <button type="button" class="segment-btn" id="pill-mode-cash" data-mode="Cash">Cash</button>
                                <button type="button" class="segment-btn active" id="pill-mode-credit" data-mode="Credit">Credit</button>
                            </div>
                        </div>
                        <div class="field-compact-item doc-seg-item" data-bill-field="items_nature" data-bill-field-label="Items Mode" data-bill-group="Billing & Tax">
                            <label data-help="Product = stock goods, reduces inventory. Service = no stock (freight, labour, job charges). Mixed = both on one bill.|Product for fabric and garments">Items</label>
                            <div class="pill-segmented-compact doc-segment" role="group" aria-label="Product Mode">
                                <button type="button" class="segment-btn active" data-nature="product">Product</button>
                                <button type="button" class="segment-btn" data-nature="service">Service</button>
                                <button type="button" class="segment-btn" data-nature="mixed">Mixed</button>
                            </div>
                        </div>
                        <div class="field-compact-item doc-seg-item" data-bill-field="bill_mode" data-bill-field-label="Bill Mode" data-bill-group="Billing & Tax">
                            <label data-help="GST Bill = full GST tax invoice with HSN and CGST/SGST/IGST. Non-GST Bill = zero tax, completely bypasses GST checks, and can be converted to GST any time.|GST Bill for tax invoice, Non-GST for cash slip or non-tax sale">Bill Mode</label>
                            <div class="pill-segmented-compact doc-segment" id="seg-bill-mode" role="group" aria-label="Bill Mode">
                                <button type="button" class="segment-btn active" id="pill-bill-gst" data-bill-mode="gst">GST Bill</button>
                                <button type="button" class="segment-btn" id="pill-bill-non-gst" data-bill-mode="non_gst">Non-GST</button>
                            </div>
                            <input type="hidden" name="is_non_gst" id="hidden-is-non-gst" value="0">
                            <input type="hidden" name="bill_type" id="hidden-bill-type" value="gst">
                        </div>
                        <div class="field-compact-item u-w-205px u-shrink-0" id="bill-field-tax-slot" data-bill-field="tax_or_pos" data-bill-field-label="{{ $usesGst ? 'Place of Supply' : 'Tax Classification' }}" data-bill-group="Billing & Tax">
                            <label for="sale_type_id">Tax Classification *</label>
                            <select id="sale_type_id" name="sale_type_id" class="form-control">
                                <option value="0" data-tax-rate="" data-is-multi="1">GST • Multiple rates</option>
                                @foreach($saleTypes as $st)
                                    <option value="{{ $st->id }}"
                                        data-tax-rate="{{ (float)$st->tax_rate }}"
                                        data-code="{{ $st->code }}"
                                        data-is-multi="{{ (in_array($st->code, ['SMULTI', 'SIMULTI']) || (float)$st->tax_rate == 0) ? '1' : '0' }}">
                                        {{ $st->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field-compact-item u-w-145px u-shrink-0" data-bill-field="series_id" data-bill-field-label="Series" data-bill-group="Billing & Tax">
                            <label for="series_id" data-help="Numbering series that gives Our Bill No. Use separate series to keep e.g. exports apart.|Sale → MJ-00001, MJ-00002">Series</label>
                            <select id="series_id" name="series_id" class="form-control">
                                <option value="0">Sale</option>
                                @foreach($documentSeries as $ds)
                                    <option value="{{ $ds->id }}">{{ $ds->prefix ?? $ds->code }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field-compact-item u-w-200px u-shrink-0" data-bill-field="warehouse_id" data-bill-field-label="{{ \App\Services\Industry\IndustryProfileService::label('warehouse', 'Warehouse') }}" data-bill-group="Billing & Tax">
                            <label for="form_warehouse_id" data-help="Godown the sold stock is taken from.|Main godown">{{ \App\Services\Industry\IndustryProfileService::label('warehouse', 'Warehouse') }} *</label>
                            <select id="form_warehouse_id" name="warehouse_id" class="form-control" required>
                                @foreach($lims_warehouse_list as $wh)
                                    <option value="{{ $wh->id }}">{{ $wh->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field-compact-item u-w-200px u-shrink-0" data-bill-field="biller_id" data-bill-field-label="Biller" data-bill-group="Billing & Tax">
                            <label for="form_biller_id" data-help="The business or counter issuing this invoice; its details print on the bill.|zoloERP Textiles">Biller *</label>
                            <select id="form_biller_id" name="biller_id" class="form-control" required>
                                @foreach($lims_biller_list as $biller)
                                    <option value="{{ $biller->id }}">{{ $biller->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field-compact-item doc-terms" data-bill-field="terms" data-bill-field-label="Terms" data-bill-group="Billing & Tax">
                        <label for="header-credit-days" data-help="Credit days for this bill only; due date = bill date + days. Starts from the customer's standard days. Cash bills have no credit.|30">Terms</label>
                        <div class="terms-compact-inline">
                            <span id="terms-credit">Credit <input type="number" id="header-credit-days" class="terms-days-input" min="0" max="3650" step="1" inputmode="numeric" placeholder="—" aria-label="Credit days"> days</span>
                            <span id="terms-cash" hidden><strong>Cash</strong> · paid now, no due date</span>
                        </div>
                        </div>
                    </div>

                    <!-- Compact Row 3: Inline Warranty & End-User Capture (Directly on Page Above Product Table) -->
                    <div class="fields-compact-row doc-row-c">
                        <div class="field-compact-item u-w-165px" data-bill-field="end_user_name" data-bill-field-label="End-User Name" data-bill-group="Warranty & End-User">
                            <label for="inline-end-user-name" data-help="Warranty beneficiary or consumer name when billing through a retailer or dealer.|Ravi Kumar">End-User Name</label>
                            <input type="text" id="inline-end-user-name" class="form-control inline-warranty-input" placeholder="Beneficiary / wearer" autocomplete="off">
                        </div>
                        <div class="field-compact-item u-w-130px" data-bill-field="end_user_phone" data-bill-field-label="End-User Phone" data-bill-group="Warranty & End-User">
                            <label for="inline-end-user-phone" data-help="Phone number of the end user for warranty lookup and SMS/QR verification.|9876543210">End-User Phone</label>
                            <input type="text" id="inline-end-user-phone" class="form-control inline-warranty-input" placeholder="Phone number" autocomplete="off">
                        </div>
                        <div class="field-compact-item u-w-150px" data-bill-field="end_user_email" data-bill-field-label="End-User Email" data-bill-group="Warranty & End-User">
                            <label for="inline-end-user-email" data-help="Optional email address for the warranty holder.|name@example.com">End-User Email</label>
                            <input type="email" id="inline-end-user-email" class="form-control inline-warranty-input" placeholder="Email (optional)" autocomplete="off">
                        </div>
                        <div class="field-compact-item u-w-180px" data-bill-field="end_user_address" data-bill-field-label="End-User Address" data-bill-group="Warranty & End-User">
                            <label for="inline-end-user-address" data-help="City or street address for the end user / wearer.|Kochi, Kerala">End-User Address</label>
                            <input type="text" id="inline-end-user-address" class="form-control inline-warranty-input" placeholder="City or address" autocomplete="off">
                        </div>
                        <div class="field-compact-item u-w-145px" data-bill-field="customer_order_no" data-bill-field-label="Customer Order No" data-bill-group="Warranty & End-User">
                            <label for="inline-customer-order-no" data-help="Retailer or patient order number printed on lab receipts and warranty cards.|356 - 4 EYES">Customer Order No</label>
                            <input type="text" id="inline-customer-order-no" class="form-control inline-warranty-input" placeholder="Order / job ref" autocomplete="off">
                        </div>
                        @if($labReceiptEnabled)
                        <div class="field-compact-item u-w-145px" data-bill-field="lab_no" data-bill-field-label="{{ $labNoLabel }}" data-bill-group="Warranty & End-User">
                            <div class="d-flex align-items-center justify-content-between">
                                <label for="inline-lab-no" data-help="Sequential tray / lab number for job slip printing.|71">{{ $labNoLabel }}</label>
                                <span class="badge badge-light border text-primary u-fs-9px px-1 py-0 rounded u-cur-pointer" id="btn-inline-auto-lab" role="button" tabindex="0" title="Preview next sequential number">Auto</span>
                            </div>
                            <input type="text" id="inline-lab-no" class="form-control inline-warranty-input" placeholder="Auto or manual" autocomplete="off">
                        </div>
                        @endif
                        @if($warrantyEnabled)
                        <div class="field-compact-item doc-seg-item" data-bill-field="issue_warranty" data-bill-field-label="Issue Warranty" data-bill-group="Warranty & End-User">
                            <label data-help="Whether to generate manufacturer warranty cards for eligible items when saving this bill.">Issue Warranty</label>
                            <div class="pill-segmented-compact doc-segment" id="seg-inline-warranty" role="group" aria-label="Issue Warranty">
                                <button type="button" class="segment-btn @if((bool) ($warrantySettings->auto_create_on_sale ?? true)) active @endif" data-warranty-issue="1">Auto</button>
                                <button type="button" class="segment-btn @unless((bool) ($warrantySettings->auto_create_on_sale ?? true)) active @endunless" data-warranty-issue="0">No</button>
                            </div>
                        </div>
                        @foreach($warrantyCustomSpecs as $specField)
                        @php $specSlug = $specField['key'] ?? ('spec_' . $loop->index); @endphp
                        <div class="field-compact-item u-w-135px" data-bill-field="warranty_spec_{{ $specSlug }}" data-bill-field-label="{{ $specField['label'] ?? $specSlug }}" data-bill-group="Warranty & End-User">
                            <label for="inline-warranty-spec-{{ $specSlug }}">{{ $specField['label'] ?? $specSlug }}</label>
                            <input type="{{ ($specField['type'] ?? 'text') === 'number' ? 'number' : (($specField['type'] ?? '') === 'date' ? 'date' : 'text') }}"
                                id="inline-warranty-spec-{{ $specSlug }}"
                                class="form-control inline-warranty-spec-input"
                                data-spec-key="{{ $specField['key'] ?? '' }}"
                                step="any"
                                placeholder="{{ $specField['group'] ?? '' }}">
                        </div>
                        @endforeach
                        @endif
                        @if(!empty($isOpticalProfile))
                        <div class="field-compact-item u-w-115px" data-bill-field="fitting_charge" data-bill-field-label="Fitting Charge" data-bill-group="Warranty & End-User">
                            <label for="inline-fitting-charge">Fitting Charge (&#8377;)</label>
                            <input type="number" id="inline-fitting-charge" class="form-control inline-warranty-input" step="any" placeholder="0.00">
                        </div>
                        <div class="field-compact-item u-w-115px" data-bill-field="tinting_cost" data-bill-field-label="Tinting Cost" data-bill-group="Warranty & End-User">
                            <label for="inline-tinting-cost">Tinting Cost (&#8377;)</label>
                            <input type="number" id="inline-tinting-cost" class="form-control inline-warranty-input" step="any" placeholder="0.00">
                        </div>
                        @endif
                    </div>
                </div>

                <!-- 3. ITEMS Section (Expanded to Fill All Available Viewport Space) -->
                <div class="desk-card items-container mb-1 u-r-6px u-p-0 u-ov-hidden u-flex-1-1-auto u-d-flex u-dir-column u-minh-0">
                    <div class="items-section-header">
                        <div class="items-header-left">
                            <div class="items-counter-group u-d-flex u-items-center u-gap-6px">
                                <span class="items-title u-fw-700 u-fs-11_5px u-c-text">ITEMS</span>
                                <span class="items-meta-badge text-muted u-fs-10_5px" id="items-meta-count">0 line(s)</span>
                            </div>
                            <div class="table-search-strip table-search-inline" id="table-search-row">
                                <div class="table-search-input-wrap">
                                    <i class="dripicons-search table-search-icon" aria-hidden="true"></i>
                                    <input type="text" id="lims_productcodeSearch" class="form-control" placeholder="Scan barcode / item..." title="Scan barcode or enter item code / name (Alt+I)" autocomplete="off">
                                    <span class="table-search-f2-badge">Alt+I</span>
                                </div>
                            </div>
                        </div>

                        <div class="items-controls-group">
                            <div class="density-segmented">
                                <button type="button" class="density-btn" data-density="compact">Compact</button>
                                <button type="button" class="density-btn active" data-density="cozy">Cozy</button>
                                <button type="button" class="density-btn" data-density="large">Large</button>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary comm-items-btn" id="btn-multi-item" data-toggle="modal" data-target="#multi-item-modal">
                                <i class="dripicons-menu"></i> Multi item
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary comm-items-btn" id="btn-create-item-modal" data-toggle="modal" data-target="#quick-create-item-modal">
                                <i class="dripicons-plus"></i> Create item
                            </button>
                            <button type="button" class="btn btn-sm btn-primary comm-items-btn comm-items-btn-primary" id="btn-add-item-row">
                                <i class="dripicons-plus"></i> Add row
                            </button>
                        </div>
                    </div>

                    <!-- Items Grid Table (Expands to bottom summary bar) -->
                    <div class="table-responsive u-flex-1-1-auto u-ovy-auto u-minh-200px u-h-100pct u-m-0">
                        <table class="desk-grid-table cozy table table-sm mb-0 u-w-100pct" id="order-table">
                            <thead>
                                <tr class="u-bg-primary u-c-xffffff u-fs-11px">
                                    <th class="u-w-36px u-ta-center">#</th>
                                    <th class="u-minw-240px">ITEM</th>
                                    <th title="Sale type" class="u-w-110px">TYPE</th>
                                    <th class="u-w-75px">UNIT</th>
                                    <th class="u-w-95px u-ta-right">RATE</th>
                                    <th class="u-w-70px u-ta-center">QTY</th>
                                    <th class="u-w-100px u-ta-right">AMOUNT</th>
                                    <th class="u-w-90px">TAX</th>
                                    <th class="u-w-105px u-ta-right">TOTAL</th>
                                    <th class="u-w-65px u-ta-center">ACTIONS</th>
                                </tr>
                            </thead>
                            <tbody id="order-table-body">
                                <tr class="empty-placeholder-row">
                                    <td colspan="10" class="text-center text-muted py-4 u-fs-12px">
                                        No items added yet. Scan barcode or enter item code / name below.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>



                <!-- 4. Fixed Bottom Action & Summary Bar (Matching Screenshot 3) -->
                <div class="desk-summary-bottom-bar">
                    <div class="d-none d-md-block"></div>

                    <div class="bottom-action-buttons standard-mode-actions">
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-form-discard">
                            <i class="dripicons-clockwise"></i> Discard
                        </button>
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-form-save-as">
                            <i class="dripicons-copy"></i> Save as
                        </button>
                        <button type="submit" class="btn btn-primary comm-bottom-btn comm-bottom-btn-primary" id="btn-form-save">
                            <i class="dripicons-document-edit"></i> Save
                        </button>
                        @if($labReceiptEnabled)
                        <button type="button" class="btn btn-outline-primary comm-bottom-btn" id="btn-form-save-print-lab" title="Save order &amp; print {{ $labNoLabel }} Receipt">
                            <i class="dripicons-print"></i> Save &amp; Print {{ !empty($isOpticalProfile) ? 'Lab' : $labNoLabel }}
                        </button>
                        @endif
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-form-review">
                            Review
                        </button>
                    </div>

                    <div class="bottom-action-buttons view-mode-actions" style="display:none;">
                        <button type="button" class="btn btn-primary comm-bottom-btn comm-bottom-btn-primary" id="btn-view-to-edit" title="Switch to edit mode">
                            <i class="dripicons-document-edit"></i> Edit this Bill
                        </button>
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-view-to-duplicate" title="Duplicate as a new draft">
                            <i class="dripicons-copy"></i> Duplicate
                        </button>
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-view-to-print" title="Print invoice">
                            <i class="dripicons-print"></i> Print
                        </button>
                        @if($labReceiptEnabled)
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-view-to-lab" title="Print {{ $labNoLabel }} Receipt">
                            <i class="dripicons-article"></i> {{ !empty($isOpticalProfile) ? 'Lab Receipt' : $labNoLabel . ' Receipt' }}
                        </button>
                        @endif
                        @if($shippingLabelsEnabled)
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-view-to-address" title="Print 100mm Customer Address Sticker">
                            <i class="dripicons-ticket"></i> Address Label
                        </button>
                        @endif
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-view-to-packing" title="Print Packing Slip">
                            <i class="dripicons-box"></i> Packing Slip
                        </button>
                        <button type="button" class="btn btn-outline-secondary comm-bottom-btn" id="btn-view-close" title="Close view and start new bill">
                            <i class="dripicons-cross"></i> Close View
                        </button>
                    </div>

                    <div class="bottom-summary-totals">
                        <div class="u-ta-right">
                            <div class="u-fs-9_5px u-fw-700 u-c-text-muted u-ls-0_04em">NET</div>
                            <div id="display-net-amount" class="u-fs-13px u-fw-700 u-c-text">₹ 0.00</div>
                        </div>
                        <div class="u-ta-right">
                            <div class="u-fs-9_5px u-fw-700 u-c-text-muted u-ls-0_04em">GST / TAX</div>
                            <div id="display-tax-amount" class="u-fs-13px u-fw-700 u-c-text">₹ 0.00</div>
                        </div>
                        <div class="u-ta-right u-bl-1px-solid-border-strong u-pl-14px">
                            <div class="u-fs-9_5px u-fw-800 u-c-warning u-ls-0_04em">GRAND TOTAL</div>
                            <div id="display-grand-total" class="u-fs-15px u-fw-800 u-c-warning">₹ 0.00</div>
                        </div>
                    </div>
                </div>

                <!-- Hidden inputs for Optech details -->
                <div style="display:none">
                    <input type="text" name="bale_no" id="hidden-bale-no">
                    <input type="number" name="no_of_bales" id="hidden-no-of-bales">
                    <input type="number" name="bundle_count" id="hidden-bundle-count">
                    <input type="text" name="vehicle_number" id="hidden-vehicle-number">
                    <input type="text" name="lr_no" id="hidden-lr-no">
                    <input type="date" name="lr_date" id="hidden-lr-date">
                    <input type="text" name="transporter_name" id="hidden-transporter-name">
                    <input type="text" name="station_to" id="hidden-station-to">
                    <input type="text" name="order_no" id="hidden-order-no">
                    <input type="number" name="credit_days" id="hidden-credit-days">
                    <input type="number" name="cash_discount_percent" id="hidden-cd-percent" step="0.01">
                    <input type="number" name="cash_discount_days" id="hidden-cd-days">
                    <input type="hidden" name="supply_type" id="hidden-supply-type" value="">
                    <input type="text" name="sale_note" id="hidden-note">
                    <input type="text" name="staff_note" id="hidden-staff-note">
                    <input type="text" name="end_user_name" id="hidden-end-user-name">
                    <input type="text" name="end_user_phone" id="hidden-end-user-phone">
                    <input type="email" name="end_user_email" id="hidden-end-user-email">
                    <input type="text" name="end_user_address" id="hidden-end-user-address">
                    <input type="number" name="fitting_charge" id="hidden-fitting-charge" step="any">
                    <input type="number" name="tinting_cost" id="hidden-tinting-cost" step="any">
                    <input type="text" name="customer_order_no" id="hidden-customer-order-no">
                    <input type="text" name="lab_no" id="hidden-lab-no">
                    <input type="hidden" name="print_lab_after_save" id="hidden-print-lab-after-save" value="0">
                    <input type="hidden" name="create_warranty_on_sale" id="hidden-create-warranty" value="{{ !empty($warrantySettings->auto_create_on_sale) ? '1' : '0' }}">
                    <input type="hidden" name="warranty_specs_json" id="hidden-warranty-specs-json" value="{}">
                    <select name="account_id" id="hidden-account-id">
                        @foreach($lims_account_list as $acc)
                            <option value="{{ $acc->id }}">{{ $acc->name }}</option>
                        @endforeach
                    </select>
                </div>
            </form>
        </div>

        @if($returnsTab)
            @include('backend.commercial.returns-workspace', ['kind' => 'sale'])
        @endif

        <!-- Right / Dockable Side Panel: Bill List with Screenshot 2 Filters & Dropdowns -->
        <aside class="comm-drawer-card desk-bill-list-panel" id="comm-drawer" aria-label="Transaction List Panel">
            <div class="comm-drawer-header">
                <div class="comm-drawer-title-wrap">
                    <h3 class="comm-drawer-title"><i class="dripicons-view-list text-primary"></i> Bill list</h3>
                </div>
                <div class="comm-drawer-tools">
                    <button type="button" class="side-icon-btn" id="btn-panel-fullscreen" title="Toggle Full Width Register View">
                        <span id="fullscreen-icon">⛶</span>
                        <span class="dock-tooltip" id="fullscreen-tooltip">Full Width</span>
                    </button>
                    <button type="button" class="side-icon-btn" id="btn-dock-toggle" title="Arrange Panel Side (Dock Left / Dock Right)">
                        <span id="dock-icon">⇄</span>
                        <span class="dock-tooltip" id="dock-label">Dock Left</span>
                    </button>
                    <button type="button" class="side-icon-btn text-muted" id="close-drawer-btn" title="Collapse Panel">✕</button>
                </div>
            </div>

            <div class="comm-drawer-body">
                <!-- Toolbar Export & Action Icons (Screenshot 2) -->
                <div class="side-toolbar-actions">
                    <button type="button" class="side-tool-btn text-danger" id="side-export-pdf" title="Export PDF"><i class="fa fa-file-pdf-o"></i></button>
                    <button type="button" class="side-tool-btn text-success" id="side-export-excel" title="Export for Excel (CSV)"><i class="fa fa-file-excel-o"></i></button>
                    <button type="button" class="side-tool-btn text-info" id="side-export-csv" title="Export CSV"><i class="fa fa-file-text-o"></i></button>
                    <button type="button" class="side-tool-btn text-primary" id="side-export-print" title="Print Register"><i class="fa fa-print"></i></button>
                    <button type="button" class="side-tool-btn text-danger" id="side-filter-reset" title="Reset Filters"><i class="fa fa-times"></i></button>
                </div>

                <!-- Search Filter -->
                <div class="side-panel-search">
                    <input type="text" id="side-search-input" class="form-control" placeholder="Find a bill..." autocomplete="off">
                </div>

                <!-- Series / Bill Number Filter -->
                <div class="side-panel-filter-label">BILL NUMBER</div>
                <div class="side-panel-series-filter">
                    <input type="text" id="side-filter-series" class="form-control" placeholder="Series or edited number" autocomplete="off">
                </div>

                <!-- Filter Tabs -->
                <div class="side-filter-tabs">
                    <button type="button" class="side-tab active" data-filter="all">All</button>
                    <button type="button" class="side-tab" data-filter="draft">Draft</button>
                    <button type="button" class="side-tab" data-filter="date">Date</button>
                    <button type="button" class="side-tab" data-filter="range">Range</button>
                </div>

                <!-- Date Inputs (revealed if Date/Range selected) -->
                <div class="side-date-picker-box u-p-4px-0" id="side-date-picker-box" style="display:none">
                    <input aria-label="From date" type="date" id="side-filter-date-val" class="form-control u-h-28px u-fs-11px" value="{{ date('Y-m-d') }}" />
                    <input aria-label="To date" type="date" id="side-filter-date-end" class="form-control u-h-28px u-fs-11px" style="display:none" value="{{ date('Y-m-d') }}" />
                </div>

                <!-- Dropdown Filters (Moved from Top Bar) -->
                <div class="side-dropdown-filters">
                    <div class="side-filter-group">
                        <label>{{ \App\Services\Industry\IndustryProfileService::label('warehouse', 'Warehouse') }}</label>
                        <select id="side-filter-warehouse" class="form-control custom-select-native">
                            <option value="0">All Warehouse</option>
                            @foreach($lims_warehouse_list as $wh)
                                <option value="{{ $wh->id }}">{{ $wh->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="side-filter-group">
                        <label>Sale Status</label>
                        <select id="side-filter-status" class="form-control custom-select-native">
                            <option value="0">All</option>
                            <option value="1">Completed</option>
                            <option value="2">Pending</option>
                            <option value="4">Returned</option>
                        </select>
                    </div>
                    <div class="side-filter-group">
                        <label>Payment Status</label>
                        <select id="side-filter-payment" class="form-control custom-select-native">
                            <option value="0">All</option>
                            <option value="1">Pending</option>
                            <option value="2">Due</option>
                            <option value="3">Partial</option>
                            <option value="4">Paid</option>
                        </select>
                    </div>
                </div>

                <!-- Recent Sales List -->
                @if($bulkPrintEnabled)
                <div class="side-bulk-toolbar d-none" id="side-bulk-toolbar">
                    <span class="u-fs-11px u-fw-700 u-c-text"><span id="side-bulk-count">0</span> selected</span>
                    <div class="side-bulk-actions">
                        <button type="button" class="btn btn-outline-primary btn-bulk-action" data-bulk-target="invoices" data-source="side" title="Print selected invoices">
                            <i class="dripicons-print"></i> Invoices
                        </button>
                        @if($labReceiptEnabled)
                        <button type="button" class="btn btn-outline-secondary btn-bulk-action" data-bulk-target="lab" data-source="side" title="Print selected {{ $labNoLabel }} receipts">
                            <i class="dripicons-article"></i> Lab
                        </button>
                        @endif
                        @if($shippingLabelsEnabled)
                        <button type="button" class="btn btn-outline-info btn-bulk-action" data-bulk-target="labels" data-source="side" title="Bulk print courier shipping labels">
                            <i class="dripicons-box"></i> Labels
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-bulk-action" data-bulk-target="combined" data-source="side" title="Combine selected orders of same customer">
                            <i class="dripicons-stack"></i> Combo
                        </button>
                        @endif
                        <button type="button" class="btn btn-link btn-sm p-0 text-muted ml-1" id="side-bulk-clear" title="Clear selection">
                            <i class="dripicons-cross"></i>
                        </button>
                    </div>
                </div>
                @endif
                <div class="side-list-container" id="side-bill-list">
                    @php
                        // The server checks again on the reversal form; this only hides a link the user cannot use.
                        $canReverseBills = false;
                        $allowReverseEditedOrders = false;
                        if (config('commercial.enabled')) {
                            try {
                                $activeContext = app(\App\Services\Platform\CompanyContextResolver::class)->forActor();
                                $canReverseBills = app(\App\Services\Commercial\CommercialPermission::class)->allows('sales-delete',
                                    $activeContext, (int) auth()->id());
                                $companyRecord = \App\Models\Company::find($activeContext->companyId);
                                $allowReverseEditedOrders = $companyRecord?->allowReverseEditedOrders() ?? false;
                            } catch (\Throwable) {}
                        }
                    @endphp
                    @forelse($recent_bills as $bill)
                        @php
                            $isPaid = ($bill->payment_status == 4 || ($bill->grand_total > 0 && $bill->paid_amount >= $bill->grand_total));
                            $isPartial = ($bill->payment_status == 3 || ($bill->paid_amount > 0 && $bill->paid_amount < $bill->grand_total));
                            $isDraft = ($bill->sale_status == 3);
                            $statusLabel = $bill->reversed_at ? 'Reversed' : ($isDraft ? 'Draft' : ($isPaid ? 'Paid' : ($isPartial ? 'Partial' : 'Due')));
                            $statusClass = $isDraft ? 'draft' : ($isPaid ? 'paid' : ($isPartial ? 'partial' : 'due'));
                            $customerName = $bill->customer->name ?? 'Walk-in Customer';
                            $registerBale = $bill->attributes_json['bale_no'] ?? $bill->bale_no ?? '';
                            $registerTransport = $bill->attributes_json['transport_name'] ?? $bill->transport_name ?? '';
                        @endphp
                        <div class="side-bill-card" data-reversed="{{ $bill->reversed_at ? 1 : 0 }}" data-bill-id="{{ $bill->id }}" data-ref="{{ strtolower($bill->reference_no ?? '') }}" data-party="{{ strtolower($customerName) }}" data-customer-id="{{ $bill->customer_id }}" data-status="{{ strtolower($statusLabel) }}" data-status-id="{{ $bill->sale_status }}" data-payment-status-id="{{ $bill->payment_status }}" data-warehouse-id="{{ $bill->warehouse_id }}" data-date="{{ substr($bill->created_at ?? '', 0, 10) }}">
                            <span hidden class="side-card-transport" data-bale-no="{{ $registerBale }}" data-transporter="{{ $registerTransport }}"></span>
                            <div class="side-card-top">
                                <div class="side-card-top-left">
                                    @if($bulkPrintEnabled)
                                    <input type="checkbox" class="side-bill-select-chk" value="{{ $bill->id }}" data-customer-name="{{ $customerName }}" aria-label="Select {{ $bill->reference_no ?? ('#'.$bill->id) }} for bulk print">
                                    @endif
                                    <strong class="side-card-ref">{{ $bill->reference_no ?? ('#'.$bill->id) }}</strong>
                                    @if($labReceiptEnabled)
                                    <button type="button" class="side-lab-no-pill edit-lab-no-btn" data-id="{{ $bill->id }}" data-order-no="{{ $bill->reference_no ?? ('#'.$bill->id) }}" data-lab-no="{{ $bill->lab_no ?? '' }}" title="Assign / Edit {{ $labNoLabel }}">
                                        <i class="dripicons-article"></i>
                                        <span class="side-lab-no-val">{{ !empty($bill->lab_no) ? $bill->lab_no : 'Lab #' }}</span>
                                    </button>
                                    @endif
                                </div>
                                <span class="side-card-amount">₹ {{ number_format($bill->grand_total ?? 0, 2) }}</span>
                            </div>
                            <div class="side-card-party">
                                <i class="dripicons-user u-fs-10px u-c-text-muted"></i> {{ $customerName }}
                            </div>
                            <div class="side-card-bottom">
                                <span class="side-card-date"><i class="dripicons-calendar u-fs-10px"></i> {{ substr($bill->created_at ?? '', 0, 10) }}</span>
                                <span class="side-card-status {{ $statusClass }}">{{ $statusLabel }}</span>
                            </div>
                            <div class="side-card-actions">
                                @unless($bill->reversed_at)
                                <a href="javascript:void(0)" class="side-action-btn edit btn-side-load-edit" data-id="{{ $bill->id }}" title="Edit this bill in main area">
                                    <i class="dripicons-document-edit"></i> Edit
                                </a>
                                @endunless
                                <a href="javascript:void(0)" class="side-action-btn view btn-side-view" data-id="{{ $bill->id }}" title="View bill details in single view">
                                    <i class="dripicons-preview"></i> View
                                </a>
                                <a href="javascript:void(0)" class="side-action-btn copy btn-side-copy" data-id="{{ $bill->id }}" title="Duplicate this bill into a new draft in single view">
                                    <i class="dripicons-copy"></i> Duplicate
                                </a>
                                <a href="javascript:void(0)" class="side-action-btn print btn-side-print" data-id="{{ $bill->id }}" title="Print invoice">
                                    <i class="dripicons-print"></i> Print
                                </a>
                                @if($labReceiptEnabled)
                                <a href="{{ route('sale.lab_receipt', $bill->id) }}" target="_blank" class="side-action-btn print" title="Print {{ $labNoLabel }} Receipt">
                                    <i class="dripicons-article"></i> Lab
                                </a>
                                @endif
                                @if($shippingLabelsEnabled)
                                <a href="{{ route('sale.packing_slip', $bill->id) }}" target="_blank" class="side-action-btn print" title="Print Dispatch Packing / Shipping Label">
                                    <i class="dripicons-box"></i> Pack
                                </a>
                                @endif
                                @if($returnsTab && $bill->posted_at && !$bill->reversed_at)
                                <a href="javascript:void(0)" class="side-action-btn edit btn-side-return" data-id="{{ $bill->id }}" title="Return goods or adjust value: make a credit note against this bill">
                                    <i class="dripicons-return"></i> Return
                                </a>
                                @endif
                                @php
                                    $isEditedOrder = $bill->isEditedOrder();
                                    $canShowReversal = $canReverseBills && $bill->branch_id && (!$isEditedOrder || $allowReverseEditedOrders);
                                @endphp
                                @if($canShowReversal)
                                    @if($bill->reversed_at)
                                    <a href="javascript:void(0)" class="side-action-btn reverse btn-side-delete-options text-secondary" data-id="{{ $bill->id }}" data-ref="{{ $bill->reference_no ?? ('#'.$bill->id) }}" data-status="{{ $bill->sale_status }}" data-reversed="1" data-reversed-at="{{ $bill->reversed_at }}" data-reversal-reason="{{ $bill->reversal_reason ?? '' }}" title="View Reversal History">
                                        <i class="dripicons-history text-secondary"></i>
                                    </a>
                                    @else
                                    <a href="javascript:void(0)" class="side-action-btn reverse btn-side-delete-options text-danger" data-id="{{ $bill->id }}" data-ref="{{ $bill->reference_no ?? ('#'.$bill->id) }}" data-status="{{ $bill->sale_status }}" data-reversed="0" data-doc-date="{{ substr($bill->created_at ?? '', 0, 10) }}" data-paid="{{ (float)($bill->paid_amount ?? 0) }}" data-total="{{ (float)($bill->grand_total ?? 0) }}" data-einvoice="{{ !empty($bill->irn_no) || !empty($bill->attributes_json['irn']) ? 1 : 0 }}" title="Reverse Invoice">
                                        <i class="dripicons-return text-danger"></i>
                                    </a>
                                    @endif
                                @endif
                                @if(!$bill->reversed_at && $bill->posted_at && $bill->grand_total > $bill->paid_amount)
                                @can('sale-payment-add')
                                <button type="button" class="btn btn-primary bill-payment-action side-payment-action add-payment"
                                    data-toggle="modal" data-target="#add-payment"
                                    data-id="{{ $bill->id }}"
                                    data-reference="{{ $bill->reference_no }}"
                                    data-party="{{ $customerName }}"
                                    data-due="{{ max(0, $bill->grand_total - $bill->paid_amount) }}"
                                    title="Receive payment against this bill in popup">
                                    <i class="dripicons-wallet" aria-hidden="true"></i> Add payment
                                </button>
                                @endcan
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="side-empty-state">
                            <p>No bills match these filters</p>
                        </div>
                    @endforelse
                <!-- Sales Orders Side List (Active in Sales Orders mode) -->
                <div class="side-list-container d-none" id="side-order-list">
                    <div class="side-orders-header d-flex justify-content-between align-items-center mb-2 px-1">
                        <label class="mb-0 small text-muted font-weight-bold">
                            <input type="checkbox" id="side-orders-all-toggle"> Include closed
                        </label>
                        <button type="button" class="btn btn-xs btn-outline-primary font-weight-bold" id="btn-side-new-order">
                            <i class="dripicons-plus"></i> New Order
                        </button>
                    </div>
                    <div id="side-orders-status" class="small text-muted mb-2 px-1" role="status"></div>
                    <div id="side-orders-cards"></div>
                </div>

                @if($returnsTab)
                    @include('backend.commercial.returns-side', ['kind' => 'sale'])
                @endif
            </div>
        </aside>
    </div>
    <!-- Full Width Register View (Initial Setup Before Changing to New UI) -->
    <div class="comm-fullwidth-register" id="fullwidth-register-view" style="display:none">
        <!-- Top Return & Action Bar -->
        <div class="comm-fullwidth-header-strip">
            <div class="d-flex align-items-center gap-2">
                <h5 class="mb-0 font-weight-bold u-fs-14px u-c-text">
                    <i class="dripicons-list text-primary mr-1"></i> {{ __('db.Sales') }} Register &amp; Outward Invoices
                </h5>
                <span class="badge badge-secondary u-fs-10px u-p-3px-7px">Full Register View</span>
            </div>
            <div class="d-flex align-items-center u-gap-8px">
                <button type="button" class="btn btn-sm btn-primary py-1 px-3 font-weight-bold u-bg-primary u-bc-primary u-c-xffffff" id="btn-switch-voucher-mode" title="Return to Split View (Voucher Entry + Bill List)">
                    <i class="dripicons-view-thumb mr-1"></i> ⇄ Split View
                </button>
                <button type="button" class="btn btn-sm btn-outline-success py-1 px-3 font-weight-bold" id="btn-fullwidth-new" title="Create New Sales Bill">
                    <i class="dripicons-plus"></i> + New Sale
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2" id="toggle-filter" title="Toggle Filters">
                    <i class="dripicons-experiment"></i> Filter
                </button>
            </div>
        </div>

        <!-- KPI Summary Strip -->
        <div class="comm-kpi-strip">
            <div class="comm-kpi-box">
                <div class="comm-kpi-info">
                    <span class="comm-kpi-title">{{ __("Today's Sales") }}</span>
                    <span class="comm-kpi-value">{{ $todaySalesCount ?? 0 }} <small class="u-fs-11px u-fw-600 u-c-text-muted">({{ number_format($todaySalesAmount ?? 0, 2) }})</small></span>
                </div>
                <div class="comm-kpi-icon u-bg-success-soft u-c-success">
                    <i class="dripicons-cart"></i>
                </div>
            </div>
            <div class="comm-kpi-box">
                <div class="comm-kpi-info">
                    <span class="comm-kpi-title">{{ __("Paid Inflow") }}</span>
                    <span class="comm-kpi-value u-c-info">{{ number_format($totalPaid ?? 0, 2) }}</span>
                </div>
                <div class="comm-kpi-icon u-bg-info-soft u-c-info">
                    <i class="dripicons-checkmark"></i>
                </div>
            </div>
            <div class="comm-kpi-box">
                <div class="comm-kpi-info">
                    <span class="comm-kpi-title">{{ __("Due Receivables") }}</span>
                    <span class="comm-kpi-value u-c-warning">{{ number_format($totalDue ?? 0, 2) }}</span>
                </div>
                <div class="comm-kpi-icon u-bg-warning-soft u-c-warning">
                    <i class="dripicons-warning"></i>
                </div>
            </div>
            <div class="comm-kpi-box">
                <div class="comm-kpi-info">
                    <span class="comm-kpi-title">{{ __("Total Invoiced") }}</span>
                    <span class="comm-kpi-value">{{ number_format(($totalPaid ?? 0) + ($totalDue ?? 0), 2) }}</span>
                </div>
                <div class="comm-kpi-icon u-bg-primary-soft u-c-primary">
                    <i class="dripicons-archive"></i>
                </div>
            </div>
        </div>

        <!-- Main Register Card -->
        <div class="comm-register-card">
            <!-- Sleek Inline Filter Bar -->
            <div class="comm-table-filter-bar" id="filter-card">
                <div class="filter-item">
                    <label><i class="dripicons-calendar text-muted"></i></label>
                    <input type="text" class="daterangepicker-field form-control" value="{{$starting_date}} To {{$ending_date}}" required />
                    <input type="hidden" name="starting_date" value="{{$starting_date}}" />
                    <input type="hidden" name="ending_date" value="{{$ending_date}}" />
                </div>
                <div class="filter-item @if(\Auth::user()->role_id > 2){{'d-none'}}@endif">
                    <label>{{__('db.Warehouse')}}:</label>
                    <select id="warehouse_id" name="warehouse_id" class="form-control u-w-130px">
                        <option value="0">{{__('db.All Warehouse')}}</option>
                        @foreach($lims_warehouse_list as $warehouse)
                            <option value="{{$warehouse->id}}">{{$warehouse->name}}</option>
                        @endforeach
                    </select>
                </div>
                <div class="filter-item">
                    <label>{{__('db.Sale Status')}}:</label>
                    <select id="sale-status" class="form-control u-w-110px" name="sale_status">
                        <option value="0">{{__('db.All')}}</option>
                        <option value="1">{{__('db.Completed')}}</option>
                        <option value="2" @selected(request('view') === 'orders')>{{__('db.Pending')}}</option>
                        <option value="4">{{__('db.Returned')}}</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label>{{__('db.Payment Status')}}:</label>
                    <select id="payment-status" class="form-control u-w-100px" name="payment_status">
                        <option value="0">{{__('db.All')}}</option>
                        <option value="1">{{__('db.Pending')}}</option>
                        <option value="2">{{__('db.Due')}}</option>
                        <option value="3">{{__('db.Partial')}}</option>
                        <option value="4">{{__('db.Paid')}}</option>
                    </select>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary ml-auto" id="btn-quick-refresh" title="Reload Register">
                    <i class="dripicons-clockwise"></i>
                </button>
            </div>

            <!-- Sticky Header Table Viewport -->
            <div class="comm-table-viewport">
                <table id="sale-table" class="table sale-list mt-0 u-w-100pct">
                    <thead>
                        <tr>
                            <th class="not-exported"></th>
                            <th class="not-exported">{{__('db.action')}}</th>
                            <th>{{__('db.date')}}</th>
                            <th>{{__('db.reference')}}</th>
                            @if($labReceiptEnabled)
                                <th>{{ $labNoLabel }}</th>
                            @endif
                            <th>{{__('db.Created By')}}</th>
                            <th>{{__('db.customer')}}</th>
                            <th>{{__('db.Warehouse')}}</th>
                            @if ($general_setting->show_products_details_in_sales_table)
                                <th>{{__('db.Products')}}</th>
                                <th>{{__('db.Quantity')}}</th>
                            @endif
                            <th>{{__('db.Sale Status')}}</th>
                            <th>{{__('db.Payment Status')}}</th>
                            <th>{{__('db.Payment Method')}}</th>
                            <th>{{__('db.Currency')}}/{{__('db.Exchange Rate')}}</th>
                            <th>{{__('db.Delivery Status')}}</th>
                            <th>{{__('db.grand total')}}</th>
                            <th>{{__('db.Returned Amount')}}</th>
                            <th>{{__('db.Paid')}}</th>
                            <th>{{__('db.Due')}}</th>
                            <th>Bale No.</th>
                            <th>Transporter</th>
                            @foreach($custom_fields as $fieldName)
                            <th>{{$fieldName}}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tfoot class="tfoot active">
                        <th></th>
                        <th>{{__('db.Total')}}</th>
                        <th></th>
                        <th></th>
                        @if($labReceiptEnabled)
                            <th></th>
                        @endif
                        <th></th>
                        <th></th>
                        <th></th>
                        @if ($general_setting->show_products_details_in_sales_table)
                            <th></th>
                            <th></th>
                        @endif
                        <th></th>
                        <th></th>
                        <th></th>
                        <th></th>
                        <th></th>
                        <th></th>
                        <th></th>
                        <th></th>
                        <th></th>
                        @foreach($custom_fields as $fieldName)
                        <th></th>
                        @endforeach
                        <th></th><th></th>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

</section>

<!-- UNIVERSAL POSTED DOCUMENT REVERSAL MODAL (SALES) -->
<div class="modal fade text-left" id="document-delete-modal" tabindex="-1" role="dialog" aria-labelledby="document-reversal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow-lg reversal-modal-content">
            <div class="modal-header border-bottom py-3 px-4 d-flex align-items-center justify-content-between bg-white">
                <h5 class="modal-title font-weight-bold text-dark mb-0 d-flex align-items-center" id="document-reversal-title">
                    <span id="reversal-modal-title"><i class="dripicons-return text-danger mr-2"></i> Reverse Sales Invoice</span>
                </h5>
                <button type="button" class="close p-0 m-0 reversal-close-btn" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            
            <!-- ACTIVE REVERSAL FORM VIEW (For posted, un-reversed invoices) -->
            <div id="reversal-active-view" class="modal-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                    <span class="text-muted small text-uppercase font-weight-bold reversal-doc-label">Document</span>
                    <span id="del-modal-ref" class="font-weight-bold text-dark font-monospace u-fs-15px">POS-00000</span>
                </div>

                <p class="text-muted small mb-3 reversal-lead-text">
                    This action will reverse the accounting and applicable stock transactions. The original invoice and reversal history will be retained.
                </p>

                <!-- GST E-Invoice Advisory -->
                <div id="reversal-einvoice-notice" class="alert alert-info py-2 px-3 small mb-3 border-0 reversal-notice-box" style="display: none;">
                    <i class="dripicons-information text-info mr-1"></i>
                    <strong>GST Compliance Notice:</strong> If an E-Invoice IRN was generated over 24 hours ago, cancellation on the government portal is barred. An official Credit Note (Sales Return) must be issued for statutory tax reconciliation.
                </div>

                <!-- Dependency Notification: Paid Amount / Attached Receipts -->
                <div id="reversal-payment-notice" class="alert alert-warning py-2 px-3 small mb-3 border-0 reversal-notice-box" style="display: none;">
                    <i class="dripicons-warning text-warning mr-1"></i>
                    <strong>Payment Settlements:</strong> This invoice has recorded payments (<span id="reversal-paid-amount" class="font-weight-bold"></span>). Associated payment settlement journals will be reversed while preserving original payment receipts in history.
                </div>

                <!-- Reversal Form Fields -->
                <div class="form-group mb-3">
                    <label class="small text-muted font-weight-bold mb-1" for="del-reversal-date">Reversal Date *</label>
                    <input type="date" id="del-reversal-date" class="form-control form-control-sm" value="{{ date('Y-m-d') }}">
                </div>

                <div class="form-group mb-3">
                    <label class="small text-muted font-weight-bold mb-1" for="del-reversal-reason">Reason for Reversal *</label>
                    <textarea id="del-reversal-reason" class="form-control form-control-sm" rows="3" placeholder="Enter the reason for reversing this invoice" maxlength="500"></textarea>
                </div>

                <!-- Reversal Requirements Preview Box (Toggled via button) -->
                <div id="reversal-requirements-preview" class="p-3 bg-light rounded border mb-3 small" style="display: none;">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <strong class="text-dark"><i class="dripicons-checklist text-primary mr-1"></i> Reversal Impact Checklist</strong>
                        <span class="badge badge-success px-2 py-1">Ready</span>
                    </div>
                    <ul class="list-unstyled mb-0 text-muted reversal-preview-list">
                        <li><i class="dripicons-checkmark text-success mr-1"></i> <strong>General Ledger:</strong> Counterbalancing journal entries will be posted.</li>
                        <li><i class="dripicons-checkmark text-success mr-1"></i> <strong>Inventory:</strong> Dispatched goods will be restored to warehouse stock.</li>
                        <li><i class="dripicons-checkmark text-success mr-1"></i> <strong>Settlements:</strong> Customer payment receipts will be unlinked.</li>
                        <li><i class="dripicons-checkmark text-success mr-1"></i> <strong>Audit Compliance:</strong> Document reference &amp; logs remain permanently in ledger.</li>
                    </ul>
                </div>

                <!-- Modal Action Buttons matching Image 3 -->
                <div class="d-flex justify-content-between align-items-center pt-2 mt-2 border-top">
                    <button type="button" class="btn btn-sm btn-outline-secondary px-3" id="btn-reversal-clear">Clear</button>
                    <div>
                        <button type="button" class="btn btn-sm btn-outline-info mr-2" id="btn-preview-requirements">
                            <i class="dripicons-preview mr-1"></i> Preview reversal requirements
                        </button>
                        <button type="button" class="btn btn-sm btn-danger px-3 font-weight-bold" id="btn-confirm-reversal">
                            <i class="dripicons-return mr-1"></i> Confirm Reversal
                        </button>
                    </div>
                </div>

                <div class="text-center mt-3 pt-1">
                    <small class="text-muted reversal-disclaimer">
                        Statutory Accounting Standard: Posted vouchers cannot be deleted. All adjustments are made via auditable reversals.
                    </small>
                </div>
            </div>

            <!-- REVERSAL HISTORY VIEW (For already reversed invoices) -->
            <div id="reversal-history-view" class="modal-body p-4" style="display: none;">
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                    <span class="text-muted small text-uppercase font-weight-bold reversal-doc-label">Document</span>
                    <span id="del-hist-ref" class="font-weight-bold text-dark font-monospace u-fs-15px">POS-00000</span>
                </div>

                <div class="alert alert-secondary py-2 px-3 small mb-3 border-0 d-flex align-items-center justify-content-between reversal-notice-box">
                    <div><i class="dripicons-lock mr-1 text-secondary"></i> <strong>Status:</strong> Document has been reversed</div>
                    <span class="badge badge-secondary px-2 py-1">REVERSED</span>
                </div>

                <div class="p-3 bg-light rounded border mb-3 small">
                    <div class="mb-2">
                        <span class="text-muted font-weight-bold">Reversed On:</span>
                        <span id="del-hist-date" class="text-dark ml-1 font-weight-bold"></span>
                    </div>
                    <div>
                        <span class="text-muted font-weight-bold">Reason for Reversal:</span>
                        <div id="del-hist-reason" class="text-dark mt-1 p-2 bg-white rounded border font-italic"></div>
                    </div>
                </div>

                <p class="text-muted small mb-0 reversal-lead-text">
                    In accordance with accounting laws, the original voucher, reversing journal entries, and inventory restorations are preserved permanently in the audit trail.
                </p>

                <div class="d-flex justify-content-end pt-3 mt-3 border-top">
                    <button type="button" class="btn btn-secondary btn-sm px-4" data-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
</div>

@if($labReceiptEnabled)
<!-- QUICK EDIT / AUTO-ASSIGN LAB NO. MODAL -->
<div class="modal fade text-left" id="quick-edit-lab-no-modal" tabindex="-1" role="dialog" aria-labelledby="quickEditLabModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
        <div class="modal-content">
            <div class="modal-header py-2 px-3">
                <h5 class="modal-title font-weight-bold u-fs-13px" id="quickEditLabModalLabel">
                    <i class="dripicons-article text-primary mr-1"></i> Update {{ $labNoLabel }}
                </h5>
                <button type="button" class="close u-fs-18px" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="quick-edit-lab-no-form">
                <div class="modal-body py-3 px-3">
                    <input type="hidden" id="quick-lab-sale-id">
                    <div class="small text-muted mb-2">
                        Bill / Order: <strong class="text-dark" id="quick-lab-order-no">—</strong>
                    </div>
                    <div class="form-group mb-2">
                        <label for="quick-lab-no-input" class="small font-weight-bold mb-1">{{ $labNoLabel }}</label>
                        <div class="input-group input-group-sm">
                            <input type="text" id="quick-lab-no-input" class="form-control" maxlength="64" placeholder="Enter number or click Auto" autocomplete="off">
                            <div class="input-group-append">
                                <button type="button" id="quick-lab-auto-btn" class="btn btn-outline-info" title="Assign next sequential number">
                                    <i class="dripicons-clockwise"></i> Auto
                                </button>
                            </div>
                        </div>
                    </div>
                    <div id="quick-lab-error" class="text-danger small font-weight-bold d-none"></div>
                </div>
                <div class="modal-footer py-2 px-3 d-flex justify-content-between">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Close</button>
                    <div class="d-flex u-gap-4px">
                        <button type="submit" id="quick-lab-save-btn" class="btn btn-sm btn-primary">Save</button>
                        <button type="button" id="quick-lab-save-print-btn" class="btn btn-sm btn-success" title="Save & Open Lab Receipt Sticker">
                            <i class="dripicons-print"></i> Save &amp; Print
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

<!-- Slide-Over Drawer: Charges, Transport & Remarks Modal -->
<div class="modal fade right" id="charges-drawer" tabindex="-1" role="dialog" aria-labelledby="chargesDrawerLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-slideout modal-md" role="document">
        <div class="modal-content u-r-10px-0-0-10px u-b-none u-sh-4px-0-20px-rgba-0-0-0-0_15">
            <div class="modal-header u-bg-surface-2 u-bb-1px-solid-border u-p-12px-18px">
                <h5 class="modal-title font-weight-bold u-fs-14px u-c-text" id="chargesDrawerLabel">
                    <i class="dripicons-gear text-primary mr-1"></i> Charges, Transport & Remarks
                </h5>
                <button type="button" class="close u-fs-18px" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body u-p-16px-20px u-fs-12px">
                <ul class="nav nav-tabs mb-3" id="drawerTabs" role="tablist">
                    <li class="nav-item">
                        <a class="nav-link active font-weight-bold u-fs-11_5px u-p-6px-12px" id="tab-transport" data-toggle="tab" href="#pane-transport" role="tab">Transport & Logistics</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link font-weight-bold u-fs-11_5px u-p-6px-12px" id="tab-remarks" data-toggle="tab" href="#pane-remarks" role="tab">Notes & Remarks</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link font-weight-bold u-fs-11_5px u-p-6px-12px" id="tab-settlement" data-toggle="tab" href="#pane-settlement" role="tab">Payment</a>
                    </li>
                </ul>

                <div class="tab-content" id="drawerTabContent">
                    <!-- Transport Tab -->
                    <div class="tab-pane fade show active" id="pane-transport" role="tabpanel">
                        @if(!empty($isTextileProfile))
                        <div class="form-row">
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold">Bale No</label>
                                <input type="text" id="drawer-bale-no" class="form-control form-control-sm" placeholder="e.g. BL-101">
                            </div>
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold">No. of Bales</label>
                                <input type="number" id="drawer-no-of-bales" class="form-control form-control-sm" placeholder="e.g. 5">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold" for="drawer-bundle-count">No. of Bundles</label>
                                <input type="number" id="drawer-bundle-count" class="form-control form-control-sm" min="0" placeholder="e.g. 12">
                            </div>
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold" for="drawer-vehicle-number">Vehicle No.</label>
                                <input type="text" id="drawer-vehicle-number" class="form-control form-control-sm" maxlength="30" placeholder="e.g. TN39 AB 1234">
                            </div>
                        </div>
                        @else
                        <input type="hidden" id="drawer-bale-no" value="">
                        <input type="hidden" id="drawer-no-of-bales" value="">
                        <input type="hidden" id="drawer-bundle-count" value="">
                        <div class="form-row">
                            <div class="form-group col-md-12 mb-2">
                                <label class="text-muted font-weight-bold" for="drawer-vehicle-number">Vehicle No.</label>
                                <input type="text" id="drawer-vehicle-number" class="form-control form-control-sm" maxlength="30" placeholder="e.g. TN39 AB 1234">
                            </div>
                        </div>
                        @endif
                        <div class="form-row">
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold">LR No.</label>
                                <input type="text" id="drawer-lr-no" class="form-control form-control-sm" placeholder="Lorry Receipt No">
                            </div>
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold">LR Date</label>
                                <input type="date" id="drawer-lr-date" class="form-control form-control-sm" value="{{ date('Y-m-d') }}">
                            </div>
                        </div>
                        <div class="form-group mb-2">
                            <label class="text-muted font-weight-bold">Transporter Name</label>
                            <input type="text" id="drawer-transporter-name" class="form-control form-control-sm" placeholder="e.g. VRL Logistics">
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold">Station To / Destination</label>
                                <input type="text" id="drawer-station-to" class="form-control form-control-sm" placeholder="Delivery station">
                            </div>
                            <div class="form-group col-md-6 mb-2">
                                <label class="text-muted font-weight-bold">Order No</label>
                                <input type="text" id="drawer-order-no" class="form-control form-control-sm" placeholder="Purchase/Work Order">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-4 mb-2">
                                <label class="text-muted font-weight-bold">Credit Days</label>
                                <input type="number" id="drawer-credit-days" class="form-control form-control-sm" placeholder="e.g. 30">
                            </div>
                            <div class="form-group col-md-4 mb-2">
                                <label class="text-muted font-weight-bold" for="drawer-cd-percent">Cash discount %</label>
                                <input type="number" id="drawer-cd-percent" class="form-control form-control-sm" min="0" max="100" step="0.01" placeholder="e.g. 2">
                            </div>
                            <div class="form-group col-md-4 mb-2">
                                <label class="text-muted font-weight-bold" for="drawer-cd-days">If paid within (days)</label>
                                <input type="number" id="drawer-cd-days" class="form-control form-control-sm" min="0" max="365" placeholder="e.g. 7">
                            </div>
                        </div>
                        <div class="form-group mb-2">
                            <label class="text-muted font-weight-bold" for="drawer-supply-type">Supply type</label>
                            <select id="drawer-supply-type" class="form-control form-control-sm" title="Exports and SEZ supplies are zero-rated. Under LUT no IGST is charged; the LUT number comes from Settings › GST.">
                                <option value="">Domestic</option>
                                <option value="export_lut">Export under LUT (no IGST)</option>
                                <option value="export_igst">Export with IGST paid</option>
                                <option value="sez_lut">SEZ supply under LUT (no IGST)</option>
                                <option value="sez_igst">SEZ supply with IGST paid</option>
                            </select>
                        </div>
                    </div>

                    <!-- Remarks Tab -->
                    <div class="tab-pane fade" id="pane-remarks" role="tabpanel">
                        <div class="form-group mb-2">
                            <label class="text-muted font-weight-bold">Standard Remark</label>
                            <select id="drawer-std-remark-select" class="form-control form-control-sm mb-2">
                                <option value="">-- Choose Preset Remark --</option>
                                @foreach($standardRemarks as $sr)
                                    <option value="{{ $sr->remark }}">{{ $sr->remark }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group mb-2">
                            <label class="text-muted font-weight-bold">Custom Remarks / Notes</label>
                            <textarea id="drawer-note" class="form-control form-control-sm" rows="4" placeholder="Enter terms, delivery instructions, or notes..."></textarea>
                        </div>
                    </div>

                    <!-- Payment / Account Tab -->
                    <div class="tab-pane fade" id="pane-settlement" role="tabpanel">
                        <div class="form-group mb-2">
                            <label for="drawer-paying-method" class="text-muted font-weight-bold">Payment Method</label>
                            <select id="drawer-paying-method" class="form-control form-control-sm">
                                <option value="Credit">Credit / Unpaid</option>
                                <option value="Cash">Cash</option>
                                <option value="Bank">Bank</option>
                                <option value="Cheque">Cheque</option>
                                <option value="Credit Card">Credit Card</option>
                            </select>
                        </div>
                        <div class="form-group mb-2">
                            <label class="text-muted font-weight-bold">Paying Account</label>
                            <select id="drawer-account-id" class="form-control form-control-sm">
                                @foreach($lims_account_list as $acc)
                                    <option value="{{ $acc->id }}">{{ $acc->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group mb-2">
                            <label class="text-muted font-weight-bold">Paid Outflow Amount (₹)</label>
                            <input type="number" step="0.01" id="drawer-paid-amount" class="form-control form-control-sm" value="0.00">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer u-bg-surface-2 u-bt-1px-solid-border u-p-10px-18px">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Close</button>
                <button type="button" class="btn btn-sm btn-primary u-bg-primary u-bc-primary" id="btn-save-drawer-details" data-dismiss="modal">Apply Details</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Sale Details Preview (Neat & Beautiful Unified Voucher Card) -->
<div id="sale-details" tabindex="-1" role="dialog" aria-labelledby="saleDetailsLabel" aria-hidden="true" class="modal fade text-left">
    <div role="document" class="modal-dialog voucher-modal-dialog">
        <div class="voucher-preview-card">
            <!-- Modal Header -->
            <div class="voucher-preview-header">
                <div class="voucher-header-main">
                    <div class="voucher-icon-badge sales">
                        <i class="dripicons-cart"></i>
                    </div>
                    <div>
                        <h4 class="voucher-doc-title">
                            <span>Sales Invoice</span>
                            <span id="sale-details-ref-badge" class="voucher-ref-badge">#REF</span>
                        </h4>
                        <div class="voucher-badges-strip">
                            <span id="sale-details-status-badge" class="badge badge-success">Completed</span>
                            <span id="sale-details-nongst-badge" class="badge badge-info" style="{{ 'display:none; background:#0284c7; color:#fff;' }}">Non-GST</span>
                            <span id="sale-details-date-text" class="text-muted small"></span>
                        </div>
                    </div>
                </div>
                <div class="voucher-actions-toolbar">
                    <button type="button" id="sale-details-convert-gst-btn" class="btn btn-sm btn-outline-success mr-2 btn-convert-to-gst" style="{{ 'display:none;' }}" title="Convert Non-GST Bill to standard GST Bill">
                        <i class="dripicons-clockwise mr-1"></i> Convert to GST Bill
                    </button>
                    <a href="#" id="sale-details-lab-receipt-btn" class="voucher-print-btn" title="Print Optical Lab Receipt" style="{{ 'display: none;' }}" target="_blank">
                        <i class="dripicons-article"></i> Lab Receipt
                    </a>
                    <a href="#" id="sale-details-shipping-label-btn" class="voucher-print-btn" title="Print Shipping Label / Packing Slip" style="{{ 'display: none;' }}" target="_blank">
                        <i class="dripicons-box"></i> Shipping Label
                    </a>
                    <a href="#" id="sale-details-edit-btn" class="voucher-edit-btn" title="Open Full Bill in Edit Mode">
                        <i class="dripicons-document-edit"></i> Edit Bill
                    </a>
                    <button type="button" id="sale-print-btn" class="voucher-print-btn" title="Print Invoice">
                        <i class="dripicons-print"></i> {{__('db.Print')}}
                    </button>
                    <button type="button" data-dismiss="modal" aria-label="Close" class="voucher-close-btn">
                        <i class="dripicons-cross"></i>
                    </button>
                </div>
            </div>

            <!-- Modal Body -->
            <div id="sale-details-print-area" class="voucher-preview-body">
                <!-- Two-column info cards -->
                <div class="voucher-info-grid">
                    <div class="voucher-info-card">
                        <div class="voucher-info-card-title">
                            <i class="dripicons-user text-primary"></i> Customer (Billed To)
                        </div>
                        <div id="sale-details-customer-name" class="voucher-party-name">—</div>
                        <div id="sale-details-customer-company" class="voucher-info-line text-muted"></div>
                        <div id="sale-details-customer-gstin" class="voucher-info-line text-primary font-weight-bold" style="display: none;"></div>
                        <div id="sale-details-customer-phone" class="voucher-info-line"></div>
                        <div id="sale-details-customer-address" class="voucher-info-line"></div>
                        <div id="sale-details-end-user-name" class="voucher-info-line text-dark font-weight-bold" style="display: none;"></div>
                        <div id="sale-details-order-no" class="voucher-info-line text-muted" style="display: none;"></div>
                    </div>

                    <div class="voucher-info-card">
                        <div class="voucher-info-card-title">
                            <i class="dripicons-clipboard text-primary"></i> Voucher Meta &amp; Dispatch
                        </div>
                        <div class="voucher-meta-row">
                            <span class="voucher-meta-label">Invoice Date:</span>
                            <span id="sale-details-date-val" class="voucher-meta-val">—</span>
                        </div>
                        <div class="voucher-meta-row">
                            <span class="voucher-meta-label">Warehouse / Godown:</span>
                            <span id="sale-details-warehouse-val" class="voucher-meta-val">—</span>
                        </div>
                        <div class="voucher-meta-row">
                            <span class="voucher-meta-label">Biller / Store:</span>
                            <span id="sale-details-biller-val" class="voucher-meta-val">—</span>
                        </div>
                        <div class="voucher-meta-row">
                            <span class="voucher-meta-label">Created By:</span>
                            <span id="sale-details-user-val" class="voucher-meta-val">—</span>
                        </div>
                    </div>
                </div>

                <!-- Products Table -->
                <div class="voucher-table-wrap">
                    <table class="table voucher-items-table product-sale-list">
                        <thead>
                            <tr>
                                <th class="u-w-45px text-center">#</th>
                                <th>{{__('db.product')}}</th>
                                <th class="u-w-110px">{{__('db.Batch No')}}</th>
                                <th class="u-w-95px text-right">Qty</th>
                                <th class="u-w-110px text-right">{{__('db.Unit Price')}}</th>
                                <th class="u-w-110px text-right">{{__('db.Tax')}}</th>
                                <th class="u-w-95px text-right">{{__('db.Discount')}}</th>
                                <th class="u-w-120px text-right">{{__('db.Subtotal')}}</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>

                <!-- Financial Totals & Notes -->
                <div class="voucher-bottom-grid">
                    <div class="voucher-notes-card">
                        <div class="voucher-notes-title">
                            <i class="dripicons-document text-muted"></i> Voucher Notes &amp; Remarks
                        </div>
                        <p id="sale-details-notes-val" class="voucher-notes-text">No remarks recorded for this bill.</p>
                    </div>

                    <div class="voucher-totals-card">
                        <div class="voucher-totals-row">
                            <span>Total Items Price:</span>
                            <strong id="sale-details-items-price">₹0.00</strong>
                        </div>
                        <div class="voucher-totals-row">
                            <span>Order Tax:</span>
                            <span id="sale-details-order-tax">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row">
                            <span>Order Discount:</span>
                            <span id="sale-details-order-discount">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row">
                            <span>Shipping / Freight:</span>
                            <span id="sale-details-shipping-cost">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row" id="sale-details-fitting-row" style="display: none;">
                            <span>Fitting Charge:</span>
                            <span id="sale-details-fitting-cost">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row" id="sale-details-tinting-row" style="display: none;">
                            <span>Tinting Cost:</span>
                            <span id="sale-details-tinting-cost">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row grand-total-row">
                            <span>Grand Total:</span>
                            <span id="sale-details-grand-total">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row">
                            <span>Paid Amount:</span>
                            <span id="sale-details-paid-amount" class="text-success font-weight-bold">₹0.00</span>
                        </div>
                        <div class="voucher-totals-row due-row" id="sale-details-due-row">
                            <span>Balance Due:</span>
                            <span id="sale-details-due-amount">₹0.00</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Row Detail Modal (Batch, Expiry, Serial/IMEI, Discount) -->
<div id="row-detail-modal" tabindex="-1" role="dialog" aria-hidden="true" class="modal fade text-left">
    <div class="modal-dialog u-maxw-480px">
        <div class="modal-content u-r-10px u-b-1px-solid-border-strong">
            <div class="modal-header d-flex align-items-center justify-content-between u-bg-surface-2 u-p-12px-18px u-bb-1px-solid-border">
                <h5 class="modal-title u-fs-14px u-fw-700 u-c-text u-d-flex u-items-center u-gap-8px">
                    <i class="dripicons-pencil u-c-primary"></i> <span id="row-detail-modal-title">Item Details</span>
                </h5>
                <button type="button" class="close u-fs-20px u-ol-none" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body u-p-16px-18px">
                <input type="hidden" id="modal-target-row-id" value="">
                <div class="form-group mb-2">
                    <label class="u-fs-11px u-fw-700 u-c-text-2 u-mb-2px">Batch Number</label>
                    <input type="text" id="modal-row-batch" class="form-control form-control-sm u-h-32px u-fs-12px" placeholder="e.g. BATCH-2026-01">
                </div>
                <div class="form-group mb-2">
                    <label class="u-fs-11px u-fw-700 u-c-text-2 u-mb-2px">Expiry Date</label>
                    <input type="date" id="modal-row-expire" class="form-control form-control-sm u-h-32px u-fs-12px">
                </div>
                <div class="form-group mb-2">
                    <label class="u-fs-11px u-fw-700 u-c-text-2 u-mb-2px">IMEI / Serial Numbers</label>
                    <textarea id="modal-row-imei" class="form-control form-control-sm u-fs-12px" rows="2" placeholder="Comma separated IMEIs or serials"></textarea>
                </div>
                <div class="form-group mb-0">
                    <label class="u-fs-11px u-fw-700 u-c-text-2 u-mb-2px">Item Discount (₹)</label>
                    <input type="number" id="modal-row-discount" class="form-control form-control-sm u-h-32px u-fs-12px" placeholder="0.00" step="0.01">
                </div>
            </div>
            <div class="modal-footer d-flex align-items-center justify-content-between u-bg-surface-2 u-p-10px-18px u-bt-1px-solid-border">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary u-bg-primary u-bc-primary u-fw-600" id="btn-save-row-detail">
                    Save Details
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Multi-Item Selection Modal (Optech Grid) -->
<div id="multi-item-modal" tabindex="-1" role="dialog" aria-hidden="true" class="modal fade text-left">
    <div class="modal-dialog modal-lg u-maxw-850px">
        <div class="modal-content u-r-10px u-b-1px-solid-border-strong">
            <div class="modal-header d-flex align-items-center justify-content-between u-bg-surface-2 u-p-12px-18px u-bb-1px-solid-border">
                <div>
                    <h5 class="modal-title u-fs-14px u-fw-700 u-c-text u-d-flex u-items-center u-gap-8px u-m-0">
                        <i class="dripicons-menu u-c-primary"></i> Multi-Item Fast Batch Picker
                    </h5>
                    <div class="u-fs-11_5px u-c-text-muted u-mt-2px">
                        Select multiple products with quantities and insert them all at once into the voucher table.
                    </div>
                </div>
                <button type="button" class="close u-fs-20px u-ol-none" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body u-p-14px-18px">
                <div class="d-flex align-items-center justify-content-between gap-3 mb-3">
                    <div class="u-pos-relative u-flex-1">
                        <i class="fa fa-search text-muted u-pos-absolute u-left-10px u-top-50pct u-tf-translatey-50pct u-fs-12px"></i>
                        <input type="text" id="multi-item-filter" class="form-control form-control-sm u-pl-30px u-h-32px u-fs-12px" placeholder="Filter items by name or code...">
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge badge-light border u-fs-11px u-p-5px-8px" id="multi-item-count-badge">0 selected</span>
                    </div>
                </div>
                <div class="table-responsive u-maxh-360px u-ovy-auto u-b-1px-solid-border u-r-6px">
                    <table class="table table-sm table-hover mb-0 u-fs-12px" id="multi-item-table">
                        <thead class="u-bg-surface-3 u-pos-sticky u-top-0 u-z-10">
                            <tr>
                                <th class="u-w-36px u-ta-center">
                                    <input type="checkbox" id="multi-item-select-all">
                                </th>
                                <th class="u-minw-240px">Item Name</th>
                                <th class="u-w-130px">Item Code</th>
                                <th class="u-w-110px u-ta-right">Rate</th>
                                <th class="u-w-90px u-ta-center">Qty</th>
                                <th class="u-w-70px u-ta-center">Unit</th>
                            </tr>
                        </thead>
                        <tbody id="multi-item-tbody">
                            <!-- Populated dynamically via JS from allProducts -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer d-flex align-items-center justify-content-between u-bg-surface-2 u-p-10px-18px u-bt-1px-solid-border">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary u-bg-primary u-bc-primary u-fw-600" id="btn-add-selected-items">
                    + Add Selected Items to Voucher
                </button>
            </div>
<!-- Unified Executive Add Product Modal (Catalog Master) -->
@include('backend.product.partials.quick_create_modal', ['billUsage' => 'sale'])

<!-- Quick Create Category Modal (Inline) -->
<div id="quick-create-category-modal" tabindex="-1" role="dialog" aria-hidden="true" class="modal fade text-left u-z-1065">
    <div class="modal-dialog modal-dialog-centered u-maxw-380px">
        <div class="modal-content u-r-10px u-b-1px-solid-border-strong u-sh-0-12px-30px-rgba-0-0-0-0_25">
            <div class="modal-header d-flex align-items-center justify-content-between u-bg-surface-2 u-p-12px-18px u-bb-1px-solid-border">
                <h5 class="modal-title font-weight-bold u-fs-13_5px u-c-text u-m-0">
                    <i class="dripicons-plus text-primary mr-1"></i> Create New Category
                </h5>
                <button type="button" class="close u-fs-18px u-ol-none" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body u-p-16px-18px">
                <div class="form-group mb-0">
                    <label class="u-fs-11_5px u-fw-600 u-c-text-2 u-mb-4px">Category Name *</label>
                    <input type="text" id="quick-cat-name-input" class="form-control u-h-34px u-fs-12_5px" placeholder="e.g. Raw Material, Yarn...">
                </div>
            </div>
            <div class="modal-footer d-flex align-items-center justify-content-between u-bg-surface-2 u-p-10px-18px u-bt-1px-solid-border">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary u-bg-primary u-bc-primary u-fw-600" id="btn-submit-quick-cat">
                    Save Category
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Quick Create Brand Modal (Inline) -->
<div id="quick-create-brand-modal" tabindex="-1" role="dialog" aria-hidden="true" class="modal fade text-left u-z-1065">
    <div class="modal-dialog modal-dialog-centered u-maxw-380px">
        <div class="modal-content u-r-10px u-b-1px-solid-border-strong u-sh-0-12px-30px-rgba-0-0-0-0_25">
            <div class="modal-header d-flex align-items-center justify-content-between u-bg-surface-2 u-p-12px-18px u-bb-1px-solid-border">
                <h5 class="modal-title font-weight-bold u-fs-13_5px u-c-text u-m-0">
                    <i class="dripicons-plus text-primary mr-1"></i> Create New Brand
                </h5>
                <button type="button" class="close u-fs-18px u-ol-none" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body u-p-16px-18px">
                <div class="form-group mb-0">
                    <label class="u-fs-11_5px u-fw-600 u-c-text-2 u-mb-4px">Brand Title *</label>
                    <input type="text" id="quick-brand-title-input" class="form-control u-h-34px u-fs-12_5px" placeholder="e.g. Raymond, Vardhman...">
                </div>
            </div>
            <div class="modal-footer d-flex align-items-center justify-content-between u-bg-surface-2 u-p-10px-18px u-bt-1px-solid-border">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary u-bg-primary u-bc-primary u-fw-600" id="btn-submit-quick-brand">
                    Save Brand
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Quick Create Party Modal (Inline Popup with All Options) -->
<div id="quick-create-party-modal" tabindex="-1" role="dialog" aria-hidden="true" class="modal fade text-left u-z-1065">
    <div class="modal-dialog modal-dialog-centered u-maxw-820px">
        <div class="modal-content u-r-10px u-b-1px-solid-border-strong u-sh-0-16px-40px-rgba-0-0-0-0_22 u-ov-hidden">
            <div class="modal-header d-flex align-items-center justify-content-between u-bg-surface-2 u-p-12px-20px u-bb-1px-solid-border">
                <div>
                    <h5 class="modal-title font-weight-bold u-fs-14_5px u-c-text u-m-0">
                        <span id="quick-party-modal-title"><i class="fa fa-user-plus text-primary mr-1"></i> Add Customer</span>
                    </h5>
                    <small class="text-muted italic d-block u-fs-11px u-mt-2px">The field labels marked with * are required input fields.</small>
                </div>
                <button type="button" class="close u-fs-20px u-ol-none" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="quick-create-party-form">
                @csrf
                <input type="hidden" id="party_type_input" name="party_type" value="customer">
                <div class="modal-body u-p-16px-22px u-maxh-calc-85vh-120px u-ovy-auto">
                    
                    <!-- Top Options: Dual Nature & Customer Group (Cleanly Aligned Checkbox) -->
                    <div class="d-flex align-items-center justify-content-between mb-3 px-3 py-2 u-bg-surface-2 u-r-8px u-b-1px-solid-border">
                        <label for="party-both-checkbox" class="d-flex align-items-center mb-0 u-cur-pointer u-gap-9px u-us-none">
                            <input type="checkbox" id="party-both-checkbox" name="both" value="1" class="u-w-16px u-h-16px u-m-0 u-acc-primary u-cur-pointer">
                            <span class="font-weight-bold u-fs-12_5px u-c-text">Both Customer and Supplier</span>
                            <small class="text-muted ml-1 u-fs-11px">(creates linked account for reciprocal trade)</small>
                        </label>
                        <div id="party-customer-group-col">
                            <div class="d-flex align-items-center u-gap-8px">
                                <label class="u-fs-11_5px u-fw-700 u-c-text-2 u-ws-nowrap u-m-0">Customer Group *</label>
                                <select id="party-customer-group-id" name="customer_group_id" class="form-control form-control-sm u-h-30px u-fs-12px u-w-150px">
                                    @if(isset($lims_customer_group_all) && count($lims_customer_group_all))
                                        @foreach($lims_customer_group_all as $cg)
                                            <option value="{{ $cg->id }}">{{ $cg->name }}</option>
                                        @endforeach
                                    @else
                                        <option value="1">General</option>
                                    @endif
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Section 1: GSTIN Auto-Fill & Verification Hero Panel -->
                    <div class="mb-3 p-3 u-bg-surface-3 u-r-8px u-b-1px-solid-border-strong">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <label class="font-weight-bold text-uppercase mb-0 u-fs-11px u-ls-0_4px u-c-text-2">
                                <i class="fa fa-bolt text-warning mr-1"></i> GSTIN Auto-Fill & Statutory Verification
                            </label>
                            <span id="party-modal-gst-badge" class="badge u-fs-10_5px u-p-3px-8px" style="display:none"></span>
                        </div>
                        <div class="row align-items-center">
                            <div class="col-md-8">
                                <div class="input-group">
                                    <input type="text" id="party-vat-number" name="vat_number" class="form-control text-uppercase u-h-36px u-fs-13px u-ff-monospace u-fw-700 u-ls-0_5px" placeholder="Enter 15-char GSTIN (e.g. 33AIUPN6412D1ZA)" maxlength="15" autocomplete="off">
                                    <div class="input-group-append">
                                        <button type="button" id="btn-fetch-gstin" class="btn btn-primary u-bg-primary u-bc-primary u-h-36px u-fs-12px u-p-0-14px u-fw-700 u-d-flex u-items-center u-gap-5px" title="1-Click Auto-Fill all details from GST registry">
                                            <i class="fa fa-bolt"></i> <span>Fetch Details</span>
                                        </button>
                                        <a href="https://services.gst.gov.in/services/searchtp" target="_blank" id="btn-open-gst-portal" class="btn btn-outline-secondary u-h-36px u-fs-12px u-p-0-11px u-d-flex u-items-center" title="Verify on official Government GST Portal">
                                            <i class="fa fa-external-link"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="d-flex align-items-center u-gap-6px">
                                    <span class="text-muted u-fs-11_5px u-fw-600 u-ws-nowrap">PAN:</span>
                                    <input type="text" id="party-pan-display" readonly placeholder="Auto from GSTIN" class="form-control form-control-sm text-uppercase u-h-36px u-fs-12_5px u-ff-monospace u-fw-700 u-bg-surface-3 u-c-text">
                                </div>
                            </div>
                        </div>

                        <!-- Full-Width GSTIN Details & Badges Strip -->
                        <div id="party-gst-preview-strip" class="mt-2 p-2 u-r-6px u-b-1px-solid-border-strong u-bg-surface" style="display:none">
                            <div class="d-flex align-items-center flex-wrap u-gap-6px">
                                <span id="gst-strip-state" class="badge badge-info u-fs-11px u-fw-600 u-p-4px-8px"></span>
                                <span id="gst-strip-const" class="badge badge-dark u-fs-11px u-fw-600 u-p-4px-8px"></span>
                                <span id="gst-strip-tax" class="badge badge-primary u-fs-11px u-fw-600 u-p-4px-8px"></span>
                                <span id="gst-strip-status" class="badge u-fs-11px u-fw-700 u-p-4px-8px" style="display:none"></span>
                                <span id="gst-strip-taxpayer" class="badge badge-secondary u-fs-11px u-fw-600 u-p-4px-8px" style="display:none"></span>
                                <span id="gst-strip-regdate" class="badge badge-light border u-fs-11px u-fw-600 u-p-4px-8px" style="display:none"></span>
                                <span id="gst-strip-cancdate" class="badge badge-danger u-fs-11px u-fw-600 u-p-4px-8px" style="display:none"></span>
                                <span id="gst-strip-filing" class="badge badge-light border u-fs-11px u-fw-600 u-p-4px-8px" style="display:none"></span>
                                <span id="gst-strip-nature" class="badge badge-light border u-fs-11px u-fw-600 u-p-4px-8px" style="display:none"></span>
                            </div>
                            <div id="gst-strip-msg" class="text-muted mt-2 u-fs-11_5px u-lh-1_4"></div>
                        </div>
                    </div>

                    <!-- Section 2: Business & Identification Details -->
                    <div class="row">
                        <div class="col-md-6">
                            <div class="compact-field-block">
                                <label>Name / Contact Person *</label>
                                <input type="text" id="party-name" name="name" class="form-control u-h-34px u-fs-12_5px" placeholder="Contact or Customer Name" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="compact-field-block">
                                <label>Company / Trade Name *</label>
                                <input type="text" id="party-company-name" name="company_name" class="form-control u-h-34px u-fs-12_5px" placeholder="Company / Trade Name" required>
                            </div>
                        </div>
                    </div>

                    <!-- Section 3: Contact Details -->
                    <div class="row">
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>Phone Number *</label>
                                <input type="text" id="party-phone-number" name="phone_number" class="form-control u-h-34px u-fs-12_5px" placeholder="Primary Phone" required>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>Email</label>
                                <input type="email" id="party-email" name="email" class="form-control u-h-34px u-fs-12_5px" placeholder="email@example.com">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>WhatsApp Number</label>
                                <input type="text" id="party-wa-number" name="wa_number" class="form-control u-h-34px u-fs-12_5px" placeholder="WhatsApp Number">
                            </div>
                        </div>
                    </div>

                    <!-- Section 4: Registered Address Details (Auto-Filled) -->
                    <div class="row">
                        <div class="col-md-8">
                            <div class="compact-field-block">
                                <label>Street Address *</label>
                                <input type="text" id="party-address" name="address" class="form-control u-h-34px u-fs-12_5px" placeholder="Building / Street / Door No / Locality" required>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>City *</label>
                                <input type="text" id="party-city" name="city" class="form-control u-h-34px u-fs-12_5px" placeholder="City" required>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>State *</label>
                                <input type="text" id="party-state" name="state" class="form-control u-h-34px u-fs-12_5px" placeholder="State">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>Postal / PIN Code</label>
                                <input type="text" id="party-postal-code" name="postal_code" class="form-control u-h-34px u-fs-12_5px" placeholder="PIN Code">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>Country</label>
                                <input type="text" id="party-country" name="country" class="form-control u-h-34px u-fs-12_5px" value="India" placeholder="Country">
                            </div>
                        </div>
                    </div>

                    <!-- Section 5: Credit Terms & Balance -->
                    <div class="row align-items-center">
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>Credit Days</label>
                                <input type="number" id="party-credit-days" name="credit_days" class="form-control u-h-34px u-fs-12_5px" value="30" min="0" placeholder="30">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="compact-field-block">
                                <label>Opening Balance (Due) <i class="fa fa-info-circle text-muted" title="Amount due at start"></i></label>
                                <input type="number" id="party-opening-balance" name="opening_balance" class="form-control u-h-34px u-fs-12_5px" value="0" step="any" min="0">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div id="party-form-error" class="alert alert-danger mb-0 py-1 px-2 u-fs-11px u-r-6px" style="display:none"></div>
                        </div>
                    </div>

                </div>
                <div class="modal-footer d-flex align-items-center justify-content-between u-bg-surface-2 u-p-12px-20px u-bt-1px-solid-border">
                    <button type="button" class="btn btn-sm btn-secondary u-h-34px u-p-0-16px u-r-6px u-fw-600" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary u-bg-primary u-bc-primary u-h-34px u-p-0-22px u-r-6px u-fw-700 u-fs-13px" id="btn-save-party">
                        <i class="dripicons-checkmark mr-1"></i> Submit
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="view-payment" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true" class="modal fade text-left">
    <div role="document" class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 id="exampleModalLabel" class="modal-title">{{__('db.All')}} {{__('db.Payment')}}</h5>
                <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span aria-hidden="true"><i class="dripicons-cross"></i></span></button>
            </div>
            <div class="modal-body">
                <table class="table table-hover payment-list">
                    <thead>
                        <tr>
                            <th>{{__('db.date')}}</th>
                            <th>{{__('db.reference')}}</th>
                            <th>{{__('db.Account')}}</th>
                            <th>{{__('db.Amount')}}</th>
                            <th>{{__('db.Paid By')}}</th>
                            <th>{{__('db.Payment Date')}}</th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div id="add-payment" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true" class="modal fade text-left">
    <div role="document" class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header d-flex align-items-center justify-content-between">
                <div class="d-flex align-items-center">
                    <h5 id="exampleModalLabel" class="modal-title font-weight-bold mb-0">{{__('db.Add Payment')}}</h5>
                    <span id="add-payment-bill-ref" class="badge badge-primary px-2 py-1 ml-2 font-weight-bold"></span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <a href="{{ route('dues.index', ['tab' => 'sales']) }}" id="modal-goto-due-page-btn" class="btn btn-outline-primary btn-sm font-weight-bold" target="_blank" title="Open in Payment & Due Management Command Center">
                        <i class="fa fa-external-link mr-1"></i> Go to Payment & Due Page →
                    </a>
                    <button type="button" data-dismiss="modal" aria-label="Close" class="close ml-2"><span aria-hidden="true"><i class="dripicons-cross"></i></span></button>
                </div>
            </div>
            <div class="modal-body">
                <div class="p-2 mb-3 rounded bg-light border d-flex justify-content-between align-items-center" id="add-payment-info-bar">
                    <div>
                        <span class="text-muted small">Customer:</span> <strong id="add-payment-party-name">—</strong>
                    </div>
                    <div>
                        <span class="text-muted small">Outstanding Due:</span> <strong class="text-danger" id="add-payment-due-val">₹0.00</strong>
                    </div>
                </div>
                {!! Form::open(['route' => 'sale.add-payment', 'method' => 'post', 'files' => true, 'class' => 'payment-form','id'=> 'add-payment-form' ]) !!}
                @if(config('commercial.enabled'))<input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">@endif
                    <div class="row">
                        <input type="hidden" name="balance">
                        <div class="col-md-4">
                            <label>{{__('db.Recieved Amount')}} *</label>
                            <input type="text" name="paying_amount" class="form-control numkey" step="any" required>
                        </div>
                        <div class="col-md-4">
                            <label>{{__('db.Paying Amount')}} *</label>
                            <input type="text" id="amount" name="amount" class="form-control"  step="any" required>
                        </div>
                        <div class="col-md-4 mt-1">
                            <label>{{__('db.Change')}} : </label>
                            <p class="change ml-2">{{number_format(0, $general_setting->decimal, '.', '')}}</p>
                        </div>

                        <?php
                            $payment_methods = explode(',', $lims_pos_setting_data->payment_options);
                        ?>
                        <div class="col-md-4">
                            <label>{{__('db.Paid By')}}</label>
                            <select name="paid_by_id" class="form-control">
                                @if(in_array("cash",$options))
                                <option value="1">{{ __('db.Cash') }}</option>
                                @endif
                                @if(in_array("gift_card",$options))
                                <option value="2">{{ __('db.Gift Card') }}</option>
                                @endif
                                @if(in_array("card",$options))
                                <option value="3">{{ __('db.Credit Card') }}</option>
                                @endif
                                @if(in_array("cheque",$options))
                                <option value="4">{{ __('db.Cheque') }}</option>
                                @endif
                                @if(in_array("paypal",$options) && (strlen($lims_pos_setting_data->paypal_live_api_username)>0) && (strlen($lims_pos_setting_data->paypal_live_api_password)>0) && (strlen($lims_pos_setting_data->paypal_live_api_secret)>0))
                                <option value="5">{{ __('db.Paypal') }}</option>
                                @endif
                                @if(in_array("deposit",$options))
                                <option value="6">{{ __('db.Deposit') }}</option>
                                @endif
                                @if($lims_reward_point_setting_data && $lims_reward_point_setting_data->is_active)
                                <option value="7">{{ __('db.Points') }}</option>
                                @endif
                                @foreach($options as $option)
                                    @if($option !== 'cash' && $option !== 'card' && $option !== 'cheque' && $option !== 'gift_card' && $option !== 'deposit' && $option !== 'paypal' && $option !== 'pesapal')
                                        <option value="{{$option}}">{{ucfirst($option)}}</option>
                                    @endif
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label>{{__('db.Payment Receiver')}}</label>
                            <input type="text" name="payment_receiver" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label for="add-payment-discount">Cash discount (₹)</label>
                            <input type="number" id="add-payment-discount" name="discount" class="form-control" min="0" step="0.01" value="0"
                                title="Prompt-payment discount. Within the % and days on the bill it is allowed; otherwise give a reason. GST on the bill does not change.">
                        </div>
                        <div class="col-md-4">
                            <label for="add-payment-tds">TDS deducted by customer (₹)</label>
                            <input type="number" id="add-payment-tds" name="tds_amount" class="form-control" min="0" step="0.01" value="0"
                                title="Section 194Q: the buyer deducts 0.1% and pays it to the government; it shows in your Form 26AS.">
                        </div>
                        <div class="col-md-4">
                            <label for="add-payment-discount-reason">Discount reason</label>
                            <input type="text" id="add-payment-discount-reason" name="discount_reason" class="form-control" maxlength="255" placeholder="Only if the bill has no cash discount terms">
                        </div>
                        <div class="col-md-4">
                            <label>{{ __('db.Payment Date') }}</label>
                            <input type="text" name="payment_at" id="payment_at" class="form-control"
                                value="{{ date('Y-m-d') }}" required>
                        </div>
                        <div class="col-md-4">
                            <label>{{__('db.Currency')}} & {{__('db.Exchange Rate')}}</label>
                            <div class="form-group d-flex align-items-center">
                                <p id="currency_display" class="form-control-plaintext mb-0 font-weight-bold mr-3"></p>
                                <p id="exchange_rate_display" class="form-control-plaintext mb-0 font-weight-bold"></p>
                            </div>

                            <!-- Hidden fields for backend -->
                            <input type="hidden" name="currency_id" id="currency_id">
                            <input type="hidden" name="exchange_rate" id="exchange_rate">
                        </div>
                        <div class="col-md-4">
                            <label> {{__('db.Account')}}</label>
                            <select class="form-control selectpicker" name="account_id">
                            @foreach($lims_account_list as $account)
                                @if($account->is_default)
                                <option selected value="{{$account->id}}">{{$account->name}} [{{$account->account_no}}]</option>
                                @else
                                <option value="{{$account->id}}">{{$account->name}} [{{$account->account_no}}]</option>
                                @endif
                            @endforeach
                            </select>
                        </div>
                        <div class="col-md-12 mt-1">
                            <div class="form-group">
                                <label>{{__('db.Attach Document')}}</label>
                                <x-info title="Only jpg, jpeg, png, gif, pdf, csv, docx, xlsx and txt file is supported" type="info" />
                                <input type="file" name="document" class="form-control" />
                                @if($errors->has('extension'))
                                    <span>
                                        <strong>{{ $errors->first('extension') }}</strong>
                                    </span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="gift-card form-group">
                        <label> {{__('db.Gift Card')}} *</label>
                        <select id="gift_card_id" name="gift_card_id" class="selectpicker form-control" data-live-search="true" data-live-search-style="begins" title="Select Gift Card...">
                            @php
                                $balance = [];
                                $expired_date = [];
                            @endphp
                            @foreach($lims_gift_card_list as $gift_card)
                            <?php
                                $balance[$gift_card->id] = $gift_card->amount - $gift_card->expense;
                                $expired_date[$gift_card->id] = $gift_card->expired_date;
                            ?>
                                <option value="{{$gift_card->id}}">{{$gift_card->card_no}}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group mt-2">
                        <div class="card-element" class="form-control">
                        </div>
                        <div class="card-errors" role="alert"></div>
                    </div>
                    <div id="cheque">
                        <div class="form-group">
                            <label>{{__('db.Cheque Number')}} *</label>
                            <input type="text" name="cheque_no" class="form-control">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>{{__('db.Payment Note')}}</label>
                        <textarea rows="3" class="form-control" name="payment_note"></textarea>
                    </div>

                    <input type="hidden" name="sale_id">

                    <button type="submit" class="btn btn-primary" id="add-payment-submit-btn">{{__('db.submit')}}</button>
                {{ Form::close() }}
            </div>
        </div>
    </div>
</div>

<div id="edit-payment" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true" class="modal fade text-left">
    <div role="document" class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 id="exampleModalLabel" class="modal-title">{{__('db.Update Payment')}}</h5>
                <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span aria-hidden="true"><i class="dripicons-cross"></i></span></button>
            </div>
            <div class="modal-body">
                {!! Form::open(['route' => 'sale.update-payment', 'method' => 'post', 'class' => 'payment-form' ]) !!}
                    <div class="row">
                        <div class="col-md-4">
                            <label>{{__('db.Recieved Amount')}} *</label>
                            <input type="text" name="edit_paying_amount" class="form-control numkey"  step="any" required>
                        </div>
                        <div class="col-md-4">
                            <label>{{__('db.Paying Amount')}} *</label>
                            <input type="text" name="edit_amount" class="form-control"  step="any" required>
                        </div>
                        <div class="col-md-4">
                            <label>{{__('db.Change')}} : </label>
                            <p class="change ml-2">{{number_format(0, $general_setting->decimal, '.', '')}}</p>
                        </div>
                        <?php
                            $payment_methods = explode(',', $lims_pos_setting_data->payment_options);
                        ?>
                        <div class="col-md-4">
                            <label>{{__('db.Paid By')}}</label>
                            <select name="edit_paid_by_id" class="form-control selectpicker">
                                @if(in_array("cash",$options))
                                <option value="1">Cash</option>
                                @endif
                                @if(in_array("gift_card",$options))
                                <option value="2">Gift Card</option>
                                @endif
                                @if(in_array("card",$options))
                                <option value="3">Credit Card</option>
                                @endif
                                @if(in_array("cheque",$options))
                                <option value="4">Cheque</option>
                                @endif
                                @if(in_array("paypal",$options) && (strlen($lims_pos_setting_data->paypal_live_api_username)>0) && (strlen($lims_pos_setting_data->paypal_live_api_password)>0) && (strlen($lims_pos_setting_data->paypal_live_api_secret)>0))
                                <option value="5">Paypal</option>
                                @endif
                                @if(in_array("deposit",$options))
                                <option value="6">Deposit</option>
                                @endif
                                @if($lims_reward_point_setting_data && $lims_reward_point_setting_data->is_active)
                                <option value="7">Points</option>
                                @endif
                                @foreach($options as $option)
                                    @if($option !== 'cash' && $option !== 'card' && $option !== 'cheque' && $option !== 'gift_card' && $option !== 'deposit' && $option !== 'paypal' && $option !== 'pesapal')
                                        <option value="{{$option}}">{{ucfirst($option)}}</option>
                                    @endif
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label>{{__('db.Payment Receiver')}}</label>
                            <input type="text" name="payment_receiver" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label>{{ __('db.Payment Date') }}</label>
                            <input type="text" name="payment_at" id="edit_payment_at" class="form-control"
                                value="" required>
                        </div>
                        <div class="col-md-12 mt-2">
                            <label>{{__('db.Document')}}</label>
                            <input type="file" name="document" class="form-control">
                        </div>
                    </div>
                    <div class="gift-card form-group">
                        <label> {{__('db.Gift Card')}} *</label>
                        <select id="gift_card_id" name="gift_card_id" class="selectpicker form-control" data-live-search="true" data-live-search-style="begins" title="Select Gift Card...">
                            @foreach($lims_gift_card_list as $gift_card)
                                <option value="{{$gift_card->id}}">{{$gift_card->card_no}}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group mt-2">
                        <div class="card-element" class="form-control">
                        </div>
                        <div class="card-errors" role="alert"></div>
                    </div>
                    <div id="edit-cheque">
                        <div class="form-group">
                            <label>{{__('db.Cheque Number')}} *</label>
                            <input type="text" name="edit_cheque_no" class="form-control">
                        </div>
                    </div>
                    <div class="form-group">
                        <label> {{__('db.Account')}}</label>
                        <select class="form-control selectpicker" name="account_id">
                        @foreach($lims_account_list as $account)
                            <option value="{{$account->id}}">{{$account->name}} [{{$account->account_no}}]</option>
                        @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label>{{__('db.Payment Note')}}</label>
                        <textarea rows="3" class="form-control" name="edit_payment_note"></textarea>
                    </div>

                    <input type="hidden" name="payment_id">
                    <input type="hidden" name="installment_id">

                    <button type="submit" class="btn btn-primary">{{__('db.update')}}</button>
                {{ Form::close() }}
            </div>
        </div>
    </div>
</div>

<div id="add-delivery" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true" class="modal fade text-left">
    <div role="document" class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 id="exampleModalLabel" class="modal-title">{{__('db.Add Delivery')}}</h5>
                <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span aria-hidden="true"><i class="dripicons-cross"></i></span></button>
            </div>
            <div class="modal-body">
                {!! Form::open(['route' => 'delivery.store', 'method' => 'post', 'files' => true]) !!}
                <div class="row">
                    <div class="col-md-6 form-group">
                        <label>{{__('db.Delivery Reference')}}</label>
                        <p id="dr"></p>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>{{__('db.Sale Reference')}}</label>
                        <p id="sr"></p>
                    </div>
                    <div class="col-md-12 form-group">
                        <label>{{__('db.status')}} *</label>
                        <select name="status" required class="form-control selectpicker">
                            <option value="1">{{__('db.Packing')}}</option>
                            <option value="2">{{__('db.Delivering')}}</option>
                            <option value="3">{{__('db.Delivered')}}</option>
                        </select>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>{{__('db.Courier')}}</label>
                        <select name="courier_id" id="courier_id" class="selectpicker form-control" data-live-search="true" title="Select courier...">
                            @foreach($lims_courier_list as $courier)
                            <option value="{{$courier->id}}">{{$courier->name}}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6 mt-2 form-group">
                        <label>{{__('db.Delivered By')}}</label>
                        <input type="text" name="delivered_by" class="form-control">
                    </div>
                    <div class="col-md-6 mt-2 form-group">
                        <label>{{__('db.Recieved By')}} </label>
                        <input type="text" name="recieved_by" class="form-control">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>{{__('db.customer')}} *</label>
                        <p id="customer"></p>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>{{__('db.Attach File')}}</label>
                        <input type="file" name="file" class="form-control">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>{{__('db.Address')}} *</label>
                        <textarea rows="3" name="address" class="form-control" required></textarea>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>{{__('db.Note')}}</label>
                        <textarea rows="3" name="note" class="form-control"></textarea>
                    </div>
                </div>
                <input type="hidden" name="reference_no">
                <input type="hidden" name="sale_id">
                <button type="submit" class="btn btn-primary">{{__('db.submit')}}</button>
                {{ Form::close() }}
            </div>
        </div>
    </div>
</div>

<div id="send-sms" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true" class="modal fade text-left">
    <div role="document" class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 id="exampleModalLabel" class="modal-title">{{__('db.Send SMS')}}</h5>
                <button type="button" data-dismiss="modal" aria-label="Close" class="close"><span aria-hidden="true"><i class="dripicons-cross"></i></span></button>
            </div>
            <div class="modal-body">
                <form action="{{ route('sale.sendsms') }}" method="post">
                    @csrf
                    <div class="row">
                        <input type="hidden" name="customer_id">
                        <input type="hidden" name="reference_no">
                        <input type="hidden" name="sale_status">
                        <input type="hidden" name="payment_status">
                        <div class="col-md-6 mt-1">
                            <label>{{__('db.SMS Template')}}</label>
                            <select name="template_id" class="form-control">
                                <option value="">Select Template</option>
                                @foreach($smsTemplates as $template)
                                <option value="{{ $template->id }}">{{ $template->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary mt-2">{{__('db.submit')}}</button>
                </form>
            </div>
        </div>
    </div>
</div>

@include('backend.commercial.orders', ['orderKind' => 'sale'])
@endsection

@push('scripts')
<script src="{{ asset('js/commercial-product-lookup.js') }}"></script>
@if($returnsTab)<script src="{{ versioned_asset('js/commercial-returns.js') }}"></script>@endif
<script type="text/javascript">
(function() {
    'use strict';

    window.isOpticalProfile = {{ !empty($isOpticalProfile) ? 'true' : 'false' }};
    window.isTextileProfile = {{ !empty($isTextileProfile) ? 'true' : 'false' }};
    window.warrantyEnabled = {{ !empty($warrantyEnabled) ? 'true' : 'false' }};
    window.labReceiptEnabled = {{ !empty($labReceiptEnabled) ? 'true' : 'false' }};
    window.shippingLabelsEnabled = {{ !empty($shippingLabelsEnabled) ? 'true' : 'false' }};
    window.warrantyDefaultAutoCreate = {{ !empty($warrantySettings->auto_create_on_sale) ? 'true' : 'false' }};

    // --- Product List Autocomplete & Item Master Data ---
    @php
        $gstRates = app(\App\Services\Tax\GstSetupService::class)->currentRates();
        $jsProductList = [];
        // Rates on the bill are before tax; a product priced tax-inclusive is shown at its pre-tax rate.
        $exclusive = fn ($amount, $prod, $rate) => (int) ($prod->tax_method ?? 1) === 2 && $rate > 0 ? round($amount * 100 / (100 + $rate), 4) : $amount;
        foreach($lims_product_list_without_variant as $prod) {
            $taxVal = 0;
            if (!empty($prod->tax_category_id) && isset($gstRates[$prod->tax_category_id])) {
                $taxVal = $gstRates[$prod->tax_category_id]['rate'];
            } elseif (!empty($prod->tax_id)) {
                $taxObj = collect($lims_tax_list)->firstWhere('id', $prod->tax_id);
                $taxVal = $taxObj ? (float)$taxObj->rate : 0;
            }
            $jsProductList[] = [
                'id' => (int)$prod->id,
                'type' => (string)($prod->type ?? 'standard'),
                'name' => (string)$prod->name,
                'code' => (string)$prod->code,
                'price' => $exclusive((float)($prod->price ?? 0), $prod, $taxVal),
                ...(($catalogCostVisible ?? false) ? ['cost' => $exclusive((float)($prod->cost ?? 0), $prod, $taxVal)] : []),
                'tax_rate' => $taxVal,
                'unit' => (string)($prod->unit_code ?? ($prod->unit_name ?? 'Unit')),
                'value' => (string)$prod->code . '|' . (string)$prod->name,
                'label' => (string)$prod->code . ' - ' . (string)$prod->name,
                ...(!empty($isOpticalProfile) ? [
                    'base' => (string)($prod->base ?? ''),
                    'addition' => (string)($prod->addition ?? ''),
                    'lr' => (string)($prod->lr ?? ''),
                    'dia' => (string)($prod->dia ?? ''),
                ] : []),
            ];
        }
        foreach($lims_product_list_with_variant as $prod) {
            $taxVal = 0;
            if (!empty($prod->tax_category_id) && isset($gstRates[$prod->tax_category_id])) {
                $taxVal = $gstRates[$prod->tax_category_id]['rate'];
            } elseif (!empty($prod->tax_id)) {
                $taxObj = collect($lims_tax_list)->firstWhere('id', $prod->tax_id);
                $taxVal = $taxObj ? (float)$taxObj->rate : 0;
            }
            $jsProductList[] = [
                'id' => (int)$prod->id,
                'type' => (string)($prod->type ?? 'standard'),
                'name' => (string)$prod->name,
                'code' => (string)($prod->item_code ?? $prod->code),
                'price' => $exclusive((float)(($prod->price ?? 0) + ($prod->additional_price ?? 0)), $prod, $taxVal),
                ...(($catalogCostVisible ?? false) ? ['cost' => $exclusive((float)(($prod->cost ?? 0) + ($prod->additional_cost ?? 0)), $prod, $taxVal)] : []),
                'tax_rate' => $taxVal,
                'unit' => (string)($prod->unit_code ?? ($prod->unit_name ?? 'Unit')),
                'value' => (string)($prod->item_code ?? $prod->code) . '|' . (string)$prod->name,
                'label' => (string)($prod->item_code ?? $prod->code) . ' - ' . (string)$prod->name,
                ...(!empty($isOpticalProfile) ? [
                    'base' => (string)($prod->base ?? ''),
                    'addition' => (string)($prod->addition ?? ''),
                    'lr' => (string)($prod->lr ?? ''),
                    'dia' => (string)($prod->dia ?? ''),
                ] : []),
            ];
        }
    @endphp

    CommercialProductLookup.enabled = @json($productSearchEnabled ?? config('commercial.enabled'));
    CommercialProductLookup.includeLocalMatches = @json(!config('commercial.enabled'));
    var allProducts = @json($jsProductList);
    function ensureProductCached(p) {
        if (!p || !p.id) return;
        var idStr = String(p.id);
        var existingIdx = allProducts.findIndex(function(x) { return String(x.id) === idStr; });
        if (existingIdx === -1) {
            allProducts.push(p);
        } else {
            allProducts[existingIdx] = Object.assign({}, allProducts[existingIdx], p);
        }
    }
    window.ensureProductCached = ensureProductCached;
    function matchesProductMode(product) {
        var mode = $('[data-nature].active').data('nature') || 'mixed';
        return mode === 'mixed' || (mode === 'service' ? ['service', 'digital'].includes(product.type) : !['service', 'digital'].includes(product.type));
    }
    var lims_product_code = allProducts.map(function(p) { return p.value; });

    // Append modals directly to body to avoid container clipping
    $(function() {
        $('#multi-item-modal, #quick-create-item-modal, #row-detail-modal, #charges-drawer, #sale-details, #view-payment, #add-payment, #edit-payment, #add-delivery, #send-sms, #quick-create-category-modal, #quick-create-brand-modal, #quick-create-party-modal').appendTo('body');
        // Register "Add Payment": the bill's id and due amount (restored after the command-center redesign dropped it).
        $(document).on('click', 'table.sale-list tbody button.add-payment, #sale-table tbody button.add-payment, .bill-payment-action.add-payment', function () {
            var due = parseFloat($(this).data('due')) || 0, $form = $('#add-payment');
            var ref = $(this).data('reference') || '';
            var party = $(this).data('party') || '';
            $form.find('input[name="sale_id"]').val(String($(this).data('id')));
            $form.find('input[name="balance"], input[name="amount"], input[name="paying_amount"]').val(due.toFixed(2));
            $form.find('.change').text('0.00');
            $form.find('#add-payment-bill-ref').text(ref);
            $form.find('#add-payment-party-name').text(party || 'Customer');
            $form.find('#add-payment-due-val').text('₹' + due.toLocaleString('en-IN', {minimumFractionDigits: 2}));
            var dueUrl = "{{ route('dues.index', ['tab' => 'sales']) }}";
            if (ref) dueUrl += '&search=' + encodeURIComponent(ref);
            $form.find('#modal-goto-due-page-btn').attr('href', dueUrl);
            $('#currency_id').val($(this).data('currency_id')); $('#exchange_rate').val(parseFloat($(this).data('exchange_rate')) || 1);
        });
    });

    // --- State variables ---
    var rowCounter = 0;
    var taxList = @json($lims_tax_list);
    var unitList = @json($lims_unit_list ?? \App\Models\Unit::where('is_active', true)->get());
    @php
        $activeCompanyId = null;
        try {
            $activeCompanyId = app(\App\Services\Platform\CompanyContextResolver::class)->forActor()?->companyId;
        } catch (\Throwable) {}
        $activeCompanyId = $activeCompanyId ?: session('company_id');
    @endphp
    var productTypeMap = @json(!empty($isOpticalProfile) && $activeCompanyId ? \App\Models\ProductType::forCompany($activeCompanyId)->where('is_active', true)->pluck('name', 'id') : []);
    window.productTypeMap = productTypeMap;
    function escapeHtml(value) { return $('<span>').text(value ?? '').html().replaceAll('"', '&quot;').replaceAll("'", '&#39;'); }
    var decimalPlaces = {{ $general_setting->decimal ?? 2 }};

    // --- Table Density Switcher & Persistence ---
    $('.density-btn').on('click', function() {
        $('.density-btn').removeClass('active');
        $(this).addClass('active');
        var density = $(this).data('density');
        $('#order-table').removeClass('compact cozy large').addClass(density);
        localStorage.setItem('zolo_voucher_density', density);
    });
    var savedDensity = localStorage.getItem('zolo_voucher_density') || 'cozy';
    $('.density-btn[data-density="' + savedDensity + '"]').addClass('active').siblings().removeClass('active');
    $('#order-table').removeClass('compact cozy large').addClass(savedDensity);

    // --- Autocomplete setup with Custom Render Item ---
    var $productSearch = $('#lims_productcodeSearch');
    $productSearch.autocomplete({
        minLength: 1,
        autoFocus: false,
        source: function(request, response) {
            CommercialProductLookup.search(request.term, allProducts, 'sale', matchesProductMode).then(function(matches) {
                var term = (request.term || '').trim();
                var results = (matches || []).slice(0, 20);
                if (term) {
                    results.push({
                        is_create_action: true,
                        term: term,
                        value: '',
                        name: term,
                        label: '+ Create "' + term + '" as new product'
                    });
                }
                response(results);
            }).catch(function(error) {
                var term = (request.term || '').trim();
                if (term) {
                    response([{
                        is_create_action: true,
                        term: term,
                        value: '',
                        name: term,
                        label: '+ Create "' + term + '" as new product'
                    }]);
                } else {
                    response([]);
                }
                console.warn(error.message);
            });
        },
        focus: function(event, ui) {
            if (ui && ui.item && ui.item.is_create_action) {
                event.preventDefault();
                return false;
            }
        },
        select: function(event, ui) {
            if (ui && ui.item) {
                if (ui.item.is_create_action) {
                    event.preventDefault();
                    $(this).val('');
                    if (window.zoloOpenQuickCreateProduct) {
                        window.zoloOpenQuickCreateProduct(ui.item.term, null);
                    } else if (window.zoloUnknownProduct) {
                        window.zoloUnknownProduct(ui.item.term, null, true);
                    }
                    return false;
                }
                ensureProductCached(ui.item);
                addProductRow({
                    product_id: ui.item.id,
                    product_name: ui.item.name,
                    product_code: ui.item.code,
                    price: ui.item.price,
                    cost: ui.item.cost,
                    tax_rate: ui.item.tax_rate,
                    unit: ui.item.unit,
                    qty: 1
                });
            }
            $(this).val('');
            return false;
        }
    });

    if ($productSearch.data('ui-autocomplete')) {
        $productSearch.data('ui-autocomplete')._renderItem = function(ul, item) {
            if (item.is_create_action) {
                return $("<li>")
                    .addClass("ui-autocomplete-action-item")
                    .append(`
                        <div class="custom-ac-item ac-quick-create-card">
                            <div class="d-flex align-items-center">
                                <span class="ac-quick-create-icon"><i class="dripicons-plus"></i></span>
                                <div>
                                    <div class="ac-quick-create-title">Create "<strong>${escapeHtml(item.term)}</strong>" as new product</div>
                                    <div class="ac-quick-create-sub">Open Quick Create form directly in this voucher</div>
                                </div>
                            </div>
                            <span class="ac-quick-create-pill">+ Quick Create</span>
                        </div>
                    `)
                    .appendTo(ul);
            }
            var rateStr = '₹ ' + (parseFloat(item.price || item.cost || 0)).toFixed(decimalPlaces);
            return $("<li>")
                .append(`
                    <div class="custom-ac-item d-flex align-items-center justify-content-between">
                        <div class="u-flex-1 u-minw-0 u-pr-8px">
                            <div class="item-title">${item.name}</div>
                            <div class="u-fs-11px u-c-text-muted u-d-flex u-items-center u-gap-6px u-mt-2px">
                                <span class="item-code-badge">${item.code}</span>
                                <span>•</span>
                                <span class="item-rate">${rateStr}</span>
                                <span>•</span>
                                <span>${item.unit || 'Unit'}</span>
                            </div>
                        </div>
                        <div class="u-shrink-0">
                            <span class="badge u-bg-primary-soft u-c-primary u-fs-10px u-fw-600 u-p-2px-6px u-r-4px">+ Add</span>
                        </div>
                    </div>
                `)
                .appendTo(ul);
        };
    }

    $productSearch.on('keydown', async function(e) {
        if (e.which === 13) {
            if (e.isDefaultPrevented()) return;
            e.preventDefault();
            var val = $(this).val().trim();
            if (val) {
                if (this.dataset.productLookupPending) return;
                    this.dataset.productLookupPending = '1';
                    var matches;
                    try { matches = await CommercialProductLookup.search(val, allProducts, 'sale', matchesProductMode); }
                    catch (error) { alert(error.message); return; }
                    finally { delete this.dataset.productLookupPending; }
                    if (CommercialProductLookup.normalize(this.value) !== CommercialProductLookup.normalize(val)) return;
                    var exact = CommercialProductLookup.exact(matches, val);
                    if (!exact && matches.length) {
                        $(this).autocomplete('search', val);
                        return;
                    }
                if (exact) {
                    ensureProductCached(exact);
                    addProductRow({
                        product_id: exact.id,
                        product_name: exact.name,
                        product_code: exact.code,
                        price: exact.price,
                        cost: exact.cost,
                        tax_rate: exact.tax_rate,
                        unit: exact.unit,
                        qty: 1
                    });
                    $(this).val('');
                } else {
                    fetchProductAndAddRow(val);
                    $(this).val('');
                }
            }
        }
    });

    // Capture Alt+I before bootstrap-select treats I as option search; F2 starts a sales draft.
    document.addEventListener('keydown', function(e) {
        if (e.altKey && !e.ctrlKey && !e.shiftKey && !e.metaKey && e.key.toLowerCase() === 'i'
            && !e.defaultPrevented && !e.isComposing && $productSearch.is(':visible')
            && !document.querySelector('dialog[open], .modal.show, [data-owns-keys]')) {
            e.preventDefault();
            e.stopPropagation();
            $productSearch.focus();
        }
    }, true);

    // --- Fetch Product via AJAX & Add Row ---
    function fetchProductAndAddRow(searchTerm) {
        $.ajax({
            type: 'GET',
            url: '{{ route("product_sale.search") }}',
            data: { data: searchTerm },
            success: function(data) {
                if (data && data.length) {
                    addProductRow({
                        product_id: data[9],
                        product_name: data[0],
                        product_code: data[1],
                        price: parseFloat(data[2]) || 0,
                        tax_rate: parseFloat(data[3]) || 0,
                        unit: (data[6] ? data[6].split(',')[0] : 'Unit'),
                        qty: 1
                    });
                } else {
                    if (window.zoloOpenQuickCreateProduct) {
                        window.zoloOpenQuickCreateProduct(searchTerm.split('|')[1] || searchTerm, null);
                    } else if (window.zoloUnknownProduct) {
                        window.zoloUnknownProduct(searchTerm.split('|')[1] || searchTerm, null, true);
                    }
                }
            },
            error: function(xhr) {
                // The search answers 404 for a name that is not a product.
                if (xhr.status === 404) {
                    if (window.zoloOpenQuickCreateProduct) {
                        window.zoloOpenQuickCreateProduct(searchTerm.split('|')[1] || searchTerm, null);
                    } else if (window.zoloUnknownProduct) {
                        window.zoloUnknownProduct(searchTerm.split('|')[1] || searchTerm, null, true);
                    }
                } else alert('Product search failed. Try again.');
            }
        });
    }

    // --- Apply Selected Product to an Existing Table Row ---
    function applyProductToRow(tr, p) {
        ensureProductCached(p);
        if (String(tr.find('.row-product-id').val()) !== String(p.id)) {
            tr.removeAttr('data-tracking data-batch-id data-variant-id data-order-item-id data-order-batch-no data-material-item-id data-material-document-id data-material-unit-id data-material-base-factor');
            tr.find('.row-batch-val, .row-expire-val, .row-imei-val').val('');
        }
        tr.attr('data-product-id', p.id);
        tr.find('.row-product-id').val(p.id);
        tr.find('.row-product-code').val(p.code);
        tr.find('.row-item-name').val(p.name).attr('title', p.code ? 'Code: ' + p.code : '');
        tr.find('.row-item-input-wrap').toggleClass('has-product', Number(p.id) > 0);

        var rate = Number(p.price ?? p.cost ?? 0);
        tr.find('.row-rate').val(rate);

        // Match or add Unit
        if (p.unit) {
            var selectedUnit = unitList.find(u => u.unit_name === p.unit || u.unit_code === p.unit);
            var productUnit = selectedUnit?.unit_name || p.unit;
            var uSel = tr.find('.row-unit-select');
            var matched = false;
            uSel.find('option').each(function() {
                if ($(this).val().toLowerCase() === productUnit.toLowerCase() || $(this).text().toLowerCase() === productUnit.toLowerCase()) {
                    uSel.val($(this).val());
                    matched = true;
                    return false;
                }
            });
            if (!matched) {
                uSel.append(`<option value="${escapeHtml(productUnit)}" selected>${escapeHtml(productUnit)}</option>`);
            }
        }

        // Match Tax Rate based on Header Tax Classification or Multi-Tax
        var $headerTaxSel = $('#sale_type_id');
        var headerOpt = $headerTaxSel.find('option:selected');
        var isHeaderMulti = headerOpt.data('is-multi') == '1' || headerOpt.data('is-multi') === 1;
        var headerRateAttr = headerOpt.data('tax-rate');
        var headerRate = (headerRateAttr !== undefined && headerRateAttr !== '' && headerRateAttr !== null) ? parseFloat(headerRateAttr) : null;
        var tSel = tr.find('.row-tax-rate');

        if (!isHeaderMulti && headerRate !== null && !isNaN(headerRate)) {
            // Locked single GST classification (e.g. 18%)
            var matched = false;
            tSel.find('option').each(function() {
                if (parseFloat($(this).val()) === headerRate) {
                    tSel.val($(this).val());
                    matched = true;
                    return false;
                }
            });
            if (!matched) {
                tSel.append(`<option value="${headerRate}">${headerRate}%</option>`);
                tSel.val(headerRate);
            }
            tSel.css({
                'pointer-events': 'none',
                'background-color': '#f1f5f9',
                'color': '#475569',
                'cursor': 'not-allowed'
            });
        } else {
            // Multi-tax: freely selectable tax rates per row
            tSel.css({
                'pointer-events': 'auto',
                'background-color': '',
                'color': '',
                'cursor': 'pointer'
            });
            if (p.tax_rate !== undefined && p.tax_rate !== null) {
                var tVal = parseFloat(p.tax_rate);
                var matched = false;
                tSel.find('option').each(function() {
                    if (parseFloat($(this).val()) === tVal) {
                        tSel.val($(this).val());
                        matched = true;
                        return false;
                    }
                });
                if (!matched) {
                    tSel.append(`<option value="${tVal}">${tVal}%</option>`);
                    tSel.val(tVal);
                }
            }
        }

        // Recalculate Row Totals
        var qty = parseFloat(tr.find('.row-qty').val()) || 1;
        var taxRate = parseFloat(tr.find('.row-tax-rate').val()) || 0;
        var amount = rate * qty;
        var taxAmount = amount * (taxRate / 100);
        var lineTotal = amount + taxAmount;

        tr.find('.row-amount').val(amount.toFixed(decimalPlaces));
        tr.find('.row-subtotal-input').val(lineTotal.toFixed(decimalPlaces));
        tr.find('.row-tax-amount-input').val(taxAmount.toFixed(decimalPlaces));
        tr.find('.row-total').val(lineTotal.toFixed(decimalPlaces));

        // Populate Optical Lens Specifications if present
        if (window.isOpticalProfile) {
            if (p.base !== undefined && p.base !== null && p.base !== '') {
                tr.find('.row-base').val(p.base);
                tr.find('.optical-base-text').text(p.base);
                tr.find('.optical-base-badge').removeClass('d-none');
            } else {
                tr.find('.row-base').val('');
                tr.find('.optical-base-badge').addClass('d-none');
            }

            if (p.dia !== undefined && p.dia !== null && p.dia !== '') {
                tr.find('.row-dia').val(p.dia);
                tr.find('.optical-dia-text').text(p.dia);
                tr.find('.optical-dia-badge').removeClass('d-none');
            } else {
                tr.find('.row-dia').val('');
                tr.find('.optical-dia-badge').addClass('d-none');
            }

            if (p.addition !== undefined && p.addition !== null && p.addition !== '') {
                tr.find('.row-addition').val(p.addition);
            }

            if (p.lr !== undefined && p.lr !== null && p.lr !== '') {
                tr.find('.row-lr').val(p.lr);
            }

            var typeName = p.type_name || p.product_type_name || p.product_type || (p.product_type_id && window.productTypeMap && window.productTypeMap[p.product_type_id]);
            if (typeName) {
                tr.find('.optical-type-text').text(typeName);
                tr.find('.optical-type-badge').removeClass('d-none');
            } else {
                tr.find('.optical-type-badge').addClass('d-none');
            }
        }

        recalcTableSummary();
        $(document).trigger('command-center-row-product', [tr]);
    }

    // --- Searchable Item Name in Table Rows ---
    function initRowItemAutocomplete($input) {
        if (!$input || !$input.length) return;

        if ($input.data('ui-autocomplete')) {
            $input.autocomplete('destroy');
        }

        $input.autocomplete({
            minLength: 1,
            autoFocus: false,
            source: function(request, response) {
                CommercialProductLookup.search(request.term, allProducts, 'sale', matchesProductMode).then(function(matches) {
                    var term = (request.term || '').trim();
                    var results = (matches || []).slice(0, 20);
                    if (term) {
                        results.push({
                            is_create_action: true,
                            term: term,
                            value: '',
                            name: term,
                            label: '+ Create "' + term + '" as new product'
                        });
                    }
                    response(results);
                }).catch(function(error) {
                    var term = (request.term || '').trim();
                    if (term) {
                        response([{
                            is_create_action: true,
                            term: term,
                            value: '',
                            name: term,
                            label: '+ Create "' + term + '" as new product'
                        }]);
                    } else {
                        response([]);
                    }
                    console.warn(error.message);
                });
            },
            focus: function(event, ui) {
                if (ui && ui.item && ui.item.is_create_action) {
                    event.preventDefault();
                    return false;
                }
            },
            select: function(event, ui) {
                if (ui && ui.item) {
                    var tr = $(this).closest('tr');
                    if (ui.item.is_create_action) {
                        event.preventDefault();
                        if (window.zoloOpenQuickCreateProduct) {
                            window.zoloOpenQuickCreateProduct(ui.item.term, tr);
                        } else if (window.zoloUnknownProduct) {
                            window.zoloUnknownProduct(ui.item.term, tr, true);
                        }
                        return false;
                    }
                    ensureProductCached(ui.item);
                    applyProductToRow(tr, ui.item);
                    setTimeout(function() {
                        tr.find('.row-qty').focus().select();
                    }, 50);
                }
                return false;
            }
        });

        if ($input.data('ui-autocomplete')) {
            $input.data('ui-autocomplete')._renderItem = function(ul, item) {
                if (item.is_create_action) {
                    return $("<li>")
                        .addClass("ui-autocomplete-action-item")
                        .append(`
                            <div class="custom-ac-item ac-quick-create-card">
                                <div class="d-flex align-items-center">
                                    <span class="ac-quick-create-icon"><i class="dripicons-plus"></i></span>
                                    <div>
                                        <div class="ac-quick-create-title">Create "<strong>${escapeHtml(item.term)}</strong>" as new product</div>
                                        <div class="ac-quick-create-sub">Open Quick Create form directly for this row</div>
                                    </div>
                                </div>
                                <span class="ac-quick-create-pill">+ Quick Create</span>
                            </div>
                        `)
                        .appendTo(ul);
                }
                var rateStr = '₹ ' + (parseFloat(item.price || item.cost || 0)).toFixed(decimalPlaces);
                return $("<li>")
                    .append(`
                        <div class="custom-ac-item d-flex align-items-center justify-content-between">
                            <div class="u-flex-1 u-minw-0 u-pr-8px">
                                <div class="item-title">${item.name}</div>
                                <div class="u-fs-11px u-c-text-muted u-d-flex u-items-center u-gap-6px u-mt-2px">
                                    <span class="item-code-badge">${item.code}</span>
                                    <span>•</span>
                                    <span class="item-rate">${rateStr}</span>
                                    <span>•</span>
                                    <span>${item.unit || 'Unit'}</span>
                                </div>
                            </div>
                            <div class="u-shrink-0">
                                <span class="badge u-bg-primary-soft u-c-primary u-fs-10px u-fw-600 u-p-2px-6px u-r-4px">Select</span>
                            </div>
                        </div>
                    `)
                    .appendTo(ul);
            };
        }

        $input.on('input', function() {
            var tr = $(this).closest('tr');
            var val = $(this).val().trim();
            var currentId = tr.find('.row-product-id').val();
            if (currentId) {
                var curProd = allProducts.find(p => String(p.id) === String(currentId));
                if (curProd && CommercialProductLookup.normalize(curProd.name) !== CommercialProductLookup.normalize(val) && CommercialProductLookup.normalize(curProd.code) !== CommercialProductLookup.normalize(val)) {
                    // Name changed away from bound product; invalidate ID on this row
                    tr.removeAttr('data-product-id data-material-document-id data-material-item-id data-material-unit-id data-material-base-factor');
                    tr.find('.row-product-id').val('');
                    tr.find('.row-product-code').val('');
                    tr.find('.row-item-input-wrap').removeClass('has-product');
                }
            }
        });

        $input.on('change', async function() {
            var tr = $(this).closest('tr');
            var val = $(this).val().trim();
            if (!val) {
                tr.removeAttr('data-product-id data-material-document-id data-material-item-id data-material-unit-id data-material-base-factor');
                tr.find('.row-product-id').val('');
                tr.find('.row-product-code').val('');
                tr.find('.row-item-input-wrap').removeClass('has-product');
                recalcTableSummary();
                return;
            }

            var currentId = tr.find('.row-product-id').val();
            if (currentId) {
                var curProd = allProducts.find(p => String(p.id) === String(currentId));
                if (curProd && (CommercialProductLookup.normalize(curProd.name) === CommercialProductLookup.normalize(val) || CommercialProductLookup.normalize(curProd.code) === CommercialProductLookup.normalize(val))) {
                    return; // Still the same product
                }
            }

            // User changed the name: check if matches an already existing product in allProducts
            var normVal = CommercialProductLookup.normalize(val);
            var exact = allProducts.find(p => matchesProductMode(p) && (
                CommercialProductLookup.normalize(p.name) === normVal ||
                CommercialProductLookup.normalize(p.code) === normVal
            ));

            if (!exact) {
                var partyId = document.querySelector('[name="customer_id"]')?.value || '';
                try {
                    var matches = await CommercialProductLookup.search(val, allProducts, 'sale', matchesProductMode);
                    if (CommercialProductLookup.normalize(this.value) !== normVal ||
                        (document.querySelector('[name="customer_id"]')?.value || '') !== partyId) return;
                    exact = CommercialProductLookup.exact(matches, val);
                } catch (error) {
                    alert(error.message);
                    return;
                }
            }

            if (exact) {
                ensureProductCached(exact);
                applyProductToRow(tr, exact);
            } else {
                // If not found in catalog, prompt to create new product directly
                if (window.zoloOpenQuickCreateProduct && window.zoloOpenQuickCreateProduct(val, tr)) {
                    return;
                } else if (window.zoloUnknownProduct && window.zoloUnknownProduct(val, tr, true)) {
                    return;
                }
            }
        });

        $input.on('keydown', async function(e) {
            if (e.which === 13) {
                if (e.isDefaultPrevented()) return;
                e.preventDefault();
                var val = $(this).val().trim();
                var tr = $(this).closest('tr');
                if (val) {
                    if (this.dataset.productLookupPending) return;
                    this.dataset.productLookupPending = '1';
                    var matches;
                    try { matches = await CommercialProductLookup.search(val, allProducts, 'sale', matchesProductMode); }
                    catch (error) { alert(error.message); return; }
                    finally { delete this.dataset.productLookupPending; }
                    if (CommercialProductLookup.normalize(this.value) !== CommercialProductLookup.normalize(val)) return;
                    var exact = CommercialProductLookup.exact(matches, val);
                    if (!exact && matches.length) {
                        $(this).autocomplete('search', val);
                        return;
                    }
                    if (exact) {
                        applyProductToRow(tr, exact);
                        tr.find('.row-qty').focus().select();
                    } else {
                        $.ajax({
                            type: 'GET',
                            url: '{{ route("product_sale.search") }}',
                            data: { data: val },
                            success: function(data) {
                                if (data && data.length) {
                                    applyProductToRow(tr, {
                                        id: data[9],
                                        name: data[0],
                                        code: data[1],
                                        price: parseFloat(data[2]) || 0,
                                        cost: parseFloat(data[2]) || 0,
                                        tax_rate: parseFloat(data[3]) || 0,
                                        unit: data[6] ? data[6].split(',')[0] : 'Unit'
                                    });
                                } else if (window.zoloOpenQuickCreateProduct && window.zoloOpenQuickCreateProduct(val, tr)) {
                                    return;
                                } else if (window.zoloUnknownProduct && window.zoloUnknownProduct(val, tr, true)) {
                                    return;
                                }
                                tr.find('.row-qty').focus().select();
                            },
                            error: function(xhr) {
                                if (xhr.status === 404) {
                                    if (window.zoloOpenQuickCreateProduct && window.zoloOpenQuickCreateProduct(val, tr)) return;
                                    if (window.zoloUnknownProduct && window.zoloUnknownProduct(val, tr, true)) return;
                                }
                                tr.find('.row-qty').focus().select();
                            }
                        });
                    }
                } else {
                    tr.find('.row-qty').focus().select();
                }
            }
        });
    }

    // --- Add Row to Items Grid Table ---
    function addProductRow(item) {
        if (item.product_id) {
            ensureProductCached({
                id: item.product_id,
                name: item.product_name,
                code: item.product_code,
                cost: item.cost,
                price: item.price,
                tax_rate: item.tax_rate,
                unit: item.unit
            });
        }
        // Remove empty placeholder row if exists
        $('#order-table-body .empty-placeholder-row').remove();

        // If product already in grid and not manual edit, increment qty
        if (item.product_id && item.product_id > 0 && !item.is_manual && !item.preserve_line) {
            var existing = $('#order-table-body tr.order-item-row[data-product-id="' + item.product_id + '"]');
            if (existing.length) {
                var qtyInput = existing.find('.row-qty');
                var currentQty = parseFloat(qtyInput.val()) || 0;
                qtyInput.val((currentQty + (item.qty || 1)).toFixed(2)).trigger('input');
                existing.css('background-color', '#f5f3ff');
                setTimeout(function() { existing.css('background-color', ''); }, 400);
                return;
            }
        }

        rowCounter++;
        var rate = Number(item.price ?? item.rate ?? 0);
        var qty = Number(item.qty ?? 1);

        // Check Header Tax Classification Mode
        var $headerTaxSel = $('#sale_type_id');
        var headerOpt = $headerTaxSel.find('option:selected');
        var isHeaderMulti = headerOpt.data('is-multi') == '1' || headerOpt.data('is-multi') === 1;
        var headerRateAttr = headerOpt.data('tax-rate');
        var headerRate = (headerRateAttr !== undefined && headerRateAttr !== '' && headerRateAttr !== null) ? parseFloat(headerRateAttr) : null;

        var taxRate = item.tax_rate !== undefined ? parseFloat(item.tax_rate) : 0;
        var isTaxLocked = false;
        if (!item.preserve_line && !isHeaderMulti && headerRate !== null && !isNaN(headerRate)) {
            taxRate = headerRate;
            isTaxLocked = true;
        }

        var amount = rate * qty;
        var taxAmount = amount * (taxRate / 100);
        var lineTotal = amount + taxAmount;
        var unitVal = item.unit || item.unit_code || 'Pc';
        var docLot = ($('#lot_number').val() || '').trim();
        var initialBatch = (item.batch_no !== undefined && item.batch_no !== null && item.batch_no !== '') ? String(item.batch_no).trim() : docLot;
        var isCustomBatch = (initialBatch && docLot && initialBatch !== docLot) ? '1' : '0';

        var tr = $(`
            <tr class="order-item-row" data-row-id="${rowCounter}" data-product-id="${item.product_id || 0}" data-batch-id="${Number(item.product_batch_id) || ''}" data-batch-custom="${isCustomBatch}">
                <td class="u-ta-center u-fw-600 u-c-text-muted u-va-middle">${$('#order-table-body tr.order-item-row').length + 1}</td>
                <td>
                    <div class="row-item-input-wrap ${Number(item.product_id) > 0 ? 'has-product' : ''}">
                        <input type="text" name="product_name_text[]" class="form-control form-control-sm row-item-name" value="${escapeHtml(item.product_name || '')}" placeholder="Search item or scan..." title="${item.product_code ? 'Code: ' + item.product_code : ''}" autocomplete="off">
                        <button type="button" class="btn-quick-edit-product" title="Edit product master" aria-label="Edit Product">
                            <i class="dripicons-document-edit"></i><span>Edit</span>
                        </button>
                    </div>
                    <input type="hidden" name="product_id[]" class="row-product-id" value="${item.product_id || 0}">
                    <input type="hidden" name="product_code[]" class="row-product-code" value="${escapeHtml(item.product_code || '')}">
                    <div class="row-lot-badge-container mt-1 ${initialBatch ? '' : 'd-none'}">
                        <span class="badge badge-light border text-muted u-fs-10px row-lot-badge" title="Lot / Batch for this item">
                            <i class="dripicons-tag mr-1 text-primary"></i>Lot: <span class="row-lot-text">${escapeHtml(initialBatch)}</span>
                        </span>
                    </div>
                    ${window.warrantyEnabled && item.warranty_eligible ? `
                    <div class="mt-1">
                        <span class="badge badge-light border text-success u-fs-10px"><i class="dripicons-checkmark mr-1"></i>Warranty: ${parseInt(item.warranty_months || 12, 10)} mo</span>
                    </div>` : ''}
                    ${window.isOpticalProfile ? `
                    <div class="optical-rx-strip d-flex align-items-center mt-1 pt-1 border-top">
                        <span class="badge badge-info text-white px-1 optical-type-badge ${!(item.type_name || item.product_type_name) ? 'd-none' : ''}"><strong class="optical-type-text">${escapeHtml(item.type_name || item.product_type_name || '')}</strong></span>
                        <span class="badge badge-light border text-muted px-1 optical-base-badge ${!item.base ? 'd-none' : ''}">Base: <strong class="optical-base-text">${escapeHtml(item.base || '')}</strong></span>
                        <span class="badge badge-light border text-muted px-1 optical-dia-badge ${!item.dia ? 'd-none' : ''}">DIA: <strong class="optical-dia-text">${escapeHtml(item.dia || '')}</strong></span>
                        <span class="text-muted ml-1 optical-rx-label">Rx:</span>
                        <input type="text" name="sph[]" class="form-control form-control-sm row-sph px-1 text-center" placeholder="SPH" value="${escapeHtml(item.sph || '')}" title="Sphere (SPH)">
                        <input type="text" name="cyl[]" class="form-control form-control-sm row-cyl px-1 text-center" placeholder="CYL" value="${escapeHtml(item.cyl || '')}" title="Cylinder (CYL)">
                        <input type="text" name="axis[]" class="form-control form-control-sm row-axis px-1 text-center" placeholder="AXIS" value="${escapeHtml(item.axis || '')}" title="Axis (1-180)">
                        <input type="text" name="addition[]" class="form-control form-control-sm row-addition px-1 text-center" placeholder="ADD" value="${escapeHtml(item.addition || '')}" title="Addition (ADD)">
                        <select name="lr[]" class="form-control form-control-sm custom-select-native row-lr px-1 text-center" title="Eye (L/R/Pair)">
                            <option value="" ${!item.lr ? 'selected' : ''}>-</option>
                            <option value="L" ${item.lr === 'L' ? 'selected' : ''}>L</option>
                            <option value="R" ${item.lr === 'R' ? 'selected' : ''}>R</option>
                            <option value="Pair" ${item.lr === 'Pair' ? 'selected' : ''}>Pair</option>
                        </select>
                        <input type="hidden" name="base[]" class="row-base" value="${escapeHtml(item.base || '')}">
                        <input type="hidden" name="dia[]" class="row-dia" value="${escapeHtml(item.dia || '')}">
                    </div>` : ''}
                </td>
                <td>
                    <select name="sale_type_line[]" class="form-control form-control-sm custom-select-native row-type-select">
                        <option value="Sale" selected>Sale</option>
                        <option value="Taxable">Taxable</option>
                        <option value="Exempt">Exempt</option>
                        <option value="Zero Rated">Zero</option>
                    </select>
                </td>
                <td>
                    <select name="sale_unit[]" class="form-control form-control-sm custom-select-native row-unit-select">
                        ${unitList.map(u => `<option value="${escapeHtml(u.unit_name)}" ${u.unit_name === unitVal || u.unit_code === unitVal ? 'selected' : ''}>${escapeHtml(u.unit_name)}</option>`).join('')}
                    </select>
                </td>
                <td class="u-ta-right">
                    <input type="number" name="net_unit_price[]" class="form-control form-control-sm row-rate text-right" value="${rate}" step="0.0001" min="0" required>
                </td>
                <td class="u-ta-center">
                    <input type="number" name="qty[]" class="form-control form-control-sm row-qty text-center" value="${qty}" step="any" min="0.01">
                </td>
                <td class="u-ta-right">
                    <input type="number" name="row_amount[]" class="form-control form-control-sm row-amount text-right" value="${amount.toFixed(decimalPlaces)}" step="0.01">
                    <input type="hidden" name="subtotal[]" class="row-subtotal-input" value="${lineTotal.toFixed(decimalPlaces)}">
                </td>
                <td>
                    <select name="tax_rate[]" class="form-control form-control-sm custom-select-native row-tax-rate ${isTaxLocked ? 'is-locked' : ''}">
                        <option value="0" ${taxRate == 0 ? 'selected' : ''}>0%</option>
                        ${(function() {
                            var opts = '';
                            if (taxList && taxList.length) {
                                taxList.forEach(function(t) {
                                    var r = parseFloat(t.rate) || 0;
                                    if (r > 0) {
                                        opts += `<option value="${r}" ${r === taxRate ? 'selected' : ''}>${r}%</option>`;
                                    }
                                });
                            }
                            if (taxRate > 0 && !(taxList || []).some(function(t){ return parseFloat(t.rate) === taxRate; })) {
                                opts += `<option value="${taxRate}" selected>${taxRate}%</option>`;
                            }
                            return opts;
                        })()}
                    </select>
                    <input type="hidden" name="tax[]" class="row-tax-amount-input" value="${taxAmount.toFixed(decimalPlaces)}">
                </td>
                <td class="u-ta-right">
                    <input type="number" class="form-control form-control-sm row-total text-right u-bg-surface-2 u-fw-700 u-c-success" value="${lineTotal.toFixed(decimalPlaces)}" step="0.01" readonly>
                </td>
                <td class="u-ta-center u-va-middle">
                    <div class="u-d-flex u-items-center u-justify-center u-gap-2px">
                        <button type="button" class="btn btn-sm btn-outline-primary btn-edit-row" title="Edit row details (batch, expiry, serial)">
                            <i class="dripicons-pencil"></i>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger btn-delete-row" title="Delete Row">
                            <i class="dripicons-trash"></i>
                        </button>
                    </div>
                    <input type="hidden" name="discount[]" class="row-discount-val" value="${item.discount || 0}">
                    <input type="hidden" name="recieved[]" value="${qty}">
                    <input type="hidden" name="batch_no[]" class="row-batch-val" value="${escapeHtml(initialBatch || '')}">
                    <input type="hidden" name="expired_date[]" class="row-expire-val" value="${escapeHtml(item.expired_date || '')}">
                    <input type="hidden" name="imei_number[]" class="row-imei-val" value="${escapeHtml(item.imei_number || '')}">
                </td>
            </tr>
        `);

        $('#order-table-body').append(tr);
        initRowItemAutocomplete(tr.find('.row-item-name'));
        if (item.is_manual) {
            tr.find('.row-item-name').focus();
        }
        recalcTableSummary();
        $('#items-meta-count').text($('#order-table-body tr.order-item-row').length + ' line(s)');
        $(document).trigger('command-center-row-added', [tr]);
    }

    // Manual Add Row (+ Add row button)
    $('#btn-add-item-row').on('click', function() {
        addProductRow({
            product_id: 0,
            product_name: '',
            product_code: '',
            price: 0,
            cost: 0,
            tax_rate: 0,
            unit: 'Unit',
            qty: 1,
            is_manual: true
        });
    });

    // Enter / Tab navigation inside table rows to auto-add row
    $(document).on('keydown', '.order-item-row .row-rate, .order-item-row .row-qty, .order-item-row .row-amount', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            var $row = $(this).closest('tr');
            if ($row.is(':last-child')) {
                addProductRow({ is_manual: true });
            } else {
                $row.next('tr').find('.row-item-name').focus();
            }
        }
    });

    // Multi-Item Modal Batch Picker
    var multiItemSearchTimer = null;
    function populateMultiItemModal(items) {
        var tbody = $('#multi-item-tbody');
        tbody.empty();
        var list = items || allProducts.filter(matchesProductMode);
        if (!list.length) {
            tbody.append('<tr><td colspan="6" class="text-center text-muted py-4">No matching items found. Type above to search the product catalog.</td></tr>');
            updateMultiItemCount();
            return;
        }
        list.forEach(function(p) {
            ensureProductCached(p);
            tbody.append(`
                <tr class="multi-item-row" data-id="${p.id}" data-name="${escapeHtml((p.name || '').toLowerCase())}" data-code="${escapeHtml((p.code || '').toLowerCase())}">
                    <td class="u-ta-center">
                        <input type="checkbox" class="multi-item-check" data-product-id="${p.id}">
                    </td>
                    <td>
                        <div class="u-fw-600 u-c-text">${escapeHtml(p.name)}</div>
                    </td>
                    <td>
                        <span class="badge badge-light border">${escapeHtml(p.code)}</span>
                    </td>
                    <td class="u-ta-right u-fw-600 u-c-success">
                        ₹ ${Number(p.price ?? p.cost ?? 0).toFixed(decimalPlaces)}
                    </td>
                    <td class="u-ta-center">
                        <input type="number" class="form-control form-control-sm multi-item-qty text-center u-h-24px u-w-60px u-m-auto u-fs-11px" value="1" min="1">
                    </td>
                    <td class="u-ta-center u-c-text-muted u-fs-11px">
                        ${escapeHtml(p.unit || 'Unit')}
                    </td>
                </tr>
            `);
        });
        updateMultiItemCount();
    }

    $('#multi-item-modal').on('show.bs.modal', function() {
        populateMultiItemModal();
        $('#multi-item-filter').val('');
        $('#multi-item-select-all').prop('checked', false);
    });

    $('#multi-item-filter').on('input', function() {
        var term = $(this).val().trim();
        clearTimeout(multiItemSearchTimer);
        if (!term) {
            populateMultiItemModal();
            return;
        }
        multiItemSearchTimer = setTimeout(function() {
            // Local filter for the multi-item modal — no async lookup needed since allProducts is already loaded.
            var lowerTerm = term.toLowerCase();
            var filtered = allProducts.filter(function(p) {
                return matchesProductMode(p) && (
                    (p.name || '').toLowerCase().includes(lowerTerm) ||
                    (p.code || '').toLowerCase().includes(lowerTerm)
                );
            });
            filtered.forEach(ensureProductCached);
            populateMultiItemModal(filtered);
        }, 200);
    });

    $('#multi-item-select-all').on('change', function() {
        var checked = $(this).is(':checked');
        $('#multi-item-tbody tr:visible .multi-item-check').prop('checked', checked);
        updateMultiItemCount();
    });

    $(document).on('change', '.multi-item-check', function() {
        updateMultiItemCount();
    });

    function updateMultiItemCount() {
        var count = $('.multi-item-check:checked').length;
        $('#multi-item-count-badge').text(count + ' selected');
        $('#btn-add-selected-items').text('+ Add ' + count + ' Selected Item' + (count === 1 ? '' : 's') + ' to Voucher');
    }

    $('#btn-add-selected-items').on('click', function() {
        $('.multi-item-check:checked').each(function() {
            var productId = $(this).data('product-id');
            var tr = $(this).closest('tr');
            var qty = parseFloat(tr.find('.multi-item-qty').val()) || 1;
            var prod = allProducts.find(p => String(p.id) === String(productId));
            if (prod) {
                addProductRow({
                    product_id: prod.id,
                    product_name: prod.name,
                    product_code: prod.code,
                    price: prod.price,
                    cost: prod.cost,
                    tax_rate: prod.tax_rate,
                    unit: prod.unit,
                    qty: qty
                });
            }
        });
        $('#multi-item-modal').modal('hide');
        $('.multi-item-check').prop('checked', false);
        $('#multi-item-select-all').prop('checked', false);
        updateMultiItemCount();
        $productSearch.focus();
    });

    // Quick Create Item - Full Compact Add Product Modal Handling
    function calcQuickPrice() {
        var c = parseFloat($('#quick-item-cost').val()) || 0;
        var m = parseFloat($('#quick-item-margin').val()) || 0;
        var type = $('#quick-item-margin-type').val() || 'percentage';
        var p = c;
        if (type === 'percentage') {
            p = c + (c * (m / 100));
        } else {
            p = c + m;
        }
        $('#quick-item-price').val(p.toFixed(decimalPlaces));
    }
    $('#quick-item-cost, #quick-item-margin, #quick-item-margin-type').on('input change', calcQuickPrice);
    $('#quick-item-price').on('input', function() {
        var c = parseFloat($('#quick-item-cost').val()) || 0;
        var p = parseFloat($(this).val()) || 0;
        var type = $('#quick-item-margin-type').val() || 'percentage';
        if (type === 'percentage') {
            if (c > 0) {
                var m = ((p - c) / c) * 100;
                $('#quick-item-margin').val(m.toFixed(2));
            }
        } else {
            $('#quick-item-margin').val((p - c).toFixed(decimalPlaces));
        }
    });

    $('#btn-quick-gen-code').on('click', function() {
        $('#quick-item-code').val('ITM-' + Math.floor(100000 + Math.random() * 900000));
    });

    // Inline Category Creation Handlers
    $('#btn-quick-add-category').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $('#quick-cat-name-input').val('');
        $('#quick-create-category-modal').modal('show');
    });

    $('#btn-submit-quick-cat').on('click', function() {
        var name = $('#quick-cat-name-input').val().trim();
        if (!name) {
            alert('Please enter a category name');
            return;
        }
        var btn = $(this).prop('disabled', true).text('Saving...');
        $.ajax({
            type: 'POST',
            url: '{{ route("categories.quick-store") }}',
            data: {
                _token: '{{ csrf_token() }}',
                name: name
            },
            success: function(res) {
                btn.prop('disabled', false).text('Save Category');
                if (res && res.category) {
                    var newOpt = `<option value="${res.category.id}" selected>${res.category.name}</option>`;
                    $('#quick-item-category').append(newOpt).val(res.category.id);
                    $('#quick-create-category-modal').modal('hide');
                }
            },
            error: function() {
                btn.prop('disabled', false).text('Save Category');
                alert('Failed to save category');
            }
        });
    });

    // Inline Brand Creation Handlers
    $('#btn-quick-add-brand').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $('#quick-brand-title-input').val('');
        $('#quick-create-brand-modal').modal('show');
    });

    $('#btn-submit-quick-brand').on('click', function() {
        var title = $('#quick-brand-title-input').val().trim();
        if (!title) {
            alert('Please enter a brand title');
            return;
        }
        var btn = $(this).prop('disabled', true).text('Saving...');
        $.ajax({
            type: 'POST',
            url: '{{ route("brands.quick-store") }}',
            data: {
                _token: '{{ csrf_token() }}',
                title: title
            },
            success: function(res) {
                btn.prop('disabled', false).text('Save Brand');
                if (res && res.brand) {
                    var newOpt = `<option value="${res.brand.id}" selected>${res.brand.title}</option>`;
                    $('#quick-item-brand').append(newOpt).val(res.brand.id);
                    $('#quick-create-brand-modal').modal('hide');
                }
            },
            error: function() {
                btn.prop('disabled', false).text('Save Brand');
                alert('Failed to save brand');
            }
        });
    });

    // --- Inline Party Creation Handlers ---
    $(document).on('click', '.btn-open-party-modal, #btn-quick-new-party', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var partyType = $(this).data('party-type') || 'customer';
        $('#party_type_input').val(partyType);
        if (partyType === 'customer') {
            $('#quick-party-modal-title').html('<i class="fa fa-user-plus text-primary mr-1"></i> Add Customer');
            $('#party-both-checkbox').prop('checked', false);
            $('#party-customer-group-col').show();
        } else {
            $('#quick-party-modal-title').html('<i class="fa fa-truck text-primary mr-1"></i> Add Supplier');
            $('#party-both-checkbox').prop('checked', false);
            $('#party-customer-group-col').hide();
        }
        $('#party-form-error').hide().empty();
        $('#quick-create-party-modal').modal('show');
        setTimeout(function() {
            $('#party-name').focus();
        }, 300);
    });

    $('#party-both-checkbox').on('change', function() {
        if ($(this).is(':checked') || $('#party_type_input').val() === 'customer') {
            $('#party-customer-group-col').slideDown(200);
        } else {
            $('#party-customer-group-col').slideUp(200);
        }
    });

    // --- GSTIN 1-Click Auto-Fill & Instant Statutory Decoding (100% Free) ---
    var GST_STATE_MAP = {
        '01': 'Jammu and Kashmir', '02': 'Himachal Pradesh', '03': 'Punjab', '04': 'Chandigarh',
        '05': 'Uttarakhand', '06': 'Haryana', '07': 'Delhi', '08': 'Rajasthan',
        '09': 'Uttar Pradesh', '10': 'Bihar', '11': 'Sikkim', '12': 'Arunachal Pradesh',
        '13': 'Nagaland', '14': 'Manipur', '15': 'Mizoram', '16': 'Tripura',
        '17': 'Meghalaya', '18': 'Assam', '19': 'West Bengal', '20': 'Jharkhand',
        '21': 'Odisha', '22': 'Chhattisgarh', '23': 'Madhya Pradesh', '24': 'Gujarat',
        '26': 'Dadra and Nagar Haveli and Daman and Diu', '27': 'Maharashtra',
        '28': 'Andhra Pradesh (Old)', '29': 'Karnataka', '30': 'Goa', '31': 'Lakshadweep',
        '32': 'Kerala', '33': 'Tamil Nadu', '34': 'Puducherry', '35': 'Andaman and Nicobar Islands',
        '36': 'Telangana', '37': 'Andhra Pradesh', '38': 'Ladakh', '97': 'Other Territory'
    };

    var GST_PAN_CONSTITUTIONS = {
        'P': 'Proprietorship / Individual', 'C': 'Company / Corporation', 'F': 'Partnership Firm / LLP',
        'H': 'Hindu Undivided Family (HUF)', 'A': 'Association of Persons (AOP)', 'B': 'Body of Individuals (BOI)',
        'G': 'Government Agency', 'J': 'Artificial Juridical Person', 'L': 'Local Authority', 'T': 'Trust'
    };

    function validateGstinChecksum(gstin) {
        if (!/^(0[1-9]|[12][0-9]|3[0-8])[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/.test(gstin)) {
            return false;
        }
        var alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        var sum = 0, factor = 2;
        for (var i = 13; i >= 0; i--) {
            var n = alphabet.indexOf(gstin[i]) * factor;
            sum += Math.floor(n / 36) + (n % 36);
            factor = (factor === 2) ? 1 : 2;
        }
        return alphabet[(36 - (sum % 36)) % 36] === gstin[14];
    }

    function updateGstClientInsight(gstin) {
        gstin = (gstin || '').trim().toUpperCase();
        if (gstin.length < 2) {
            $('#party-modal-gst-badge').hide();
            $('#party-gst-preview-strip').hide();
            $('#party-pan-display').val('');
            return;
        }
        var stateCode = gstin.substring(0, 2);
        var stateName = GST_STATE_MAP[stateCode];

        // Auto-fill State input field immediately
        if (stateName && !$('#party-state').val()) {
            $('#party-state').val(stateName);
        }

        // Full 10-char PAN extraction (characters 2 to 12)
        var pan = gstin.length >= 12 ? gstin.substring(2, 12) : (gstin.length > 2 ? gstin.substring(2) : '');
        $('#party-pan-display').val(pan);
        var panType = pan.length >= 4 ? pan[3] : '';
        var constitution = GST_PAN_CONSTITUTIONS[panType] || '';

        // Supply type compared to Tamil Nadu (33)
        var isLocal = (stateCode === '33');
        var taxRule = isLocal ? 'Intra-State (CGST+SGST)' : 'Inter-State (IGST)';

        if (stateName) {
            $('#gst-strip-state').text(stateCode + ' - ' + stateName).show();
            $('#gst-strip-const').text(constitution || 'Business Entity').toggle(!!constitution);
            $('#gst-strip-tax').text(taxRule).show();
            $('#party-gst-preview-strip').slideDown(150);
        }

        if (gstin.length === 15) {
            var isValid = validateGstinChecksum(gstin);
            if (isValid) {
                $('#party-modal-gst-badge').removeClass('badge-danger badge-secondary').addClass('badge-success').text('✔ Valid GSTIN').show();
                $('#gst-strip-msg').html('<span class="text-success font-weight-bold">✔ Luhn Mod-36 Checksum verified.</span> Click <strong>Fetch Details</strong> to load full registered name, address, and live filing status.');
            } else {
                $('#party-modal-gst-badge').removeClass('badge-success badge-secondary').addClass('badge-danger').text('✖ Invalid Checksum').show();
                $('#gst-strip-msg').html('<span class="text-danger font-weight-bold">GSTIN checksum does not match official statutory algorithm.</span>');
            }
        } else {
            $('#party-modal-gst-badge').removeClass('badge-success badge-danger').addClass('badge-secondary').text(gstin.length + '/15').show();
            $('#gst-strip-msg').text('Enter full 15 characters to verify official checksum and fetch details.');
        }
    }

    $('#party-vat-number').on('input change', function() {
        var val = $(this).val().toUpperCase();
        $(this).val(val);
        updateGstClientInsight(val);
    });

    function executeGstLookup() {
        var gstin = $('#party-vat-number').val().trim().toUpperCase();
        if (!gstin) {
            alert('Please enter a GSTIN first.');
            $('#party-vat-number').focus();
            return;
        }

        var $btn = $('#btn-fetch-gstin');
        var originalBtn = $btn.html();
        $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin mr-1"></i> Fetching...');

        $.ajax({
            type: 'POST',
            url: '{{ route("parties.gst-lookup") }}',
            data: {
                _token: '{{ csrf_token() }}',
                gstin: gstin
            },
            dataType: 'json',
            success: function(res) {
                $btn.prop('disabled', false).html(originalBtn);
                if (res && res.success) {
                    if (res.pan) {
                        $('#party-pan-display').val(res.pan);
                    }
                    if (res.state_name) {
                        $('#party-state').val(res.state_name);
                    }
                    if (res.is_valid) {
                        $('#party-modal-gst-badge').removeClass('badge-danger badge-secondary').addClass('badge-success').text('✔ Valid GSTIN').show();
                    } else if (res.error) {
                        $('#party-modal-gst-badge').removeClass('badge-success badge-secondary').addClass('badge-danger').text('✖ Invalid Checksum').show();
                    }

                    $('#gst-strip-state').text((res.state_code || '') + ' - ' + (res.state_name || '')).show();
                    $('#gst-strip-const').text(res.constitution || 'Business Entity').toggle(!!res.constitution);
                    $('#gst-strip-tax').text(res.tax_rule || '').show();
                    $('#party-gst-preview-strip').slideDown(150);

                    var p = res.party || res.gst_details;
                    if (p) {
                        // Populate Input Fields
                        if (p.name) $('#party-name').val(p.name);
                        if (p.company_name) $('#party-company-name').val(p.company_name);
                        if (p.address) $('#party-address').val(p.address);
                        if (p.city) $('#party-city').val(p.city);
                        if (p.state) $('#party-state').val(p.state);
                        if (p.postal_code) $('#party-postal-code').val(p.postal_code);
                        if (p.country) $('#party-country').val(p.country);
                        if (p.phone_number && !$('#party-phone-number').val()) $('#party-phone-number').val(p.phone_number);
                        if (p.email && !$('#party-email').val()) $('#party-email').val(p.email);

                        // Populate Badges
                        var status = p.status || p.registration_status;
                        if (status) {
                            var isAct = status.toLowerCase() === 'active' || status.toLowerCase() === 'act';
                            var isCnl = status.toLowerCase().indexOf('cancel') !== -1;
                            var badgeClass = isAct ? 'badge-success' : (isCnl ? 'badge-danger' : 'badge-warning');
                            var statusLabel = '● ' + status;
                            if (p.cancellation_date) {
                                statusLabel += ' (' + p.cancellation_date + ')';
                            }
                            $('#gst-strip-status').removeClass('badge-success badge-danger badge-warning').addClass(badgeClass).text(statusLabel).show();
                        } else {
                            $('#gst-strip-status').hide();
                        }

                        if (p.taxpayer_type) {
                            $('#gst-strip-taxpayer').text(p.taxpayer_type).show();
                        } else {
                            $('#gst-strip-taxpayer').hide();
                        }

                        if (p.registration_date) {
                            $('#gst-strip-regdate').text('Reg: ' + p.registration_date).show();
                        } else {
                            $('#gst-strip-regdate').hide();
                        }

                        if (p.gstr3b_filed_till) {
                            $('#gst-strip-filing').text('GSTR-3B: ' + p.gstr3b_filed_till).show();
                        } else if (p.filing_frequency) {
                            $('#gst-strip-filing').text('Filing: ' + p.filing_frequency).show();
                        } else {
                            $('#gst-strip-filing').hide();
                        }

                        if (p.nature_of_business) {
                            var nat = p.nature_of_business;
                            if (nat.length > 40) nat = nat.substring(0, 38) + '...';
                            $('#gst-strip-nature').text('Business: ' + nat).attr('title', p.nature_of_business).show();
                        } else {
                            $('#gst-strip-nature').hide();
                        }

                        var sourceLabel = p.source === 'live_api' ? '✔ Live GST Registry match!' : '✔ Matched existing party in ERP!';
                        var detailMsg = '<span class="text-success font-weight-bold">' + sourceLabel + '</span> Registered trade name and full address loaded.';
                        if (p.legal_name && p.trade_name && p.legal_name !== p.trade_name) {
                            detailMsg += ' <span class="text-muted d-block mt-1 u-fs-11px">Legal: <em>' + p.legal_name + '</em> | Trade: <em>' + p.trade_name + '</em></span>';
                        }
                        $('#gst-strip-msg').html(detailMsg);
                    } else if (res.provider_message) {
                        $('#gst-strip-msg').html('<span class="text-warning font-weight-bold">⚠ Provider note:</span> ' + res.provider_message);
                    } else {
                        $('#gst-strip-msg').html('<span class="text-info font-weight-bold">✔ Statutory Verified:</span> ' + res.state_name + ' (' + res.constitution + '). State set automatically.');
                    }
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).html(originalBtn);
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'GST lookup failed.';
                alert(msg);
            }
        });
    }

    $('#btn-fetch-gstin').on('click', function(e) {
        e.preventDefault();
        executeGstLookup();
    });

    $('#party-vat-number').on('keypress', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            executeGstLookup();
        }
    });

    $('#btn-open-gst-portal').on('click', function(e) {
        var gstin = $('#party-vat-number').val().trim().toUpperCase();
        if (gstin && navigator.clipboard) {
            navigator.clipboard.writeText(gstin);
        }
    });

    $('#quick-create-party-form').on('submit', function(e) {
        e.preventDefault();
        var $btn = $('#btn-save-party');
        var originalText = $btn.html();
        $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin mr-1"></i> Saving...');
        $('#party-form-error').hide().empty();

        var formData = $(this).serialize();

        $.ajax({
            type: 'POST',
            url: '{{ route("parties.quick-store") }}',
            data: formData,
            dataType: 'json',
            success: function(res) {
                $btn.prop('disabled', false).html(originalText);
                if (res && res.success) {
                    var party = res.customer || res.supplier;
                    if (party && $('#customer_id').length) {
                        var label = party.name + ' (' + (party.company_name || party.phone_number || 'Individual') + ')';
                        var newOpt = $('<option>', {
                            value: party.id,
                            text: label,
                            'data-tax-no': party.tax_no || party.vat_number || '',
                            'data-address': party.address || '',
                            'data-city': party.city || '',
                            'data-state': party.state || '',
                            'data-postal': party.postal_code || '',
                            'data-credit-days': party.credit_days || 0
                        });
                        $('#customer_id').append(newOpt);
                        $('#customer_id').val(party.id).trigger('change');
                        if ($.fn.selectpicker) {
                            $('#customer_id').selectpicker('refresh');
                        }
                    }

                    $('#quick-create-party-modal').modal('hide');
                    $('#quick-create-party-form')[0].reset();
                } else {
                    $('#party-form-error').text((res && res.message) ? res.message : 'Failed to save party').show();
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).html(originalText);
                var errText = 'An error occurred while saving party.';
                if (xhr.responseJSON && xhr.responseJSON.errors) {
                    var msgs = [];
                    $.each(xhr.responseJSON.errors, function(k, v) {
                        msgs.push(v[0]);
                    });
                    errText = msgs.join('<br>');
                } else if (xhr.responseJSON && xhr.responseJSON.message) {
                    errText = xhr.responseJSON.message;
                }
                $('#party-form-error').html(errText).show();
            }
        });
    });

    $(document).on('zolo:product-updated', function(e, p, prevMaster) {
        if (window.zoloSyncUpdatedProductInGrid) {
            window.zoloSyncUpdatedProductInGrid(p, prevMaster, {
                products: allProducts,
                codes: lims_product_code,
                units: unitList,
                rateField: 'price',
                escapeHtml: escapeHtml,
                recalc: recalcTableSummary,
            });
        }
    });

    $('#quick-create-item-form').on('submit', function(e) {
        e.preventDefault();
        if ($('#quick-edit-product-id').val()) {
            if (window.zoloSubmitQuickEditProduct) window.zoloSubmitQuickEditProduct(this);
            return;
        }
        var name = $('#quick-item-name').val().trim();
        var code = $('#quick-item-code').val().trim();
        var cost = parseFloat($('#quick-item-cost').val()) || 0;
        var price = parseFloat($('#quick-item-price').val()) || cost;
        var unitId = $('#quick-item-unit').val();
        var taxOption = $('#quick-item-tax option:selected');
        var taxRate = parseFloat(taxOption.data('rate')) || 0;

        if (!name) return;

        var btn = $('#btn-quick-create-submit');
        btn.prop('disabled', true).text('Saving...');

        var formData = new FormData(this);
        formData.set('_token', '{{ csrf_token() }}');
        formData.set('name', name);
        formData.set('code', code);
        formData.set('cost', cost);
        formData.set('price', price);
        formData.set('unit_id', unitId || '');
        formData.set('sale_unit_id', $('#quick-item-sale-unit').val() || unitId || '');
        formData.set('purchase_unit_id', $('#quick-item-purchase-unit').val() || unitId || '');
        formData.set('tax_method', $('#quick-item-tax-method').val() || 1);
        if ($('#quick-item-tax').data('gst')) {
            formData.set('tax_category_id', $('#quick-item-tax').val() || '');
            formData.delete('tax_id');
        } else {
            formData.set('tax_id', $('#quick-item-tax').val() || '');
            formData.delete('tax_category_id');
        }
        ['is_batch', 'is_imei', 'featured', 'is_embeded', 'is_online', 'in_stock', 'is_initial_stock', 'is_diffPrice', 'is_variant', 'promotion', 'is_optical'].forEach(function(k) {
            formData.set(k, $('#quick-create-item-form [name="' + k + '"]').is(':checked') ? 1 : 0);
        });
        formData.set('product_type_id', $('#quick-item-product-type').val() || '');
        formData.set('base', $('#quick-item-base').val() || '');
        formData.set('addition', $('#quick-item-addition').val() || '');
        formData.set('lr', $('#quick-item-lr').val() || '');
        formData.set('dia', $('#quick-item-dia').val() || '');

        $.ajax({
            type: 'POST',
            url: '{{ route("products.quick-store") }}',
            data: formData,
            contentType: false,
            processData: false,
            success: function(res) {
                btn.prop('disabled', false).html('<i class="dripicons-checkmark"></i> 💾 Save & Add to Voucher');
                var p = (res && res.product) ? res.product : {
                    id: 0,
                    name: name,
                    code: code || ('ITM-' + Math.floor(100000 + Math.random() * 900000)),
                    price: price,
                    cost: cost,
                    tax_rate: taxRate,
                    unit: $('#quick-item-unit option:selected').text().split('(')[0].trim() || 'Unit',
                    value: (code || name) + '|' + name,
                    label: (code || name) + ' - ' + name
                };

                allProducts.unshift(p);
                lims_product_code.unshift(p.value);

                // A product added for an unknown typed name fills that row instead of adding another.
                var $newProductRow = window.zoloUnknownProductRow ? window.zoloUnknownProductRow() : null;
                if ($newProductRow) applyProductToRow($newProductRow, p);
                else addProductRow({
                    product_id: p.id,
                    product_name: p.name,
                    product_code: p.code,
                    price: p.price || price,
                    cost: p.cost || cost,
                    tax_rate: p.tax_rate || taxRate,
                    unit: p.unit,
                    qty: 1
                });

                $('#quick-create-item-modal').modal('hide');
                $('#quick-create-item-form')[0].reset();
                $('#quick-item-code').val('ITM-' + Math.floor(100000 + Math.random() * 900000));
                $productSearch.focus();
            },
            error: function(err) {
                btn.prop('disabled', false).html('<i class="dripicons-checkmark"></i> 💾 Save & Add to Voucher');
                var msg = 'Failed to create product.';
                if (err && err.responseJSON && err.responseJSON.message) {
                    msg += ' ' + err.responseJSON.message;
                }
                alert(msg);
            }
        });
    });

    // Delete Row
    $(document).on('click', '.btn-delete-row', function() {
        $(this).closest('tr').remove();
        reindexRows();
        recalcTableSummary();
        $('#items-meta-count').text($('#order-table-body tr.order-item-row').length + ' line(s)');
    });

    // Row Rate Change -> Updates Amount & Total
    $(document).on('input change', '.row-rate', function() {
        var tr = $(this).closest('tr');
        var rate = parseFloat($(this).val()) || 0;
        var qty = parseFloat(tr.find('.row-qty').val()) || 0;
        var taxRate = parseFloat(tr.find('.row-tax-rate').val()) || 0;

        var amount = rate * qty;
        var taxAmount = amount * (taxRate / 100);
        var lineTotal = amount + taxAmount;

        tr.find('.row-amount').val(amount.toFixed(decimalPlaces));
        tr.find('.row-tax-amount-input').val(taxAmount.toFixed(decimalPlaces));
        tr.find('.row-subtotal-input').val(lineTotal.toFixed(decimalPlaces));
        tr.find('.row-total').val(lineTotal.toFixed(decimalPlaces));
        recalcTableSummary();
    });

    // Row Qty Change -> Updates Amount & Total
    $(document).on('input change', '.row-qty', function() {
        var tr = $(this).closest('tr');
        var qty = parseFloat($(this).val()) || 0;
        var rate = parseFloat(tr.find('.row-rate').val()) || 0;
        var taxRate = parseFloat(tr.find('.row-tax-rate').val()) || 0;

        var amount = rate * qty;
        var taxAmount = amount * (taxRate / 100);
        var lineTotal = amount + taxAmount;

        tr.find('.row-amount').val(amount.toFixed(decimalPlaces));
        tr.find('.row-tax-amount-input').val(taxAmount.toFixed(decimalPlaces));
        tr.find('.row-subtotal-input').val(lineTotal.toFixed(decimalPlaces));
        tr.find('.row-total').val(lineTotal.toFixed(decimalPlaces));
        tr.find('input[name="recieved[]"]').val(qty);
        recalcTableSummary();
    });

    // Row Amount Change -> Two-Way Reactive Recalculation of Rate & Total
    $(document).on('input change', '.row-amount', function() {
        var tr = $(this).closest('tr');
        var amount = parseFloat($(this).val()) || 0;
        var qty = parseFloat(tr.find('.row-qty').val()) || 0;
        var taxRate = parseFloat(tr.find('.row-tax-rate').val()) || 0;

        var rate = qty > 0 ? (amount / qty) : 0;
        var taxAmount = amount * (taxRate / 100);
        var lineTotal = amount + taxAmount;

        tr.find('.row-rate').val(rate.toFixed(decimalPlaces));
        tr.find('.row-tax-amount-input').val(taxAmount.toFixed(decimalPlaces));
        tr.find('.row-subtotal-input').val(lineTotal.toFixed(decimalPlaces));
        tr.find('.row-total').val(lineTotal.toFixed(decimalPlaces));
        recalcTableSummary();
    });

    // Row Tax Rate Change -> Updates Tax Amount & Total
    $(document).on('input change', '.row-tax-rate', function() {
        var tr = $(this).closest('tr');
        var amount = parseFloat(tr.find('.row-amount').val()) || 0;
        var taxRate = parseFloat($(this).val()) || 0;

        var taxAmount = amount * (taxRate / 100);
        var lineTotal = amount + taxAmount;

        tr.find('.row-tax-amount-input').val(taxAmount.toFixed(decimalPlaces));
        tr.find('.row-subtotal-input').val(lineTotal.toFixed(decimalPlaces));
        tr.find('.row-total').val(lineTotal.toFixed(decimalPlaces));
        recalcTableSummary();
    });

    // --- Reactive Tax Classification Sync to Items Grid ---
    function syncTaxClassificationToRows() {
        var $sel = $('#sale_type_id');
        var selectedOption = $sel.find('option:selected');
        var isMulti = selectedOption.data('is-multi') == '1' || selectedOption.data('is-multi') === 1;
        var taxRateAttr = selectedOption.data('tax-rate');
        var fixedRate = (taxRateAttr !== undefined && taxRateAttr !== '' && taxRateAttr !== null) ? parseFloat(taxRateAttr) : null;

        if (!isMulti && fixedRate !== null && !isNaN(fixedRate)) {
            // Apply single GST classification across all table rows & lock select
            $('#order-table-body tr.order-item-row').each(function() {
                var tr = $(this);
                var tSel = tr.find('.row-tax-rate');
                var matched = false;
                tSel.find('option').each(function() {
                    if (parseFloat($(this).val()) === fixedRate) {
                        tSel.val($(this).val());
                        matched = true;
                        return false;
                    }
                });
                if (!matched) {
                    tSel.append(`<option value="${fixedRate}">${fixedRate}%</option>`);
                    tSel.val(fixedRate);
                }
                tSel.css({
                    'pointer-events': 'none',
                    'background-color': '#f1f5f9',
                    'color': '#475569',
                    'cursor': 'not-allowed'
                });

                var amount = parseFloat(tr.find('.row-amount').val()) || 0;
                var taxAmount = amount * (fixedRate / 100);
                var lineTotal = amount + taxAmount;
                tr.find('.row-tax-amount-input').val(taxAmount.toFixed(decimalPlaces));
                tr.find('.row-subtotal-input').val(lineTotal.toFixed(decimalPlaces));
                tr.find('.row-total').val(lineTotal.toFixed(decimalPlaces));
            });
            recalcTableSummary();
        } else {
            // Multi-tax: Unlock so user can freely select any tax rate per row
            $('#order-table-body tr.order-item-row').each(function() {
                var tr = $(this);
                var tSel = tr.find('.row-tax-rate');
                tSel.css({
                    'pointer-events': 'auto',
                    'background-color': '',
                    'color': '',
                    'cursor': 'pointer'
                });
            });
        }
    }

    $('#sale_type_id').on('change', syncTaxClassificationToRows);

    // --- Lot / Batch Synchronization & Propagation ---
    var lotOverridden = false;

    function propagateLotToRows(lotValue) {
        lotValue = (lotValue || '').trim();
        $('#order-table-body tr.order-item-row').each(function() {
            var tr = $(this);
            if (tr.attr('data-batch-custom') !== '1') {
                tr.find('.row-batch-val').val(lotValue);
                var badgeCont = tr.find('.row-lot-badge-container');
                if (lotValue) {
                    badgeCont.removeClass('d-none').find('.row-lot-text').text(lotValue);
                } else {
                    badgeCont.addClass('d-none');
                }
            }
        });
    }

    function syncLotFromBillNo() {
        if (!lotOverridden) {
            var billNo = ($('#customer_po_no').val() || '').trim() || ($('#reference_no').val() || '').trim();
            $('#lot_number').val(billNo);
            $('#sale-lot-mode').text('Auto').removeClass('badge-warning text-dark').addClass('badge-light text-primary border');
            propagateLotToRows(billNo);
        }
    }

    $('#customer_po_no, #reference_no').on('input change', function() {
        if (!lotOverridden) {
            syncLotFromBillNo();
        }
    });

    $('#lot_number').on('input change', function() {
        var val = $(this).val().trim();
        lotOverridden = true;
        $('#sale-lot-mode').text('Custom').removeClass('badge-light text-primary border').addClass('badge-warning text-dark border');
        propagateLotToRows(val);
    });

    $('#sale-lot-mode').on('click', function() {
        lotOverridden = false;
        syncLotFromBillNo();
    });

    // Open Row Detail Modal on Pencil Click
    $(document).on('click', '.btn-edit-row', function(e) {
        e.preventDefault();
        var tr = $(this).closest('tr');
        var rowId = tr.data('row-id');
        var itemName = tr.find('.row-item-name').val() || 'Item';
        $('#modal-target-row-id').val(rowId);
        $('#row-detail-modal-title').text('Item Details: ' + itemName);
        $('#modal-row-batch').val(tr.find('.row-batch-val').val() || '');
        $('#modal-row-expire').val(tr.find('.row-expire-val').val() || '');
        $('#modal-row-imei').val(tr.find('.row-imei-val').val() || '');
        $('#modal-row-discount').val(tr.find('.row-discount-val').val() || 0);
        $('#row-detail-modal').modal('show');
    });

    // Save Row Detail Modal
    $('#btn-save-row-detail').on('click', function() {
        var rowId = $('#modal-target-row-id').val();
        var tr = $('#order-table-body tr.order-item-row[data-row-id="' + rowId + '"]');
        if (tr.length) {
            var newBatch = ($('#modal-row-batch').val() || '').trim();
            tr.find('.row-batch-val').val(newBatch);
            tr.find('.row-expire-val').val($('#modal-row-expire').val());
            tr.find('.row-imei-val').val($('#modal-row-imei').val());
            tr.find('.row-discount-val').val($('#modal-row-discount').val());

            var docLot = ($('#lot_number').val() || '').trim();
            if (newBatch && newBatch !== docLot) {
                tr.attr('data-batch-custom', '1');
            } else {
                tr.removeAttr('data-batch-custom');
            }

            var badgeCont = tr.find('.row-lot-badge-container');
            if (newBatch) {
                badgeCont.removeClass('d-none').find('.row-lot-text').text(newBatch);
            } else {
                badgeCont.addClass('d-none');
            }
        }
        $('#row-detail-modal').modal('hide');
    });

    // Explicit Modal Open Handlers
    $('#btn-create-item-modal').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        if (window.zoloResetQuickModalMode) window.zoloResetQuickModalMode();
        $('#quick-create-item-form')[0].reset();
        if (window.syncQuickSections) window.syncQuickSections();
        $('#btn-quick-gen-code').trigger('click');
        $('#quick-create-item-modal').modal('show');
    });

    $('#btn-multi-item').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        populateMultiItemModal();
        $('#multi-item-modal').modal('show');
    });

    function reindexRows() {
        var rows = $('#order-table-body tr.order-item-row');
        $('#order-table-body .empty-placeholder-row').remove();
        if (rows.length === 0) {
            $('#order-table-body').append(`
                <tr class="empty-placeholder-row">
                    <td colspan="10" class="text-center text-muted py-4 u-fs-12px">
                        No items added yet. Search or scan above or click "+ Add row".
                    </td>
                </tr>
            `);
        } else {
            rows.each(function(index) {
                $(this).find('td:first').text(index + 1);
            });
        }
    }

    // --- Recalculate Table Summary Totals ---
    function recalcTableSummary() {
        var isNonGst = $('#hidden-is-non-gst').val() === '1';
        var net = 0;
        var tax = 0;
        var grand = 0;
        var totalQty = 0;
        var count = 0;

        $('#order-table-body tr.order-item-row').each(function() {
            count++;
            var rate = parseFloat($(this).find('.row-rate').val()) || 0;
            var qty = parseFloat($(this).find('.row-qty').val()) || 0;
            var taxRate = isNonGst ? 0 : (parseFloat($(this).find('.row-tax-rate').val()) || 0);
            var amount = rate * qty;
            var taxAmount = isNonGst ? 0 : (amount * (taxRate / 100));

            net += amount;
            tax += taxAmount;
            grand += (amount + taxAmount);
            totalQty += qty;
        });

        grand += (Number($('#hidden-shipping-cost').val()) || 0) - (Number($('#hidden-order-discount').val()) || 0);

        $('#display-net-amount').text('₹ ' + net.toFixed(decimalPlaces));
        $('#display-tax-amount').text('₹ ' + tax.toFixed(decimalPlaces));
        $('#display-grand-total').text('₹ ' + grand.toFixed(decimalPlaces));
        $('#header-grand-total-display').text('₹ ' + grand.toFixed(decimalPlaces));
        $('#items-meta-count').text(count + ' line(s) • 7 per page');

        $('#hidden-total-qty').val(totalQty);
        $('#hidden-total-price').val(net.toFixed(decimalPlaces));
        $('#hidden-total-tax').val(tax.toFixed(decimalPlaces));
        $('#hidden-grand-total').val(grand.toFixed(decimalPlaces));
    }

    $(document).on('click', '#seg-bill-mode button', function () {
        var mode = $(this).data('bill-mode');
        $('#seg-bill-mode button').removeClass('active');
        $(this).addClass('active');
        var isNon = mode === 'non_gst';
        $('#hidden-is-non-gst').val(isNon ? '1' : '0');
        $('#hidden-bill-type').val(isNon ? 'non_gst' : 'gst');

        $('#order-table-body tr.order-item-row').each(function () {
            var $row = $(this);
            if (isNon) {
                $row.find('.row-tax-rate').val('0');
                $row.find('.row-tax-amount-input').val('0.0000');
            } else {
                var id = $row.find('.row-product-id').val();
                var prod = (allProducts || []).find(p => String(p.id) === String(id));
                if (prod && prod.tax_rate !== undefined) {
                    $row.find('.row-tax-rate').val(String(prod.tax_rate));
                }
            }
        });
        recalcTableSummary();
    });

    $(document).on('click', '.btn-convert-to-gst', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        var ref = $(this).data('ref') || ('#' + id);
        if (!confirm('Are you sure you want to convert Non-GST Bill ' + ref + ' to a GST Bill? Full GST tax determination and compliance checks will be applied.')) {
            return;
        }
        var btn = $(this);
        btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Converting...');
        $.ajax({
            url: '{{ url("commercial/sale") }}/' + id + '/convert-to-gst',
            type: 'POST',
            data: { _token: '{{ csrf_token() }}' },
            dataType: 'json',
            success: function (res) {
                alert(res.message || 'Bill converted to GST successfully.');
                if ($.fn.DataTable.isDataTable('#sale-table')) {
                    $('#sale-table').DataTable().ajax.reload(null, false);
                } else {
                    location.reload();
                }
            },
            error: function (xhr) {
                btn.prop('disabled', false).html('<i class="fa fa-refresh text-success"></i> Convert to GST Bill');
                alert(xhr.responseJSON?.message || 'Failed to convert to GST bill. Check party GST details and product tax rates.');
            }
        });
    });

    // --- Customer Selection / Party Card Updates ---
    function updatePartyCard() {
        var opt = $('#customer_id option:selected');
        if (opt.length && opt.val() && opt.val() != '0') {
            var gstin = opt.data('tax-no') || '';
            var addr = opt.data('address') || '';
            var city = opt.data('city') || '';
            var state = opt.data('state') || '';
            var postal = opt.data('postal') || '';
            var credit = opt.data('credit-days') || 0;

            var fullAddr = [addr, city, state, postal].filter(Boolean).join(', ');
            if (!fullAddr && !gstin) {
                fullAddr = opt.text();
            }

            var invalid = opt.data('gstin-invalid') == 1;
            $('#party-gst-badge').text(gstin ? gstin + (invalid ? ' · invalid GSTIN: billed as unregistered, no GST. Fix it in the customer.' : '') : 'No GSTIN recorded')
                .toggleClass('u-c-danger', invalid);
            $('#party-credit-badge').text('Credit: ' + credit + ' days');
            $('#party-address-text').text(fullAddr || 'Address not registered');
            $('#party-info-card').slideDown(150);
            $('#header-credit-days').attr('placeholder', credit);
        } else {
            $('#party-gst-badge').text('—');
            $('#party-address-text').text('Select a party to see GSTIN and address');
            $('#party-credit-badge').text('Credit: — days');
            $('#header-credit-days').attr('placeholder', '—');
        }
    }
    $('#customer_id').on('change', updatePartyCard);

    // --- Terms: credit days for this bill. Blank posts nothing, so the server uses the customer's standard days. ---
    function setCreditDays(value) {
        $('#header-credit-days, #hidden-credit-days, #drawer-credit-days').val(value);
    }
    $('#header-credit-days').on('input change', function () {
        $('#hidden-credit-days, #drawer-credit-days').val(this.value);
    });
    $('#drawer-credit-days').on('input change', function () {
        $('#header-credit-days').val(this.value);
    });
    function syncTerms() {
        var method = $('#input-paying-method').val() || 'Credit', cash = method !== 'Credit';
        $('#terms-credit').prop('hidden', cash);
        $('#terms-cash').prop('hidden', !cash).find('strong').text(method);
        $('#header-credit-days').prop('disabled', cash);
        if (cash) {
            if (!$('#header-credit-days').is('[data-credit-before-cash]')) $('#header-credit-days').attr('data-credit-before-cash', $('#header-credit-days').val());
            $('#hidden-credit-days, #drawer-credit-days').val(0);
        } else if ($('#header-credit-days').is('[data-credit-before-cash]')) {
            setCreditDays($('#header-credit-days').attr('data-credit-before-cash'));
            $('#header-credit-days').removeAttr('data-credit-before-cash');
        }
    }
    // The drawer's own handler copies its method into the form first, so read it on the next tick.
    $('#drawer-paying-method').on('change', function () { setTimeout(syncTerms); });
    $(document).on('command-center-reset', function () { $('#header-credit-days').removeAttr('data-credit-before-cash'); setCreditDays(''); setTimeout(syncTerms); });
    $(document).on('command-center-loaded', function () { setTimeout(function () { $('#header-credit-days').val($('#hidden-credit-days').val()); syncTerms(); }); });
    // A user pick starts the bill from the customer's standard credit days; a restored bill or draft keeps its own.
    // bootstrap-select passes the clicked index only for a user pick; programmatic .val().trigger('change') passes none.
    $('#customer_id').on('changed.bs.select', function (event, clickedIndex) {
        if (typeof clickedIndex !== 'number' || !$(this).val()) return;
        $('#header-credit-days').removeAttr('data-credit-before-cash');
        setCreditDays($('#customer_id option:selected').data('credit-days') || 0);
        syncTerms();
    });
    // No party is preselected: drop the browser's implicit first-option pick so the strip matches the "Select Customer" title.
    if (!$('#customer_id option[selected]').length) $('#customer_id').prop('selectedIndex', -1);
    updatePartyCard();

    // --- Workspace Mode Switching (Split View vs Full Width Register) ---
    function switchWorkspaceMode(mode) {
        if (mode === 'register') {
            $('#comm-split-grid').hide();
            $('#fullwidth-register-view').show();
            $('#fullscreen-icon').text('⇄');
            $('#fullscreen-tooltip').text('Split View');
            $('#nav-mode-icon').text('⇄');
            $('#nav-mode-text').text('Split View');
            $('#btn-navbar-workspace-toggle').addClass('btn-mode-split').attr('title', 'Switch to Split View (Voucher Entry + Bill List)');
            if ($.fn.DataTable.isDataTable('#sale-table')) {
                $('#sale-table').DataTable().columns.adjust().draw(false);
            } else {
                initSaleDataTable();
            }
        } else {
            $('#fullwidth-register-view').hide();
            $('#comm-split-grid').show();
            $('#fullscreen-icon').text('⛶');
            $('#fullscreen-tooltip').text('Full Width');
            $('#nav-mode-icon').text('⛶');
            $('#nav-mode-text').text('Full Width');
            $('#btn-navbar-workspace-toggle').removeClass('btn-mode-split').attr('title', 'Switch to Full Width Register');
        }
    }

    $('#btn-panel-fullscreen, #btn-navbar-workspace-toggle').on('click', function(e) {
        e.preventDefault();
        var current = $('#fullwidth-register-view').is(':visible') ? 'register' : 'voucher';
        switchWorkspaceMode(current === 'register' ? 'voucher' : 'register');
    });

    $('#btn-switch-voucher-mode').on('click', function(e) {
        e.preventDefault();
        switchWorkspaceMode('voucher');
    });

    $('#btn-fullwidth-new').on('click', function(e) {
        e.preventDefault();
        resetFormToNew();
        switchWorkspaceMode('voucher');
    });

    $('#btn-top-new').on('click', function(e) {
        if ($('#fullwidth-register-view').is(':visible')) {
            e.preventDefault();
            resetFormToNew();
            switchWorkspaceMode('voucher');
        }
    });

    // Date range picker for full width register
    if ($.fn.daterangepicker) {
        $('.daterangepicker-field').daterangepicker({
            callback: function(startDate, endDate, period) {
                var starting_date = startDate.format('YYYY-MM-DD');
                var ending_date = endDate.format('YYYY-MM-DD');
                var title = starting_date + ' To ' + ending_date;
                $(this).val(title);
                $('#fullwidth-register-view input[name="starting_date"]').val(starting_date);
                $('#fullwidth-register-view input[name="ending_date"]').val(ending_date);
                if ($.fn.DataTable.isDataTable('#sale-table')) {
                    $('#sale-table').DataTable().draw();
                }
            }
        });
    }

    function initSaleDataTable() {
        if ($.fn.DataTable.isDataTable('#sale-table')) return;

        var all_permission = @json($all_permission ?? []);
        var show_products_details = {{ $general_setting->show_products_details_in_sales_table ?? 0 }};
        var labReceiptEnabled = @json($labReceiptEnabled);
        var shippingLabelsEnabled = @json($shippingLabelsEnabled);
        var bulkPrintEnabled = @json($bulkPrintEnabled);
        var labNoLabel = @json($labNoLabel);
        var decimal_places = {{ $general_setting->decimal ?? 2 }};
        var saleSelectionOrder = [];

        $(document).off('change.zoloBulkSel').on('change.zoloBulkSel', '#sale-table tbody input.dt-checkboxes, #sale-table tbody input[type="checkbox"]', function() {
            var $chk = $(this);
            var $row = $chk.closest('tr');
            var sid = parseInt($chk.val() || $chk.attr('data-sale-id') || $row.attr('data-sale-id') || $row.attr('data-id'), 10);
            if (sid > 0) {
                if ($chk.is(':checked')) {
                    if (saleSelectionOrder.indexOf(sid) === -1) saleSelectionOrder.push(sid);
                } else {
                    var idx = saleSelectionOrder.indexOf(sid);
                    if (idx !== -1) saleSelectionOrder.splice(idx, 1);
                }
            }
        });

        function getSelectedRegisterSalesData() {
            var checkedMap = {};
            var customerMap = {};
            $('#sale-table tbody input.dt-checkboxes:checked, #sale-table tbody input[type="checkbox"]:checked').each(function() {
                var $chk = $(this);
                var $row = $chk.closest('tr');
                var sid = parseInt($chk.val() || $chk.attr('data-sale-id') || $row.attr('data-sale-id') || $row.attr('data-id'), 10);
                if (sid > 0) {
                    checkedMap[sid] = true;
                    var cust = ($row.attr('data-customer-name') || '').trim();
                    if (cust) customerMap[sid] = cust;
                }
            });
            var ids = [];
            var customers = [];
            function pushId(sid) {
                if (checkedMap[sid] && ids.indexOf(sid) === -1) {
                    ids.push(sid);
                    var cust = customerMap[sid];
                    if (cust && customers.indexOf(cust) === -1) customers.push(cust);
                }
            }
            $.each(saleSelectionOrder, function(_i, sid) { pushId(sid); });
            $('#sale-table tbody input.dt-checkboxes:checked, #sale-table tbody input[type="checkbox"]:checked').each(function() {
                var $chk = $(this);
                var $row = $chk.closest('tr');
                var sid = parseInt($chk.val() || $chk.attr('data-sale-id') || $row.attr('data-sale-id') || $row.attr('data-id'), 10);
                if (sid > 0) pushId(sid);
            });
            return { ids: ids, customers: customers };
        }

        var columns = [
            {"data": "key"},
            {"data": "options"},
            {"data": "date"},
            {"data": "reference_no"}
        ];
        if (labReceiptEnabled) {
            columns.push({"data": "lab_no", "orderable": true, "defaultContent": ""});
        }
        columns.push({"data": "created_by"});
        columns.push({"data": "customer"});
        columns.push({"data": "warehouse_name"});
        if (show_products_details == 1) {
            columns.push({"data": "products"});
            columns.push({"data": "qty"});
        }
        columns.push({"data": "sale_status"});
        columns.push({"data": "payment_status"});
        columns.push({"data": "payment_method"});
        columns.push({"data": "currency"});
        columns.push({"data": "delivery_status"});
        columns.push({"data": "grand_total"});
        columns.push({"data": "returned_amount"});
        columns.push({"data": "paid_amount"});
        columns.push({"data": "due"});
        var textileColumns = @json(!empty($isTextileProfile) || (($documentContextProfile['profile'] ?? '') === 'textile'));
        columns.push({"data": "bale_no", "visible": textileColumns, "orderable": false, "defaultContent": ""});
        columns.push({"data": "transport_name", "visible": textileColumns, "orderable": false, "defaultContent": ""});

        var field_name = @json($field_name ?? []);
        for (var i = 0; i < field_name.length; i++) {
            columns.push({"data": field_name[i]});
        }

        var buttons = [
            {
                extend: 'pdf',
                text: '<i title="export to pdf" class="fa fa-file-pdf-o"></i>',
                exportOptions: { columns: ':visible:Not(.not-exported)', rows: ':visible' },
                action: function(e, dt, button, config) {
                    datatable_sum(dt, true);
                    $.fn.dataTable.ext.buttons.pdfHtml5.action.call(this, e, dt, button, config);
                    datatable_sum(dt, false);
                },
                footer: true
            },
            {
                extend: 'excel',
                text: '<i title="export to excel" class="fa fa-file-excel-o"></i>',
                exportOptions: { columns: ':visible:Not(.not-exported)', rows: ':visible' },
                action: function(e, dt, button, config) {
                    datatable_sum(dt, true);
                    $.fn.dataTable.ext.buttons.excelHtml5.action.call(this, e, dt, button, config);
                    datatable_sum(dt, false);
                },
                footer: true
            },
            {
                extend: 'csv',
                text: '<i title="export to csv" class="fa fa-file-text-o"></i>',
                exportOptions: { columns: ':visible:Not(.not-exported)', rows: ':visible' },
                action: function(e, dt, button, config) {
                    datatable_sum(dt, true);
                    $.fn.dataTable.ext.buttons.csvHtml5.action.call(this, e, dt, button, config);
                    datatable_sum(dt, false);
                },
                footer: true
            },
            {
                extend: 'print',
                text: '<i title="print" class="fa fa-print"></i>',
                exportOptions: { columns: ':visible:Not(.not-exported)', rows: ':visible' },
                action: function(e, dt, button, config) {
                    datatable_sum(dt, true);
                    $.fn.dataTable.ext.buttons.print.action.call(this, e, dt, button, config);
                    datatable_sum(dt, false);
                },
                footer: true
            },
            {
                extend: 'colvis',
                text: '<i title="column visibility" class="fa fa-eye"></i>',
                columns: ':gt(0)'
            }
        ];

        if (bulkPrintEnabled) {
            buttons.push({
                text: '<i class="dripicons-print"></i> Bulk Invoices',
                className: 'buttons-bulk-print',
                action: function () {
                    var data = getSelectedRegisterSalesData();
                    if (!data.ids.length) { alert('Please select at least one bill using the checkboxes.'); return; }
                    window.open(@json(route('sale.bulk_invoices')) + '?sale_ids=' + encodeURIComponent(data.ids.join(',')), '_blank');
                }
            });
            if (labReceiptEnabled) {
                buttons.push({
                    text: '<i class="dripicons-article"></i> Bulk Lab Receipts',
                    className: 'buttons-bulk-print',
                    action: function () {
                        var data = getSelectedRegisterSalesData();
                        if (!data.ids.length) { alert('Please select at least one bill using the checkboxes.'); return; }
                        window.open(@json(route('sale.bulk_lab_receipts')) + '?sale_ids=' + encodeURIComponent(data.ids.join(',')), '_blank');
                    }
                });
            }
            if (shippingLabelsEnabled) {
                buttons.push({
                    text: '<i class="dripicons-box"></i> Bulk Labels',
                    className: 'buttons-bulk-print',
                    action: function () {
                        var data = getSelectedRegisterSalesData();
                        if (!data.ids.length) { alert('Please select at least one bill using the checkboxes.'); return; }
                        window.open(@json(route('packingSlip.bulk')) + '?sale_ids=' + encodeURIComponent(data.ids.join(',')), '_blank');
                    }
                });
                buttons.push({
                    text: '<i class="dripicons-stack"></i> Multi-Order Slip',
                    className: 'buttons-bulk-print',
                    action: function () {
                        var data = getSelectedRegisterSalesData();
                        if (!data.ids.length) { alert('Please select at least one bill using the checkboxes.'); return; }
                        if (data.customers.length > 1) {
                            alert('All selected orders must belong to the same customer for a combined multi-order slip!\n\nSelected:\n- ' + data.customers.join('\n- '));
                            return;
                        }
                        window.open(@json(route('packingSlip.combined')) + '?sale_ids=' + encodeURIComponent(data.ids.join(',')), '_blank');
                    }
                });
            }
        }

        var saleTable = $('#sale-table').DataTable({
            processing: true,
            serverSide: true,
            ajax: {
                url: "{{ url('sales/sale-data') }}",
                type: "POST",
                data: function (d) {
                    d._token = '{{ csrf_token() }}';
                    d.all_permission = all_permission;
                    d.starting_date = $('#fullwidth-register-view input[name=starting_date]').val();
                    d.ending_date = $('#fullwidth-register-view input[name=ending_date]').val();
                    d.warehouse_id = $('#fullwidth-register-view #warehouse_id').val();
                    d.sale_status = $('#fullwidth-register-view #sale-status').val();
                    d.payment_status = $('#fullwidth-register-view #payment-status').val();
                }
            },
            createdRow: function(row, data, dataIndex) {
                $(row).addClass('sale-link').attr('data-sale', data['sale']).attr('data-sale-id', data['id']).attr('data-id', data['id']).attr('data-customer-name', data['customer_name'] || '');
                $(row).find('input.dt-checkboxes').val(data['id']).attr('data-sale-id', data['id']);
            },
            columns: columns,
            columnDefs: [
                {
                    orderable: false,
                    targets: [0, 1]
                },
                {
                    targets: [0],
                    render: function(data, type, row) {
                        if (type === 'display') {
                            var sid = (row && row.id) ? row.id : data;
                            return '<div class="checkbox"><input type="checkbox" class="dt-checkboxes" value="' + sid + '" data-sale-id="' + sid + '"><label></label></div>';
                        }
                        return data;
                    },
                    checkboxes: {
                        selectRow: true,
                        selectAllRender: '<div class="checkbox"><input type="checkbox" class="dt-checkboxes"><label></label></div>'
                    }
                }
            ],
            select: { style: 'multi', selector: 'td:first-child' },
            order: [['2', 'desc']],
            dom: '<"row align-items-center mb-2"<"col-sm-6 d-flex align-items-center gap-2"lB><"col-sm-6 text-right"f>>rtip',
            buttons: buttons,
            drawCallback: function () {
                var api = this.api();
                datatable_sum(api, false);
            }
        });

        function datatable_sum(dt_selector, is_calling_first) {
            var baseCol = (show_products_details == 1 ? 14 : 12) + (labReceiptEnabled ? 1 : 0);
            for (var c = baseCol; c <= baseCol + 3; c++) {
                if ($(dt_selector.column(c).footer()).length) {
                    var total = dt_selector.column(c, {page: 'current'}).data().sum();
                    $(dt_selector.column(c).footer()).html(parseFloat(total || 0).toFixed(decimal_places));
                }
            }
        }

        $('#fullwidth-register-view #warehouse_id, #fullwidth-register-view #sale-status, #fullwidth-register-view #payment-status').on('change', function() {
            saleTable.draw();
        });

        $('#btn-quick-refresh').on('click', function() {
            saleTable.draw();
        });

    }

    // --- Global Row Action Listeners for Full View Register (Single View Setup: View, Edit, Duplicate) ---
    // Resolve register actions against the button that opened the menu, even after paging.
    $('#send-sms').on('show.bs.modal', function(event) {
        const source = event.relatedTarget;
        if (!source?.matches('#sale-table .send-sms')) return;
        this.querySelector('form').reset();
        for (const key of ['customer_id','reference_no','sale_status','payment_status']) {
            this.querySelector('[name="'+key+'"]').value = source.getAttribute('data-'+key) || '';
        }
    });

    $(document).on('click', '#sale-table .get-payment, #sale-table .add-delivery', function() {
        const payments = this.classList.contains('get-payment');
        const id = this.dataset.id;
        if (!/^\d+$/.test(id) || this.disabled) return;
        const modal = $(payments ? '#view-payment' : '#add-delivery');
        const url = payments ? @json(url('sales/getpayment')) : @json(url('delivery/create'));
        const button = this;
        button.disabled = true;
        const message = $('<p role="status" class="p-2"></p>').text('Loading…');
        modal.find('.modal-body').prepend(message);
        const content = modal.find(payments ? '.payment-list' : 'form').hide();
        modal.modal('show');
        const request = $.getJSON(url+'/'+id);
        modal.one('hidden.bs.modal', function(){
            request.abort();
            message.remove();
        });
        request.always(()=>{button.disabled=false;}).fail((xhr,reason)=>{
            if(reason!=='abort') message.text('Unable to load this invoice. Close and retry.');
        }).done(data=>{
            if (!Array.isArray(data)) {
                message.text('Unable to load this invoice.');
                return;
            }
            if (payments) {
                const body = content.find('tbody').empty();
                if (!data[0]?.length) {
                    message.text('No payments recorded for this invoice.');
                    return;
                }
                data[0].forEach((date,i)=>{
                    const row = $('<tr>').appendTo(body);
                    for (const column of [0,1,10,2,3,15]) $('<td>').text(data[column]?.[i] ?? '—').appendTo(row);
                });
            } else {
                content[0].reset();
                content.find('#dr').text(data[0]);
                content.find('#sr').text(data[1]);
                content.find('#customer').text(data[5]);
                const values = {sale_id:id,reference_no:data[0],status:data[2]||1,delivered_by:data[3],
                    recieved_by:data[4],address:data[6],note:data[7],courier_id:data[8]};
                for(const [name,value] of Object.entries(values)) content.find('[name="'+name+'"]').val(value ?? '');
                content.find('.selectpicker').selectpicker('refresh');
            }
            message.remove();
            content.show();
        });
    });

    $(document).on('click', '#sale-table .btn-table-edit, #sale-table a[href*="/edit"]', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        if (!id) {
            var href = $(this).attr('href') || '';
            var match = href.match(/sales\/(\d+)\/edit/);
            if (match && match[1]) id = match[1];
        }
        if (!id) {
            var tr = $(this).closest('tr');
            var rowData = $('#sale-table').DataTable().row(tr).data();
            id = rowData ? rowData.id : null;
        }
        if (id) {
            switchWorkspaceMode('voucher');
            loadSaleToForm(id, 'edit');
        }
    });

    $(document).on('click', '#sale-table .btn-table-duplicate, #sale-table a[href*="/duplicate"]', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        if (!id) {
            var href = $(this).attr('href') || '';
            var match = href.match(/sales\/duplicate\/(\d+)/);
            if (match && match[1]) id = match[1];
        }
        if (!id) {
            var tr = $(this).closest('tr');
            var rowData = $('#sale-table').DataTable().row(tr).data();
            id = rowData ? rowData.id : null;
        }
        if (id) {
            switchWorkspaceMode('voucher');
            loadSaleToForm(id, 'duplicate');
        }
    });

    // --- Universal Document Reversal Modal Handlers (Sales) ---
    var activeDeleteDocId = null;
    var activeDeleteDocRef = '';

    $(document).on('click', '.btn-open-delete-modal, .btn-side-delete-options', function(e) {
        e.preventDefault();
        e.stopPropagation();
        activeDeleteDocId = $(this).data('id');
        activeDeleteDocRef = $(this).data('ref') || ('#' + activeDeleteDocId);
        var isReversed = $(this).data('reversed') == 1;
        var paidAmount = parseFloat($(this).data('paid')) || 0;
        var docDate = $(this).data('doc-date') || '';
        var hasEinvoice = $(this).data('einvoice') == 1;
        var reversedAt = $(this).data('reversed-at') || '';
        var reversalReason = $(this).data('reversal-reason') || '';

        $('#del-modal-ref').text(activeDeleteDocRef);
        $('#del-hist-ref').text(activeDeleteDocRef);
        $('#del-reversal-reason').val('');
        $('#reversal-requirements-preview').hide();

        var today = new Date().toISOString().split('T')[0];
        $('#del-reversal-date').val(today);
        if (docDate) {
            $('#del-reversal-date').attr('min', docDate);
        }

        if (isReversed) {
            $('#reversal-modal-title').html('<i class="dripicons-history text-secondary mr-2"></i> Reversal History');
            $('#del-hist-date').text(reversedAt || 'Recorded in system');
            $('#del-hist-reason').text(reversalReason || 'No reason specified in record');
            $('#reversal-active-view').hide();
            $('#reversal-history-view').show();
        } else {
            $('#reversal-modal-title').html('<i class="dripicons-return text-danger mr-2"></i> Reverse Sales Invoice');
            if (hasEinvoice) {
                $('#reversal-einvoice-notice').show();
            } else {
                $('#reversal-einvoice-notice').hide();
            }
            if (paidAmount > 0) {
                $('#reversal-paid-amount').text('₹ ' + paidAmount.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                $('#reversal-payment-notice').show();
            } else {
                $('#reversal-payment-notice').hide();
            }
            $('#reversal-history-view').hide();
            $('#reversal-active-view').show();
            setTimeout(function() { $('#del-reversal-reason').focus(); }, 250);
        }

        $('#document-delete-modal').modal('show');
    });

    $('#btn-reversal-clear').on('click', function() {
        $('#del-reversal-reason').val('').focus();
        var today = new Date().toISOString().split('T')[0];
        $('#del-reversal-date').val(today);
        $('#reversal-requirements-preview').slideUp(150);
    });

    $('#btn-preview-requirements').on('click', function() {
        $('#reversal-requirements-preview').slideToggle(200);
    });

    $('#btn-confirm-reversal').on('click', function() {
        var reason = $('#del-reversal-reason').val().trim();
        var bDate = $('#del-reversal-date').val();
        if (!reason || reason.length < 3) {
            alert('Please provide a reason of at least 3 characters for the reversal.');
            $('#del-reversal-reason').focus();
            return;
        }

        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin mr-1"></i> Reversing…');
        $.ajax({
            url: '{{ url("commercial/sale") }}/' + activeDeleteDocId + '/reverse',
            type: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                business_date: bDate,
                reason: reason
            },
            dataType: 'json',
            success: function(res) {
                $('#document-delete-modal').modal('hide');
                if (window.toastr) toastr.success('Sale invoice reversed successfully.');
                else alert('Sale invoice reversed successfully.');
                location.reload();
            },
            error: function(xhr) {
                $btn.prop('disabled', false).html('<i class="dripicons-return mr-1"></i> Confirm Reversal');
                alert(xhr.responseJSON?.message || 'Reversal failed. Check dates and permissions.');
            }
        });
    });

    // --- Auto-retract all dropdowns when clicking anywhere outside ---
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.bootstrap-select, .dropdown, .ui-autocomplete, #lims_productcodeSearch, .row-item-name').length) {
            $('.bootstrap-select.open, .bootstrap-select.show, .dropdown.show').removeClass('open show');
            $('.bootstrap-select .dropdown-menu.show, .dropdown-menu.show').removeClass('show');
            if ($productSearch.data('ui-autocomplete')) {
                $productSearch.autocomplete('close');
            }
            $('.row-item-name').each(function() {
                if ($(this).data('ui-autocomplete')) {
                    $(this).autocomplete('close');
                }
            });
        }
    });

    // Initialize row autocompletes for any pre-existing rows
    $('#order-table-body tr.order-item-row .row-item-name').each(function() {
        initRowItemAutocomplete($(this));
    });

    $(document).on('show.bs.dropdown show.bs.select', function(e) {
        $('.bootstrap-select.show, .dropdown.show').not($(e.target).closest('.bootstrap-select, .dropdown')).removeClass('show open').find('.dropdown-menu.show').removeClass('show');
    });

    var currentLoadedSaleId = null;

    // --- Load Sale To Form: Unified Single View Setup (View, Edit, Duplicate) ---
    window.loadSaleToForm = function(id, mode) {
        mode = mode || 'edit';
        currentLoadedSaleId = id;

        if ($('#fullwidth-register-view').is(':visible')) {
            switchWorkspaceMode('voucher');
        }

        $('#comm-split-grid').removeClass('panel-fullwidth');
        $('#fullscreen-icon').text('⛶');
        $('#fullscreen-tooltip').text('Full Width');

        $('#comm-progress-bar').addClass('active');
        $.ajax({
            type: 'GET',
            url: '{{ url("sales") }}/' + id + '/json',
            dataType: 'json',
            success: function(res) {
                $('#comm-progress-bar').removeClass('active').addClass('done');
                setTimeout(() => $('#comm-progress-bar').removeClass('done'), 300);

                if (!res || !res.sale) {
                    alert('Could not load sale details.');
                    return;
                }

                var s = res.sale;

                if (mode === 'view') {
                    // --- Single View Setup: View Mode (Read-Only Preview in Desk, No Dialog Box) ---
                    $('#entry-form-method').val('GET');
                    $('#edit-sale-id').val(s.id);
                    $('#sale-entry-form').attr('action', 'javascript:void(0)');

                    $('#doc-breadcrumb-mode').text('View: ' + (s.reference_no || '#' + s.id))
                        .removeClass('badge-primary badge-success').addClass('badge-info');
                    $('#doc-title-text').text('View Sales Bill: ' + (s.reference_no || '#' + s.id));
                    $('#doc-sub-text').text('Viewing sale record (Single View Mode)');

                    $('#comm-entry-workspace').addClass('is-view-mode');
                    $('.standard-mode-actions').hide();
                    $('.view-mode-actions').show();
                } else if (mode === 'duplicate') {
                    // --- Single View Setup: Duplicate Mode (Clone into New Bill) ---
                    $('#entry-form-method').val('POST');
                    $('#edit-sale-id').val('');
                    $('#sale-entry-form').attr('action', '{{ route("sales.store") }}');

                    $('#doc-breadcrumb-mode').text('New (Duplicate)')
                        .removeClass('badge-success badge-info').addClass('badge-primary');
                    $('#doc-title-text').text('New Sales Bill (Copy of ' + (s.reference_no || '#' + s.id) + ')');
                    $('#doc-sub-text').text('Duplicate sale • Review and save as new bill');

                    $('#comm-entry-workspace').removeClass('is-view-mode');
                    $('.view-mode-actions').hide();
                    $('.standard-mode-actions').show();
                } else {
                    // --- Single View Setup: Edit Mode (Update Saved Record) ---
                    $('#entry-form-method').val('PUT');
                    $('#edit-sale-id').val(s.id);
                    $('#sale-entry-form').attr('action', '{{ url("sales") }}/' + s.id);

                    $('#doc-breadcrumb-mode').text('Edit: ' + (s.reference_no || '#' + s.id))
                        .removeClass('badge-primary badge-info').addClass('badge-success');
                    $('#doc-title-text').text('Edit Sales Bill: ' + (s.reference_no || '#' + s.id));
                    $('#doc-sub-text').text('Editing saved sale record');

                    $('#comm-entry-workspace').removeClass('is-view-mode');
                    $('.view-mode-actions').hide();
                    $('.standard-mode-actions').show();
                }

                // Populate Header Inputs
                if (mode === 'duplicate') {
                    $('#reference_no').val('');
                    $('#customer_po_no').val(s.customer_po_no ? s.customer_po_no + ' (Copy)' : '');
                    var today = '{{ date("Y-m-d") }}';
                    $('#bill_date').val(today);
                    $('#entry_date').val(today);
                } else {
                    $('#reference_no').val(s.reference_no || '');
                    $('#customer_po_no').val(s.customer_po_no || '');
                    if (res.business_date || s.created_at) {
                        $('#bill_date').val(res.business_date || s.created_at.slice(0, 10));
                        $('#entry_date').val(res.business_date || s.created_at.slice(0, 10));
                    }
                }
                
                if (s.lot_number) {
                    $('#lot_number').val(s.lot_number);
                    if (s.lot_number !== s.customer_po_no && s.lot_number !== s.reference_no) {
                        lotOverridden = true;
                        $('#sale-lot-mode').text('Custom').removeClass('badge-light text-primary border').addClass('badge-warning text-dark border');
                    } else {
                        lotOverridden = false;
                        $('#sale-lot-mode').text('Auto').removeClass('badge-warning text-dark').addClass('badge-light text-primary border');
                    }
                } else {
                    $('#lot_number').val('');
                    lotOverridden = false;
                    $('#sale-lot-mode').text('Auto').removeClass('badge-warning text-dark').addClass('badge-light text-primary border');
                }
                
                $('#customer_id').val(s.customer_id).trigger('change');
                $('.selectpicker').selectpicker('refresh');
                if (s.warehouse_id) $('#form_warehouse_id').val(s.warehouse_id);
                if (s.biller_id) $('#form_biller_id').val(s.biller_id);
                if (s.sale_type_id) {
                    $('#sale_type_id').val(s.sale_type_id);
                } else {
                    $('#sale_type_id').val('0');
                }

                // Highlight active card in side list
                $('.side-bill-card').removeClass('active-editing active-viewing');
                if (mode === 'view') {
                    $('.side-bill-card[data-bill-id="' + id + '"]').addClass('active-viewing');
                } else {
                    $('.side-bill-card[data-bill-id="' + id + '"]').addClass('active-editing');
                }

                // Populate Items
                $('#order-table-body .order-item-row, #order-table-body .empty-placeholder-row').remove();
                rowCounter = 0;
                if (res.items && res.items.length) {
                    res.items.forEach(function(item) {
                        addProductRow({
                            ...item, preserve_line: true,
                            product_id: item.product_id,
                            product_name: item.product_name,
                            product_code: item.product_code,
                            price: parseFloat(item.net_unit_price) || 0,
                            tax_rate: parseFloat(item.tax_rate) || 0,
                            unit: item.unit_code || 'Unit',
                            qty: parseFloat(item.qty) || 1
                        });
                    });
                } else {
                    reindexRows();
                }

                // Populate drawer / charges
                if (s.note) {
                    $('#drawer-note, #hidden-note').val(s.note);
                    $('#remarks-summary-preview').text('Remarks: ' + s.note.slice(0, 40) + (s.note.length > 40 ? '...' : ''));
                }
                if (s.shipping_cost) {
                    $('#drawer-shipping-cost, #hidden-shipping-cost').val(s.shipping_cost);
                }
                if (s.order_discount) {
                    $('#drawer-order-discount, #hidden-order-discount').val(s.order_discount);
                }
                $('#inline-end-user-name, #hidden-end-user-name').val(s.end_user_name || '');
                $('#inline-end-user-phone, #hidden-end-user-phone').val(s.end_user_phone || '');
                $('#inline-end-user-email, #hidden-end-user-email').val(s.end_user_email || '');
                $('#inline-end-user-address, #hidden-end-user-address').val(s.end_user_address || '');
                $('#inline-fitting-charge, #hidden-fitting-charge').val(s.fitting_charge || '');
                $('#inline-tinting-cost, #hidden-tinting-cost').val(s.tinting_cost || '');
                $('#inline-customer-order-no, #hidden-customer-order-no').val(s.customer_order_no || '');
                $('#inline-lab-no, #hidden-lab-no').val(s.lab_no || '');
                var attr = s.attributes_json;
                if (typeof attr === 'string') { try { attr = JSON.parse(attr); } catch(e){ attr = {}; } }
                if (attr) {
                    if (attr.bale_no) $('#drawer-bale-no, #hidden-bale-no').val(attr.bale_no);
                    if (attr.no_of_bales) $('#drawer-no-of-bales, #hidden-no-of-bales').val(attr.no_of_bales);
                    if (attr.bundle_count) $('#drawer-bundle-count, #hidden-bundle-count').val(attr.bundle_count);
                    if (attr.vehicle_number) $('#drawer-vehicle-number, #hidden-vehicle-number').val(attr.vehicle_number);
                    if (attr.lr_no) $('#drawer-lr-no, #hidden-lr-no').val(attr.lr_no);
                    if (attr.lr_date) $('#drawer-lr-date, #hidden-lr-date').val(attr.lr_date);
                    if (attr.transporter_name) $('#drawer-transporter-name, #hidden-transporter-name').val(attr.transporter_name);
                    if (attr.station_to) $('#drawer-station-to, #hidden-station-to').val(attr.station_to);
                    if (attr.order_no) $('#drawer-order-no, #hidden-order-no').val(attr.order_no);
                    if (attr.credit_days) setCreditDays(attr.credit_days);
                    if (attr.create_warranty_on_sale !== undefined) {
                        var cwVal = attr.create_warranty_on_sale ? '1' : '0';
                        $('#hidden-create-warranty').val(cwVal);
                        $('#seg-inline-warranty button').removeClass('active').filter('[data-warranty-issue="' + cwVal + '"]').addClass('active');
                    }
                    var specMap = attr.warranty_specs || attr.warranty_specs_json || null;
                    if (typeof specMap === 'string') { try { specMap = JSON.parse(specMap); } catch(e){ specMap = {}; } }
                    if (specMap && typeof specMap === 'object') {
                        $('.inline-warranty-spec-input').each(function() {
                            var k = $(this).data('spec-key');
                            $(this).val(k && specMap[k] !== undefined ? specMap[k] : '');
                        });
                        $('#hidden-warranty-specs-json').val(JSON.stringify(specMap));
                    }
                }

                recalcTableSummary();
                $(document).trigger("command-center-loaded", [res.sale, mode]);

                // Scroll smoothly to top of form
                $('#comm-entry-workspace').animate({ scrollTop: 0 }, 200);
            },
            error: function() {
                $('#comm-progress-bar').removeClass('active');
                alert('Failed to fetch sale details from server.');
            }
        });
    };

    // --- Reset Form to Blank New Sale ---
    window.resetFormToNew = function() {
        currentLoadedSaleId = null;
        $('#comm-split-grid').removeClass('panel-fullwidth');
        $('#fullscreen-icon').text('⛶');
        $('#fullscreen-tooltip').text('Full Width');

        $('#comm-entry-workspace').removeClass('is-view-mode');
        $('.view-mode-actions').hide();
        $('.standard-mode-actions').show();

        $('#entry-form-method').val('POST');
        $('#edit-sale-id').val('');
        $('#sale-entry-form').attr('action', '{{ route("sales.store") }}');

        $('#doc-breadcrumb-mode').text('New').removeClass('badge-success badge-info').addClass('badge-primary');
        $('#doc-title-text').text('New Sales Bill');
        $('#doc-sub-text').text('Sale • New bill');

        $('#reference_no').val('');
        $('#customer_po_no').val('');
        $('#lot_number').val('');
        lotOverridden = false;
        $('#sale-lot-mode').text('Auto').removeClass('badge-warning text-dark').addClass('badge-light text-primary border');
        $('#bill_date').val('{{ date("Y-m-d") }}');
        $('#entry_date').val('{{ date("Y-m-d") }}');
        $('#customer_id').val('').trigger('change');
        $('.selectpicker').selectpicker('refresh');
        $('#sale_type_id').val('0');

        $('.side-bill-card').removeClass('active-editing active-viewing');
        $('#inline-end-user-name, #hidden-end-user-name').val('');
        $('#inline-end-user-phone, #hidden-end-user-phone').val('');
        $('#inline-end-user-email, #hidden-end-user-email').val('');
        $('#inline-end-user-address, #hidden-end-user-address').val('');
        $('#inline-fitting-charge, #hidden-fitting-charge').val('');
        $('#inline-tinting-cost, #hidden-tinting-cost').val('');
        $('#inline-customer-order-no, #hidden-customer-order-no').val('');
        $('#inline-lab-no, #hidden-lab-no').val('');
        var defaultWarranty = window.warrantyDefaultAutoCreate ? '1' : '0';
        $('#hidden-create-warranty').val(defaultWarranty);
        $('#seg-inline-warranty button').removeClass('active').filter('[data-warranty-issue="' + defaultWarranty + '"]').addClass('active');
        $('.inline-warranty-spec-input').val('');
        $('#hidden-warranty-specs-json').val('{}');
        $('#order-table-body .order-item-row, #order-table-body .empty-placeholder-row').remove();
        $productSearch.val('');
        rowCounter = 0;
        reindexRows();
        syncTaxClassificationToRows();
        recalcTableSummary();
        $(document).trigger("command-center-reset");
        // Auto-seed Row #1 in table itself so user can add product directly in table
        addProductRow({
            product_id: 0,
            product_name: '',
            product_code: '',
            price: 0,
            cost: 0,
            tax_rate: 0,
            unit: 'Unit',
            qty: 1,
            is_manual: true
        });
    };

    // Actions triggering reset to new
    $('#btn-side-new, #btn-top-new, #btn-form-discard').on('click', function(e) {
        e.preventDefault();
        resetFormToNew();
    });

    // View Mode Interactive Transition Handlers
    $(document).on('click', '#btn-view-to-edit', function(e) {
        e.preventDefault();
        if (currentLoadedSaleId) {
            loadSaleToForm(currentLoadedSaleId, 'edit');
        }
    });

    $(document).on('click', '#btn-view-to-duplicate', function(e) {
        e.preventDefault();
        if (currentLoadedSaleId) {
            loadSaleToForm(currentLoadedSaleId, 'duplicate');
        }
    });

    $(document).on('click', '#btn-view-to-print', function(e) {
        e.preventDefault();
        if (currentLoadedSaleId) {
            window.open('{{ url("sales/gen_invoice") }}/' + currentLoadedSaleId, '_blank');
        }
    });

    $(document).on('click', '#btn-view-to-lab', function(e) {
        e.preventDefault();
        if (currentLoadedSaleId) {
            window.open('{{ url("sales/lab_receipt") }}/' + currentLoadedSaleId, '_blank');
        }
    });

    $(document).on('click', '#btn-view-to-packing', function(e) {
        e.preventDefault();
        if (currentLoadedSaleId) {
            window.open('{{ url("packing-slips/sale") }}/' + currentLoadedSaleId, '_blank');
        }
    });

    $(document).on('click', '#btn-view-to-address', function(e) {
        e.preventDefault();
        if (currentLoadedSaleId) {
            window.open('{{ url("sales/address-print") }}/' + currentLoadedSaleId, '_blank');
        }
    });

    $(document).on('click', '#btn-view-close', function(e) {
        e.preventDefault();
        resetFormToNew();
    });

    // Side bill list card actions: View, Edit, Duplicate in Single View Setup
    $(document).on('click', '.side-bill-card', function(e) {
        if ($(this).data('reversed')) return;
        if ($(e.target).closest('a, button').length) return;
        var id = $(this).data('bill-id');
        if (id) loadSaleToForm(id, 'view');
    });

    $(document).on('click', '.btn-side-view', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        if (id) loadSaleToForm(id, 'view');
    });

    $(document).on('click', '.btn-side-load-edit', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        if (id) loadSaleToForm(id, 'edit');
    });

    $(document).on('click', '.btn-side-copy', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        if (id) loadSaleToForm(id, 'duplicate');
    });

    // --- Inline Warranty & End-User Synchronization ---
    function syncInlineWarrantyToHidden() {
        $('#hidden-end-user-name').val($('#inline-end-user-name').val() || '');
        $('#hidden-end-user-phone').val($('#inline-end-user-phone').val() || '');
        $('#hidden-end-user-email').val($('#inline-end-user-email').val() || '');
        $('#hidden-end-user-address').val($('#inline-end-user-address').val() || '');
        $('#hidden-customer-order-no').val($('#inline-customer-order-no').val() || '');
        $('#hidden-lab-no').val($('#inline-lab-no').val() || '');
        $('#hidden-fitting-charge').val($('#inline-fitting-charge').val() || '');
        $('#hidden-tinting-cost').val($('#inline-tinting-cost').val() || '');
        if ($('#seg-inline-warranty').length) {
            var activeIssue = $('#seg-inline-warranty button.active').data('warranty-issue');
            $('#hidden-create-warranty').val(activeIssue !== undefined ? String(activeIssue) : (window.warrantyDefaultAutoCreate ? '1' : '0'));
        }
        var specObj = {};
        $('.inline-warranty-spec-input').each(function() {
            var k = $(this).data('spec-key');
            var v = ($(this).val() || '').trim();
            if (k && v !== '') specObj[k] = v;
        });
        $('#hidden-warranty-specs-json').val(JSON.stringify(specObj));
    }

    function syncHiddenWarrantyToInline() {
        $('#inline-end-user-name').val($('#hidden-end-user-name').val() || '');
        $('#inline-end-user-phone').val($('#hidden-end-user-phone').val() || '');
        $('#inline-end-user-email').val($('#hidden-end-user-email').val() || '');
        $('#inline-end-user-address').val($('#hidden-end-user-address').val() || '');
        $('#inline-customer-order-no').val($('#hidden-customer-order-no').val() || '');
        $('#inline-lab-no').val($('#hidden-lab-no').val() || '');
        $('#inline-fitting-charge').val($('#hidden-fitting-charge').val() || '');
        $('#inline-tinting-cost').val($('#hidden-tinting-cost').val() || '');
        if ($('#seg-inline-warranty').length) {
            var cw = $('#hidden-create-warranty').val() === '1' ? '1' : '0';
            $('#seg-inline-warranty button').removeClass('active').filter('[data-warranty-issue="' + cw + '"]').addClass('active');
        }
        try {
            var specs = JSON.parse($('#hidden-warranty-specs-json').val() || '{}');
            $('.inline-warranty-spec-input').each(function() {
                var k = $(this).data('spec-key');
                $(this).val(k && specs && specs[k] !== undefined ? specs[k] : '');
            });
        } catch (e) {}
    }

    $(document).on('input change', '.inline-warranty-input, .inline-warranty-spec-input', syncInlineWarrantyToHidden);
    $(document).on('click', '#seg-inline-warranty button', function() {
        $('#seg-inline-warranty button').removeClass('active');
        $(this).addClass('active');
        syncInlineWarrantyToHidden();
    });
    $(document).on('command-center-loaded', function() {
        setTimeout(syncHiddenWarrantyToInline, 0);
    });

    $('#btn-inline-auto-lab').on('click keydown', function(e) {
        if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
        e.preventDefault();
        $.get('{{ url("sales/next-lab-no") }}', function(res) {
            if (res && res.lab_no) {
                $('#inline-lab-no, #hidden-lab-no').val(res.lab_no).trigger('change');
            }
        });
    });

    // --- Slideover Drawer Handlers ---
    $('#btn-open-details').on('click', function() {
        $('#charges-drawer').modal('show');
    });

    $('#btn-save-drawer-details').on('click', function() {
        $('#hidden-bale-no').val($('#drawer-bale-no').val() || '');
        $('#hidden-no-of-bales').val($('#drawer-no-of-bales').val() || '');
        $('#hidden-bundle-count').val($('#drawer-bundle-count').val() || '');
        $('#hidden-vehicle-number').val($('#drawer-vehicle-number').val() || '');
        $('#hidden-lr-no').val($('#drawer-lr-no').val() || '');
        $('#hidden-lr-date').val($('#drawer-lr-date').val() || '');
        $('#hidden-transporter-name').val($('#drawer-transporter-name').val() || '');
        $('#hidden-station-to').val($('#drawer-station-to').val() || '');
        $('#hidden-order-no').val($('#drawer-order-no').val() || '');
        $('#hidden-credit-days').val($('#drawer-credit-days').val() || '');
        $('#hidden-cd-percent').val($('#drawer-cd-percent').val() || '');
        $('#hidden-cd-days').val($('#drawer-cd-days').val() || '');
        $('#hidden-supply-type').val($('#drawer-supply-type').val() || '');
        $('#hidden-note').val($('#drawer-note').val() || '');
        $('#hidden-account-id').val($('#drawer-account-id').val() || '');
        $('#input-paying-method').val($('#drawer-paying-method').val() || 'Credit');
        $('#hidden-paid-amount').val($('#drawer-paid-amount').val() || 0);
        syncInlineWarrantyToHidden();
    });

    // Pill Segmented Mode Toggle (Cash/Credit)
    $('.pill-segmented-compact button[data-mode]').on('click', function() {
        $('.pill-segmented-compact button[data-mode]').removeClass('active');
        $(this).addClass('active');
        var mode = $(this).data('mode');
        $('#input-paying-method, #drawer-paying-method').val(mode);
        $('#drawer-paying-method').selectpicker('refresh');
        syncTerms();
    });


    // --- Side Panel Filtering Functions ---
    function filterSideBills() {
        var query = $('#side-search-input').val().toLowerCase().trim();
        var seriesQuery = $('#side-filter-series').val().toLowerCase().trim();
        var activeTab = $('.side-filter-tabs .side-tab.active').data('filter') || 'all';
        var dateVal = $('#side-filter-date-val').val();
        var whId = $('#side-filter-warehouse').val();
        var statusId = $('#side-filter-status').val();
        var paymentId = $('#side-filter-payment').val();

        var visibleCount = 0;
        $('#side-bill-list .side-bill-card').each(function() {
            var $c = $(this);
            var ref = $c.data('ref') || '';
            var party = $c.data('party') || '';
            var status = $c.data('status') || '';
            var cardStatusId = String($c.data('status-id') || '');
            var cardPayId = String($c.data('payment-status-id') || '');
            var cardWhId = String($c.data('warehouse-id') || '');
            var cardDate = $c.data('date') || '';

            var matchSearch = !query || ref.indexOf(query) !== -1 || party.indexOf(query) !== -1;
            var matchSeries = !seriesQuery || ref.indexOf(seriesQuery) !== -1;
            var matchTab = true;

            if (activeTab === 'draft') matchTab = (status === 'draft');
            else if (activeTab === 'date') matchTab = (dateVal && cardDate === dateVal);
            else if (activeTab === 'range') matchTab = (!dateVal || cardDate >= dateVal) && (!$('#side-filter-date-end').val() || cardDate <= $('#side-filter-date-end').val());

            var matchWh = (!whId || whId == '0' || cardWhId === whId);
            var matchStatus = (!statusId || statusId == '0' || cardStatusId === statusId);
            var matchPayment = (!paymentId || paymentId == '0' || cardPayId === paymentId);

            if (matchSearch && matchSeries && matchTab && matchWh && matchStatus && matchPayment) {
                $c.show();
                visibleCount++;
            } else {
                $c.hide();
            }
        });

        $('.side-empty-state').toggle(visibleCount === 0);
    }

    $('#side-search-input, #side-filter-series').on('input', filterSideBills);
    $('#side-filter-warehouse, #side-filter-status, #side-filter-payment').on('change', filterSideBills);
    $('#side-filter-date-val, #side-filter-date-end').on('change', filterSideBills);

    $('.side-filter-tabs .side-tab').on('click', function() {
        $('.side-filter-tabs .side-tab').removeClass('active');
        $(this).addClass('active');
        var f = $(this).data('filter');
        $('#side-date-picker-box').toggle(f === 'date' || f === 'range');
        $('#side-filter-date-end').toggle(f === 'range');
        filterSideBills();
    });

    // Reset toolbar button
    $('#side-filter-reset').on('click', function() {
        $('#side-search-input').val('');
        $('#side-filter-series').val('');
        $('#side-filter-warehouse').val('0');
        $('#side-filter-status').val('0');
        $('#side-filter-payment').val('0');
        $('.side-filter-tabs .side-tab').removeClass('active');
        $('.side-filter-tabs .side-tab[data-filter="all"]').addClass('active');
        $('#side-date-picker-box').hide();
        filterSideBills();
    });

    // --- Docking & Drawer Collapse Mechanics ---
    var STORAGE_DOCK_KEY = 'zolo_bill_panel_dock';
    var STORAGE_OPEN_KEY = 'zolo_bill_panel_open';

    function initPanelState() {
        var dock = localStorage.getItem(STORAGE_DOCK_KEY) || 'right';
        var open = true; // Split view on arrival: the bill list starts open; closing it lasts for this visit.
        applyDock(dock);
        applyDrawer(open);
    }

    function applyDock(dock) {
        var grid = document.getElementById('comm-split-grid');
        var label = document.getElementById('dock-label');
        if (!grid) return;
        if (dock === 'left') {
            grid.classList.add('dock-left');
            if (label) label.textContent = 'Dock Right';
        } else {
            grid.classList.remove('dock-left');
            if (label) label.textContent = 'Dock Left';
        }
        localStorage.setItem(STORAGE_DOCK_KEY, dock);
    }

    function applyDrawer(open) {
        var grid = document.getElementById('comm-split-grid');
        var drawer = document.getElementById('comm-drawer');
        if (!grid || !drawer) return;
        if (open) {
            grid.classList.remove('drawer-collapsed');
            drawer.classList.remove('collapsed');
        } else {
            grid.classList.add('drawer-collapsed');
            drawer.classList.add('collapsed');
        }
        localStorage.setItem(STORAGE_OPEN_KEY, open ? 'true' : 'false');
    }

    $('#btn-dock-toggle').on('click', function(e) {
        e.preventDefault();
        var current = localStorage.getItem(STORAGE_DOCK_KEY) || 'right';
        applyDock(current === 'right' ? 'left' : 'right');
    });

    $('#close-drawer-btn').on('click', function(e) {
        e.preventDefault();
        applyDrawer(false);
    });

    $('#toggle-drawer-btn, #btn-header-toggle-list').on('click', function(e) {
        e.preventDefault();
        if ($('#fullwidth-register-view').is(':visible')) {
            switchWorkspaceMode('voucher');
            applyDrawer(true);
            return;
        }
        var isOpen = localStorage.getItem(STORAGE_OPEN_KEY) !== 'false';
        applyDrawer(!isOpen);
    });

    // --- Auto load Delivery Challan if from_dc param present ---
    var urlParams = new URLSearchParams(window.location.search);
    var fromDcId = urlParams.get('from_dc');
    if (fromDcId) {
        switchWorkspaceMode('voucher');
        $.getJSON('/delivery-challans/' + fromDcId, function(res) {
            if (res && res.challan) {
                var ch = res.challan;
                $('#customer_id').val(ch.customer_id).trigger('change');
                if (ch.warehouse_id) $('#form_warehouse_id').val(ch.warehouse_id).trigger('change');
                if (ch.sale_type_id) $('#sale_type_id').val(ch.sale_type_id);
                if (ch.agent_id) $('#agent_id').val(ch.agent_id);
                if (ch.transport_name) $('#hidden-transporter-name, #drawer-transporter-name').val(ch.transport_name);
                if (ch.lr_no) $('#hidden-lr-no, #drawer-lr-no').val(ch.lr_no);
                if (ch.lr_date) $('#hidden-lr-date, #drawer-lr-date').val(ch.lr_date.substring(0, 10));
                if (ch.bale_no) $('#hidden-bale-no, #drawer-bale-no').val(ch.bale_no);
                if (ch.lot_number) {
                    $('#lot_number').val(ch.lot_number);
                    lotOverridden = true;
                    $('#sale-lot-mode').text('Custom').removeClass('badge-light text-primary border').addClass('badge-warning text-dark border');
                } else if (ch.bale_no) {
                    $('#lot_number').val(ch.bale_no);
                    lotOverridden = false;
                    $('#sale-lot-mode').text('Auto').removeClass('badge-warning text-dark').addClass('badge-light text-primary border');
                }
                if (ch.no_of_bales) $('#hidden-no-of-bales, #drawer-no-of-bales').val(ch.no_of_bales);
                if (ch.station_to) $('#hidden-station-to, #drawer-station-to').val(ch.station_to);
                if (ch.remarks) $('#hidden-note, #drawer-note').val(ch.remarks);

                if (!$('#delivery_challan_id_input').length) {
                    $('#sale-entry-form').append('<input type="hidden" name="delivery_challan_id" id="delivery_challan_id_input" value="' + ch.id + '">');
                } else {
                    $('#delivery_challan_id_input').val(ch.id);
                }

                if (res.items && res.items.length) {
                    $('#order-table-body tr.order-item-row').remove();
                    // Only what is still uninvoiced on the DC; the goods already left, so the invoice settles it.
                    res.items.forEach(function(item) {
                        var open = item.open_qty != null ? parseFloat(item.open_qty) : parseFloat(item.qty);
                        if (open > 0) {
                            addProductRow({...item, qty: open, preserve_line: true});
                            var row = $('#order-table-body tr.order-item-row').last();
                            if (item.variant_id) row.attr('data-variant-id', item.variant_id);
                            if (item.base_factor) row.attr({'data-material-document-id': ch.id, 'data-material-item-id': item.id, 'data-material-base-factor': item.base_factor, 'data-material-unit-id': item.unit_id});
                        }
                    });
                }
                $('.selectpicker').selectpicker('refresh');
                recalcTableSummary();
                $('#doc-title-text').text('New Sales Bill (from DC #' + ch.challan_no + ')');
            }
        });
    }

    // --- Convert a quotation: same entry engine, the posted bill marks the quotation converted ---
    var fromQuotationId = urlParams.get('from_quotation');
    if (fromQuotationId) {
        switchWorkspaceMode('voucher');
        $.getJSON('/quotations/' + fromQuotationId + '/conversion', function(res) {
            if (!res || !res.quotation) return;
            var q = res.quotation;
            $('#customer_id').val(q.customer_id).trigger('change');
            if (q.warehouse_id) $('#form_warehouse_id').val(q.warehouse_id).trigger('change');
            if (q.biller_id) $('#form_biller_id').val(q.biller_id).trigger('change');
            if (q.note) $('#hidden-note, #drawer-note').val(q.note);
            $('#quotation_id_input').remove();
            $('#sale-entry-form').append('<input type="hidden" name="quotation_id" id="quotation_id_input" value="' + q.id + '">');
            $('#order-table-body tr.order-item-row').remove();
            (res.items || []).forEach(function(item) { addProductRow(item); });
            $('.selectpicker').selectpicker('refresh');
            recalcTableSummary();
            $('#doc-title-text').text('New Sales Bill (from Quotation ' + q.reference_no + ')');
        });
    }

    // Bills always open in split view (entry + bill list); full width is a switch for this visit only.
    // Only a register link (view=orders) opens the full-width list.
    if (@json(request('view') === 'orders') && !fromDcId && !fromQuotationId) {
        switchWorkspaceMode('register');
    }

    // --- Check URL query params for initial load in Single View Setup (Edit, View, Duplicate) ---
    var editParam = urlParams.get('edit');
    var viewParam = urlParams.get('view_id') || urlParams.get('show_bill');
    var duplicateParam = urlParams.get('duplicate');
    var searchParam = (urlParams.get('search') || urlParams.get('ref') || '').trim();

    if (editParam) {
        loadSaleToForm(editParam, 'edit');
    } else if (viewParam) {
        loadSaleToForm(viewParam, 'view');
    } else if (duplicateParam) {
        loadSaleToForm(duplicateParam, 'duplicate');
    } else if (searchParam) {
        $('#side-search-input').val(searchParam);
        filterSideBills();
        var $exactCard = $('.side-bill-card').filter(function() {
            var ref = String($(this).data('reference') || '').toLowerCase();
            return ref === searchParam.toLowerCase();
        }).first();
        if ($exactCard.length) {
            $exactCard.trigger('click');
        }
    } else {
        if ($('#order-table-body tr.order-item-row').length === 0) {
            addProductRow({
                product_id: 0,
                product_name: '',
                product_code: '',
                price: 0,
                cost: 0,
                tax_rate: 0,
                unit: 'Unit',
                qty: 1,
                is_manual: true
            });
        }
    }

    // --- Detailed Sales Bill Modal (Neat & Beautiful Preview with Live Server Fetch & Edit Option) ---
    window.openSaleDetailsModal = function(saleOrId) {
        if (!saleOrId) return;

        // Resolve saleId from number, string, object or array
        var saleId = null;
        if (typeof saleOrId === 'number' || (typeof saleOrId === 'string' && /^\d+$/.test(saleOrId.trim()))) {
            saleId = parseInt(saleOrId, 10);
        } else if (typeof saleOrId === 'object' && saleOrId !== null) {
            if (saleOrId.id) {
                saleId = parseInt(saleOrId.id, 10);
            } else if (Array.isArray(saleOrId)) {
                var rawId = saleOrId[13] || '';
                var m = String(rawId).replace(/[^0-9]/g, '');
                if (m) saleId = parseInt(m, 10);
            }
        } else if (typeof saleOrId === 'string') {
            try {
                var parsed = JSON.parse(saleOrId);
                return window.openSaleDetailsModal(parsed);
            } catch (e) {
                var m = saleOrId.replace(/[^0-9]/g, '');
                if (m) saleId = parseInt(m, 10);
            }
        }

        if (!saleId) {
            console.error('Could not resolve sale ID for modal', saleOrId);
            return;
        }

        // Show modal immediately with loading state
        $('#sale-details-nongst-badge, #sale-details-convert-gst-btn').prop('hidden', true);
        $('#sale-details-ref-badge').text('Loading...');
        $('#sale-details-status-badge').text('...');
        $('#sale-details-date-text').text('');
        $('#sale-details-customer-name').text('Loading customer details...');
        $('#sale-details-customer-company').hide();
        $('#sale-details-customer-gstin').hide();
        $('#sale-details-customer-phone').hide();
        $('#sale-details-customer-address').hide();
        $('#sale-details-date-val').text('—');
        $('#sale-details-warehouse-val').text('—');
        $('#sale-details-biller-val').text('—');
        $('#sale-details-user-val').text('—');
        $('#sale-details table.product-sale-list tbody').html(
            '<tr><td colspan="8" class="text-center text-muted py-3"><i class="fa fa-spinner fa-spin mr-1"></i> Loading items...</td></tr>'
        );
        $('#sale-details-items-price').text('₹0.00');
        $('#sale-details-order-tax').text('₹0.00');
        $('#sale-details-order-discount').text('₹0.00');
        $('#sale-details-shipping-cost').text('₹0.00');
        $('#sale-details-grand-total').text('₹0.00');
        $('#sale-details-paid-amount').text('₹0.00');
        $('#sale-details-due-amount').text('₹0.00');
        $('#sale-details-notes-val').text('Loading...');
        $('#sale-details').modal('show');

        // Fetch live authoritative sale JSON
        $.ajax({
            url: "{{ url('sales') }}/" + saleId,
            type: "GET",
            dataType: "json",
            headers: { "X-Requested-With": "XMLHttpRequest", "Accept": "application/json" },
            success: function(res) {
                if (!res || !res.sale) {
                    $('#sale-details-ref-badge').text('Error');
                    $('#sale-details table.product-sale-list tbody').html(
                        '<tr><td colspan="8" class="text-center text-danger py-3">Failed to load invoice details.</td></tr>'
                    );
                    return;
                }

                var s = res.sale;
                var ref = s.reference_no || ('#' + s.id);
                var statusMap = { 1: 'Completed', 2: 'Draft', 3: 'Ordered', 4: 'Returned' };
                var statusText = statusMap[s.sale_status] || (s.sale_status == 1 ? 'Completed' : 'Draft');
                var rawDate = res.business_date || (s.created_at ? s.created_at.split('T')[0] : '');
                var formattedDate = rawDate;
                if (rawDate && rawDate.indexOf('-') > -1) {
                    var dp = rawDate.split('-');
                    if (dp.length === 3) formattedDate = dp[2] + '-' + dp[1] + '-' + dp[0];
                }

                // Header & Edit Button
                $('#sale-details-ref-badge').text(ref);
                $('#sale-details-status-badge').text(statusText);
                $('#sale-details-date-text').text(formattedDate);
                var editUrl = "{{ url('sales') }}/" + s.id + "/edit";
                $('#sale-details-edit-btn').attr('href', editUrl);

                const isNon = [s.is_non_gst, s.attributes_json?.is_non_gst, s.tax_snapshot_json?.is_non_gst]
                    .some(value => value === true || Number(value) === 1) || s.attributes_json?.bill_type === 'non_gst';
                $('#sale-details-nongst-badge, #sale-details-convert-gst-btn')
                    .prop('hidden', !isNon || !!s.reversed_at).toggle(isNon && !s.reversed_at);
                $('#sale-details-convert-gst-btn').data('id', s.id).data('ref', s.reference_no);

                // Customer Card
                var c = s.customer || {};
                var custName = c.name || 'Walk-in Customer';
                var custCompany = c.company_name || '';
                var custGstin = c.tax_no || c.vat_number || '';
                var custPhone = c.phone_number ? ('📞 ' + c.phone_number) : '';
                var addressParts = [c.address, c.city, c.postal_code].filter(Boolean);
                var custAddress = addressParts.length ? ('📍 ' + addressParts.join(', ')) : '';

                $('#sale-details-customer-name').text(custName);
                if (custCompany) {
                    $('#sale-details-customer-company').text('Company: ' + custCompany).show();
                } else {
                    $('#sale-details-customer-company').hide();
                }
                if (custGstin) {
                    $('#sale-details-customer-gstin').text('GSTIN: ' + custGstin).show();
                } else {
                    $('#sale-details-customer-gstin').hide();
                }
                if (custPhone) {
                    $('#sale-details-customer-phone').text(custPhone).show();
                } else {
                    $('#sale-details-customer-phone').hide();
                }
                if (custAddress) {
                    $('#sale-details-customer-address').text(custAddress).show();
                } else {
                    $('#sale-details-customer-address').hide();
                }

                if (s.end_user_name) {
                    $('#sale-details-end-user-name').html('<i class="dripicons-user text-primary mr-1"></i> Patient: ' + s.end_user_name + (s.end_user_phone ? ' (' + s.end_user_phone + ')' : '')).show();
                } else {
                    $('#sale-details-end-user-name').hide();
                }
                if (s.customer_order_no) {
                    $('#sale-details-order-no').html('<i class="dripicons-tag text-muted mr-1"></i> Order Ref: ' + s.customer_order_no).show();
                } else {
                    $('#sale-details-order-no').hide();
                }

                // Voucher Meta Card
                var w = s.warehouse || {};
                var warehouseName = w.name || 'Main Warehouse';
                var b = s.biller || {};
                var billerName = b.name || 'Store';
                var userName = (s.user && s.user.name) ? s.user.name : 'Admin';

                $('#sale-details-date-val').text(formattedDate || '—');
                $('#sale-details-warehouse-val').text(warehouseName);
                $('#sale-details-biller-val').text(billerName);
                $('#sale-details-user-val').text(userName);

                // Items Table (8 Columns 1:1)
                var $tbody = $('#sale-details table.product-sale-list tbody');
                $tbody.empty();
                var items = res.items || [];
                var itemsPriceTotal = 0;

                if (items.length > 0) {
                    items.forEach(function(item, idx) {
                        var name = item.product_name || 'Product';
                        var code = item.product_code || '';
                        var batch = item.batch_no ? item.batch_no : '—';
                        var qty = Number(item.qty || 0);
                        var unit = item.unit_code || 'PCS';
                        var unitPrice = Number(item.net_unit_price || (qty > 0 ? (item.total / qty) : 0));
                        var tax = Number(item.tax || 0);
                        var taxRate = Number(item.tax_rate || 0);
                        var discount = Number(item.discount || 0);
                        var subtotal = Number(item.total || 0);
                        itemsPriceTotal += subtotal;

                        var rxBadges = '';
                        if (item.sph || item.cyl || item.axis || item.addition || item.dia || item.lr) {
                            rxBadges = '<div class="mt-1 d-flex flex-wrap" style="{{ 'font-size: 11px; gap: 4px;' }}">' +
                                (item.lr ? '<span class="badge badge-info px-1">Eye: ' + item.lr + '</span>' : '') +
                                (item.sph !== null && item.sph !== '' ? '<span class="badge badge-light border px-1">SPH: ' + item.sph + '</span>' : '') +
                                (item.cyl !== null && item.cyl !== '' ? '<span class="badge badge-light border px-1">CYL: ' + item.cyl + '</span>' : '') +
                                (item.axis !== null && item.axis !== '' ? '<span class="badge badge-light border px-1">AXIS: ' + item.axis + '&deg;</span>' : '') +
                                (item.addition !== null && item.addition !== '' ? '<span class="badge badge-light border px-1">ADD: ' + item.addition + '</span>' : '') +
                                (item.dia ? '<span class="badge badge-light border px-1">DIA: ' + item.dia + 'mm</span>' : '') +
                            '</div>';
                        }

                        var rowHtml = '<tr>' +
                            '<td class="text-center align-middle">' + (idx + 1) + '</td>' +
                            '<td class="align-middle">' +
                                '<div class="font-weight-bold text-dark">' + name + '</div>' +
                                (code ? '<span class="badge badge-light border text-muted mt-1 mr-1">' + code + '</span>' : '') +
                                rxBadges +
                            '</td>' +
                            '<td class="align-middle">' +
                                (batch !== '—' ? '<span class="badge badge-secondary px-2 py-1">' + batch + '</span>' : '<span class="text-muted">—</span>') +
                            '</td>' +
                            '<td class="text-right align-middle"><span class="badge badge-primary px-2 py-1 font-weight-bold">' + qty + ' ' + unit + '</span></td>' +
                            '<td class="text-right align-middle font-weight-bold">₹' + unitPrice.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</td>' +
                            '<td class="text-right align-middle">₹' + tax.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + (taxRate > 0 ? ' <small class="text-muted">(' + taxRate + '%)</small>' : '') + '</td>' +
                            '<td class="text-right align-middle">₹' + discount.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</td>' +
                            '<td class="text-right align-middle font-weight-bold text-primary">₹' + subtotal.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</td>' +
                            '</tr>';
                        $tbody.append(rowHtml);
                    });
                } else {
                    $tbody.html('<tr><td colspan="8" class="text-center text-muted py-3">No products recorded on this voucher.</td></tr>');
                }

                // Financial Totals
                var totalPrice = Number(s.total_price || itemsPriceTotal || 0);
                var orderTax = Number(s.order_tax || 0);
                var orderTaxRate = Number(s.order_tax_rate || 0);
                var orderDiscount = Number(s.order_discount || 0);
                var shippingCost = Number(s.shipping_cost || 0);
                var grandTotal = Number(s.grand_total || (totalPrice + orderTax + shippingCost - orderDiscount));
                var paidAmount = Number(s.paid_amount || 0);
                var dueAmount = Math.max(0, grandTotal - paidAmount);

                $('#sale-details-items-price').text('₹' + totalPrice.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                $('#sale-details-order-tax').text('₹' + orderTax.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + (orderTaxRate > 0 ? ' (' + orderTaxRate + '%)' : ''));
                $('#sale-details-order-discount').text('₹' + orderDiscount.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                $('#sale-details-shipping-cost').text('₹' + shippingCost.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                $('#sale-details-grand-total').text('₹' + grandTotal.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                $('#sale-details-paid-amount').text('₹' + paidAmount.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                $('#sale-details-due-amount').text('₹' + dueAmount.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));

                var fitCharge = Number(s.fitting_charge || 0);
                if (fitCharge > 0) {
                    $('#sale-details-fitting-cost').text('₹' + fitCharge.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                    $('#sale-details-fitting-row').show();
                } else {
                    $('#sale-details-fitting-row').hide();
                }

                var tintCost = Number(s.tinting_cost || 0);
                if (tintCost > 0) {
                    $('#sale-details-tinting-cost').text('₹' + tintCost.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
                    $('#sale-details-tinting-row').show();
                } else {
                    $('#sale-details-tinting-row').hide();
                }

                $('#sale-details-shipping-label-btn').attr('href', "{{ url('sales/packing_slip') }}/" + (s.id || saleId)).show();

                if (window.isOpticalProfile || fitCharge > 0 || tintCost > 0 || items.some(function(it) { return it.sph || it.cyl; })) {
                    $('#sale-details-lab-receipt-btn').attr('href', "{{ url('sales/lab_receipt') }}/" + (s.id || saleId)).show();
                } else {
                    $('#sale-details-lab-receipt-btn').hide();
                }

                if (dueAmount > 0.01) {
                    $('#sale-details-due-row').removeClass('settled').addClass('has-due');
                } else {
                    $('#sale-details-due-row').removeClass('has-due').addClass('settled');
                }

                var note = (s.sale_note || s.staff_note || '').trim();
                $('#sale-details-notes-val').text(note || 'No remarks recorded for this bill.');
            },
            error: function() {
                $('#sale-details-ref-badge').text('Error');
                $('#sale-details table.product-sale-list tbody').html(
                    '<tr><td colspan="8" class="text-center text-danger py-3">Unable to retrieve invoice data from server.</td></tr>'
                );
            }
        });
    };

    // Click handler for Action > View on datatable rows and cards
    $(document).on('click', 'table.sale-list tbody .view, #sale-table tbody .view, .sale-link .view', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var id = $(this).data('id');
        if (!id) {
            var tr = $(this).closest('tr');
            id = tr.data('id') || tr.attr('data-id');
            if (!id) {
                var rowData = $('#sale-table').DataTable().row(tr).data();
                id = rowData ? (rowData.id || (rowData.sale && rowData.sale[13])) : null;
            }
        }
        if (id) {
            openSaleDetailsModal(id);
        } else {
            var saleData = $(this).closest('tr').data('sale') || $(this).closest('tr').attr('data-sale');
            if (saleData) openSaleDetailsModal(saleData);
        }
    });

    // Print button handler
    $(document).on('click', '#sale-print-btn', function() {
        var printArea = document.getElementById('sale-details-print-area');
        var ref = $('#sale-details-ref-badge').text() || 'Voucher';
        var printWindow = window.open('', 'Print-Window');
        printWindow.document.open();
        printWindow.document.write('<html><head><title>Sales Bill ' + ref + '</title>' +
            '<link rel="stylesheet" href="{{ asset("vendor/bootstrap/css/bootstrap.min.css") }}">' +
            '<link rel="stylesheet" href="{{ versioned_asset("css/pages/voucher-preview-modal.css") }}">' +
            '</head><body onload="window.print()">' + printArea.innerHTML + '</body></html>');
        printWindow.document.close();
        setTimeout(function() { printWindow.close(); }, 500);
    });

    // --- Side Bill Bulk Selection & Bulk Print Addon Handlers ---
    var sideBulkOrder = [];
    $(document).on('click', '.side-bill-select-chk, .side-lab-no-pill', function(e) {
        e.stopPropagation();
    });
    function refreshSideBulkToolbar() {
        var $checked = $('.side-bill-select-chk:checked');
        var checkedMap = {};
        $checked.each(function() { checkedMap[String($(this).val())] = true; });
        sideBulkOrder = sideBulkOrder.filter(function(id) { return checkedMap[id]; });
        $checked.each(function() {
            var id = String($(this).val());
            if (sideBulkOrder.indexOf(id) === -1) sideBulkOrder.push(id);
        });
        $('#side-bulk-count').text(sideBulkOrder.length);
        $('#side-bulk-toolbar').toggleClass('d-none', sideBulkOrder.length === 0);
    }
    $(document).on('change', '.side-bill-select-chk', refreshSideBulkToolbar);
    $(document).on('click', '#side-bulk-clear', function() {
        sideBulkOrder = [];
        $('.side-bill-select-chk').prop('checked', false);
        refreshSideBulkToolbar();
    });
    $(document).on('click', '.btn-bulk-action[data-source="side"]', function() {
        if (!sideBulkOrder.length) return;
        var target = $(this).data('bulk-target');
        if (target === 'combined') {
            var custs = [];
            sideBulkOrder.forEach(function(id) {
                var c = ($('.side-bill-select-chk[value="' + id + '"]').data('customer-name') || '').trim();
                if (c && custs.indexOf(c) === -1) custs.push(c);
            });
            if (custs.length > 1) {
                alert('All selected orders must belong to the same customer for a combined multi-order slip!\n\nSelected:\n- ' + custs.join('\n- '));
                return;
            }
        }
        var routes = {
            invoices: @json(route('sale.bulk_invoices')),
            lab: @json(route('sale.bulk_lab_receipts')),
            labels: @json(route('packingSlip.bulk')),
            combined: @json(route('packingSlip.combined'))
        };
        var baseUrl = routes[target];
        if (baseUrl) {
            window.open(baseUrl + '?sale_ids=' + encodeURIComponent(sideBulkOrder.join(',')), '_blank');
        }
    });

    // --- Quick Lab / Tray No. Edit & Auto-Assign Addon Modal ---
    var quickLabUpdateTemplate = @json(route('sale.lab_no.update', ['id' => '__ID__']));
    var quickLabReceiptTemplate = @json(route('sale.lab_receipt', ['id' => '__ID__']));
    $(document).on('click', '.edit-lab-no-btn', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        $('#quick-lab-sale-id').val($btn.attr('data-id'));
        $('#quick-lab-order-no').text($btn.attr('data-order-no') || ('#' + $btn.attr('data-id')));
        $('#quick-lab-no-input').val($btn.attr('data-lab-no') || '');
        $('#quick-lab-error').addClass('d-none').text('');
        $('#quick-edit-lab-no-modal').modal('show');
    });
    $('#quick-edit-lab-no-modal').on('shown.bs.modal', function() {
        $('#quick-lab-no-input').trigger('focus').select();
    });
    function submitQuickLabNo(payload, openPrintAfter) {
        var saleId = $('#quick-lab-sale-id').val();
        if (!saleId) return;
        $('#quick-lab-save-btn, #quick-lab-auto-btn, #quick-lab-save-print-btn').prop('disabled', true);
        $('#quick-lab-error').addClass('d-none').text('');
        $.ajax({
            url: quickLabUpdateTemplate.replace('__ID__', saleId),
            type: 'POST',
            headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
            data: payload,
            success: function(res) {
                if (res && res.success) {
                    var newNo = (res.lab_no || '').trim();
                    var $sidePill = $('.side-bill-card[data-bill-id="' + saleId + '"] .edit-lab-no-btn');
                    $sidePill.attr('data-lab-no', newNo);
                    $sidePill.find('.side-lab-no-val').text(newNo || 'Lab #');
                    $('#quick-edit-lab-no-modal').modal('hide');
                    if ($.fn.DataTable.isDataTable('#sale-table')) {
                        $('#sale-table').DataTable().ajax.reload(null, false);
                    }
                    if (openPrintAfter) {
                        window.open(quickLabReceiptTemplate.replace('__ID__', saleId) + '?autoprint=1', '_blank');
                    }
                } else {
                    $('#quick-lab-error').text((res && res.message) || 'Could not update Lab No.').removeClass('d-none');
                }
            },
            error: function(xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Error updating Lab No.';
                $('#quick-lab-error').text(msg).removeClass('d-none');
            },
            complete: function() {
                $('#quick-lab-save-btn, #quick-lab-auto-btn, #quick-lab-save-print-btn').prop('disabled', false);
            }
        });
    }
    $('#quick-edit-lab-no-form').on('submit', function(e) {
        e.preventDefault();
        submitQuickLabNo({ lab_no: $('#quick-lab-no-input').val() }, false);
    });
    $('#quick-lab-auto-btn').on('click', function() {
        submitQuickLabNo({ action: 'auto' }, false);
    });
    $('#quick-lab-save-print-btn').on('click', function() {
        var typed = ($('#quick-lab-no-input').val() || '').trim();
        submitQuickLabNo(typed ? { lab_no: typed } : { action: 'auto' }, true);
    });

    initPanelState();
    window.commandCenterGrid = {addProductRow, applyProductToRow, resetFormToNew, recalcTableSummary, switchWorkspaceMode, products: allProducts};
})();
</script>
@include('backend.partials.gst-entry', ['kind' => 'sale'])
@endpush

@include('backend.partials.command-center-form', ['kind' => 'sale'])

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/voucher-preview-modal.css') }}">
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/shared-purchase-index.css') }}">
    @if($returnsTab)<link rel="stylesheet" href="{{ versioned_asset('css/pages/commercial-returns.css') }}">@endif
    <link rel="stylesheet" href="<?php echo asset('css/commercial-entry.css') . '?v=' . (file_exists(public_path('css/commercial-entry.css')) ? filemtime(public_path('css/commercial-entry.css')) : time()) ?>" type="text/css">
    <link rel="stylesheet" href="<?php echo asset('css/commercial-workspace.css') . '?v=' . (file_exists(public_path('css/commercial-workspace.css')) ? filemtime(public_path('css/commercial-workspace.css')) : time()) ?>" type="text/css">
@endpush

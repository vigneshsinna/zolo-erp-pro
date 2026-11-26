@extends('backend.layout.main')
@section('title', $warranty ? 'Edit Warranty: ' . $warranty->serial_number : 'Register Warranty')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<x-error-message key="not_permitted" />

<section class="warranty-workspace-view">
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1><i class="dripicons-checkmark text-primary"></i> {{ $warranty ? 'Edit Warranty ' . $warranty->serial_number : 'Register Manufacturer Warranty' }}</h1>
            <span class="comm-title-badge">Link Billed Retailer + End-User Beneficiary + Product Specifications</span>
        </div>
        <div class="comm-actions">
            <a href="{{ route('warranties.index') }}" class="btn btn-secondary btn-action-pill"><i class="dripicons-arrow-thin-left"></i> Back to Register</a>
            <button type="submit" form="warranty-crud-form" class="btn btn-primary btn-action-pill"><i class="dripicons-checkmark"></i> {{ $warranty ? 'Update Warranty' : 'Save Warranty' }}</button>
        </div>
    </div>

    @if($errors->any())
        <div class="alert alert-danger py-2"><ul class="mb-0 pl-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ $warranty ? route('warranties.update', $warranty->id) : route('warranties.store') }}" enctype="multipart/form-data" id="warranty-crud-form">
        @csrf
        @if($warranty) @method('PUT') @endif

        @if(!$warranty)
        <div class="desk-filter-card mb-3">
            <div class="row align-items-end">
                <div class="col-md-5">
                    <label class="small text-muted font-weight-bold mb-1">Auto-Fill from Sales Order / Bill / Job No.</label>
                    <div class="input-group input-group-sm">
                        <input type="text" id="warranty-order-search" class="form-control" placeholder="Enter bill reference, customer order no, or lab no...">
                        <div class="input-group-append">
                            <button type="button" id="btn-warranty-order-lookup" class="btn btn-primary"><i class="dripicons-search"></i> Lookup Order</button>
                        </div>
                    </div>
                </div>
                <div class="col-md-7 small text-muted" id="warranty-order-lookup-msg"></div>
            </div>
        </div>
        @endif

        <input type="hidden" name="sale_id" id="w-sale-id" value="{{ old('sale_id', $warranty->sale_id ?? ($prefillSale->id ?? '')) }}">

        <div class="warranty-grid-2">
            <!-- Retailer & End-User Details -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title"><span><i class="dripicons-user mr-1 text-primary"></i> End-User &amp; Retailer Parties</span></h2>
                <div class="row">
                    <div class="col-md-6 form-group">
                        <label>End-User Name (Warranty Holder) *</label>
                        <input type="text" id="w-end-user-name" name="end_user_name" class="form-control form-control-sm" required value="{{ old('end_user_name', $warranty->end_user_name ?? ($prefillSale->end_user_name ?? '')) }}">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>End-User Phone</label>
                        <input type="text" id="w-end-user-phone" name="end_user_phone" class="form-control form-control-sm" value="{{ old('end_user_phone', $warranty->end_user_phone ?? ($prefillSale->end_user_phone ?? '')) }}">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>End-User Email</label>
                        <input type="email" id="w-end-user-email" name="end_user_email" class="form-control form-control-sm" value="{{ old('end_user_email', $warranty->end_user_email ?? ($prefillSale->end_user_email ?? '')) }}">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>Retailer / Dealer (Billed Store)</label>
                        <select id="w-customer-id" name="customer_id" class="form-control form-control-sm">
                            <option value="">-- Direct / Walk-In --</option>
                            @foreach($customers as $cust)
                                <option value="{{ $cust->id }}" @selected((int) old('customer_id', $warranty->customer_id ?? ($prefillSale->customer_id ?? 0)) === (int) $cust->id)>{{ $cust->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>Retailer Display Name (Override)</label>
                        <input type="text" id="w-retailer-name" name="retailer_name" class="form-control form-control-sm" value="{{ old('retailer_name', $warranty->retailer_name ?? ($prefillSale->customer?->name ?? '')) }}">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>End-User Photo (Optional)</label>
                        <input type="file" name="end_user_photo" class="form-control form-control-sm" accept="image/png,image/jpeg">
                    </div>
                    <div class="col-md-12 form-group mb-0">
                        <label>End-User Address</label>
                        <textarea id="w-end-user-address" name="end_user_address" rows="2" class="form-control form-control-sm">{{ old('end_user_address', $warranty->end_user_address ?? ($prefillSale->end_user_address ?? '')) }}</textarea>
                    </div>
                </div>
            </div>

            <!-- Product & Coverage -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title"><span><i class="dripicons-box mr-1 text-primary"></i> Product, Serial &amp; Coverage</span></h2>
                <div class="row">
                    <div class="col-md-6 form-group">
                        <label>Warranty Serial Number</label>
                        <input type="text" name="serial_number" class="form-control form-control-sm" placeholder="Auto-generated if left blank" value="{{ old('serial_number', $warranty->serial_number ?? '') }}">
                    </div>
                    <div class="col-md-6 form-group">
                        <label>Select Catalog Product</label>
                        <select id="w-product-id" name="product_id" class="form-control form-control-sm">
                            <option value="">-- Manual Product Entry --</option>
                            @foreach($products as $prod)
                                <option value="{{ $prod->id }}" data-name="{{ $prod->name }}" @selected((int) old('product_id', $warranty->product_id ?? 0) === (int) $prod->id)>{{ $prod->code }} - {{ $prod->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-12 form-group">
                        <label>Product / Covered Item Name *</label>
                        <input type="text" id="w-product-name" name="product_name" class="form-control form-control-sm" required value="{{ old('product_name', $warranty->product_name ?? '') }}">
                    </div>
                    <div class="col-md-4 form-group">
                        <label>Order / Invoice Ref</label>
                        <input type="text" id="w-sale-order-no" name="sale_order_no" class="form-control form-control-sm" value="{{ old('sale_order_no', $warranty->sale_order_no ?? ($prefillSale->reference_no ?? '')) }}">
                    </div>
                    <div class="col-md-4 form-group">
                        <label>{{ $config->lab_no_label ?: 'Job / Lab No.' }}</label>
                        <input type="text" id="w-lab-no" name="lab_no" class="form-control form-control-sm" value="{{ old('lab_no', $warranty->lab_no ?? ($prefillSale->lab_no ?? '')) }}">
                    </div>
                    <div class="col-md-4 form-group">
                        <label>Batch / Mfg Lot</label>
                        <input type="text" name="batch_number" class="form-control form-control-sm" value="{{ old('batch_number', $warranty->batch_number ?? '') }}">
                    </div>
                    <div class="col-md-4 form-group">
                        <label>Purchase Date *</label>
                        <input type="date" id="w-purchase-date" name="purchase_date" class="form-control form-control-sm" required value="{{ old('purchase_date', $warranty?->purchase_date?->format('Y-m-d') ?? ($prefillSale?->created_at?->format('Y-m-d') ?? date('Y-m-d'))) }}">
                    </div>
                    <div class="col-md-4 form-group">
                        <label>Warranty Duration (Months) *</label>
                        <input type="number" id="w-months" name="warranty_months" min="1" max="600" class="form-control form-control-sm" required value="{{ old('warranty_months', $warranty->warranty_months ?? $config->default_warranty_months ?? 12) }}">
                    </div>
                    <div class="col-md-4 form-group">
                        <label>Manufacturing Date</label>
                        <input type="date" name="manufacturing_date" class="form-control form-control-sm" value="{{ old('manufacturing_date', $warranty?->manufacturing_date?->format('Y-m-d') ?? '') }}">
                    </div>
                    @if($warranty)
                    <div class="col-md-6 form-group">
                        <label>Status</label>
                        <select name="status" class="form-control form-control-sm">
                            @foreach(\App\Models\Warranty::STATUSES as $st)
                                <option value="{{ $st }}" @selected(old('status', $warranty->status) === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>Claim Date</label>
                        <input type="date" name="claim_date" class="form-control form-control-sm" value="{{ old('claim_date', $warranty->claim_date?->format('Y-m-d') ?? '') }}">
                    </div>
                    @endif
                    <div class="col-md-12 form-group mb-0">
                        <label>Remarks / Notes</label>
                        <textarea name="notes" rows="2" class="form-control form-control-sm">{{ old('notes', $warranty->notes ?? '') }}</textarea>
                    </div>
                </div>
            </div>
        </div>

        @if(!empty($specFields))
        <div class="warranty-section-card">
            <h2 class="warranty-section-title"><span><i class="dripicons-list mr-1 text-primary"></i> Company Specification Fields</span></h2>
            <div class="warranty-grid-3">
                @foreach($specFields as $sf)
                    @php $sKey = $sf['key'] ?? ''; @endphp
                    @if($sKey !== '')
                    <div class="form-group mb-2">
                        <label>{{ $sf['label'] ?? $sKey }} <small class="text-muted">({{ $sf['group'] ?? 'Spec' }})</small></label>
                        <input type="{{ ($sf['type'] ?? 'text') === 'number' ? 'number' : (($sf['type'] ?? '') === 'date' ? 'date' : 'text') }}"
                            name="specs[{{ $sKey }}]"
                            step="any"
                            class="form-control form-control-sm"
                            value="{{ old('specs.' . $sKey, $warranty->specs_json[$sKey] ?? '') }}">
                    </div>
                    @endif
                @endforeach
            </div>
        </div>
        @endif

        <div class="d-flex justify-content-end gap-2">
            <a href="{{ route('warranties.index') }}" class="btn btn-secondary mr-2">Cancel</a>
            <button type="submit" class="btn btn-primary"><i class="dripicons-checkmark"></i> {{ $warranty ? 'Update Warranty' : 'Register Warranty' }}</button>
        </div>
    </form>
</section>

<script>
(function () {
    document.getElementById('w-product-id')?.addEventListener('change', function () {
        var opt = this.options[this.selectedIndex];
        if (opt && opt.dataset.name && !document.getElementById('w-product-name').value) {
            document.getElementById('w-product-name').value = opt.dataset.name;
        }
    });

    document.getElementById('btn-warranty-order-lookup')?.addEventListener('click', function () {
        var num = (document.getElementById('warranty-order-search')?.value || '').trim();
        var msg = document.getElementById('warranty-order-lookup-msg');
        if (!num) return;
        fetch('{{ route('warranties.order_lookup') }}?order_number=' + encodeURIComponent(num))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.found) {
                    msg.textContent = 'No matching order found in active company.';
                    return;
                }
                document.getElementById('w-sale-id').value = data.sale_id || '';
                document.getElementById('w-sale-order-no').value = data.sale_order_no || '';
                document.getElementById('w-lab-no').value = data.lab_no || '';
                document.getElementById('w-customer-id').value = data.customer_id || '';
                document.getElementById('w-retailer-name').value = data.retailer_name || '';
                document.getElementById('w-end-user-name').value = data.end_user_name || data.retailer_name || '';
                document.getElementById('w-end-user-phone').value = data.end_user_phone || '';
                document.getElementById('w-end-user-email').value = data.end_user_email || '';
                document.getElementById('w-end-user-address').value = data.end_user_address || '';
                if (data.purchase_date) document.getElementById('w-purchase-date').value = data.purchase_date;
                if (data.items && data.items.length) {
                    var eligibleItem = data.items.find(function (i) { return i.eligible; }) || data.items[0];
                    document.getElementById('w-product-id').value = eligibleItem.product_id || '';
                    document.getElementById('w-product-name').value = eligibleItem.product_name || '';
                    if (eligibleItem.duration_months) document.getElementById('w-months').value = eligibleItem.duration_months;
                }
                msg.textContent = 'Loaded order ' + (data.sale_order_no || '') + ' for ' + (data.retailer_name || '') + '.';
            });
    });
})();
</script>
@endsection

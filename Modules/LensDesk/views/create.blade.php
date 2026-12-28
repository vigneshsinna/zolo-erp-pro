@extends('backend.layout.main')
@section('content')
<div id="ld-page" class="container-fluid py-3"
     data-draft="{{ $draftScope ?? '' }}" data-receive="{{ !empty($canReceive) ? '1' : '0' }}"
     data-catalog="{{ route('lensdesk.catalog') }}" data-store="{{ route('lensdesk.store') }}"
     data-blanks="{{ route('lensdesk.blanks') }}" data-quote="{{ route('lensdesk.quote') }}" data-token="{{ $idempotencySeed }}">
    <div class="comm-bar d-flex flex-wrap align-items-center mb-3">
        <h1 class="h4 mr-auto mb-0">Create Order <span class="badge badge-light">Simple</span></h1>
        <a class="btn btn-sm btn-link" href="{{ route('lensdesk.paper') }}" target="_blank" rel="noopener">Blank form</a>
        @if($intakeReady ?? false)
            <a class="btn btn-sm btn-link" target="_blank" rel="noopener" href="{{ route('commercial.optical.order_sheet.index',['desk'=>'intake']) }}">Photo &amp; WhatsApp ({{ $pendingIntakeCount ?? 0 }})</a>
        @endif
        @if(array_intersect($permissions, ['products-edit','warehouse-stock-report','purchases-index']))
            <a class="btn btn-sm btn-link" href="{{ route('lensdesk.stock') }}" target="_blank" rel="noopener">Stock &amp; prices</a>
        @endif
        <a class="btn btn-sm btn-link" href="{{ route('sales.index', ['orders'=>1]) }}" target="_blank" rel="noopener">Orders</a>
        <div id="ld-mode"><noscript><a href="{{ route('commercial.optical.order_sheet.index', ['desk'=>'default']) }}">Open Default</a></noscript></div>
    </div>
    <div id="ld-saved" class="alert alert-success d-none" role="status"></div>
    @if(!$canCreate)
        <p class="alert alert-warning">You need sales order creation permission.</p>
    @else
    <form id="ld-form" autocomplete="off">
        <div class="desk-filter-card d-print-none p-3 mb-3">
            <div class="form-row">
                <label class="col-md-4">Customer
                    <select name="customer" required class="form-control selectpicker" data-live-search="true">
                        <option value="">Search by name or phone</option>
                        @foreach($customers as $c)
                            <option value="{{ $c->id }}">{{ $c->name }} · {{ $c->city }} {{ $c->phone_number }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="col-md-2">Order date<input name="date" required type="date" class="form-control" value="{{ $businessDate }}"></label>
                <label class="col-md-3">Warehouse<select name="warehouse" class="form-control" required>
                    @foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach
                </select></label>
                <label class="col-md-3">Party order no.<input name="party" class="form-control" maxlength="120"></label>
            </div>
        </div>
        <fieldset id="ld-editor" class="desk-card-wrapper p-3 mb-3">
            <div class="form-row">
                <label class="col-md-3">Find lens<input name="search" class="form-control" placeholder="Name or product code"></label>
                <label class="col-md-2">Brand<select class="form-control" name="brand">
                    <option value="">All brands</option>
                    @foreach($brands as $brand)<option value="{{ $brand->id }}">{{ $brand->title }}</option>@endforeach
                </select></label>
                <label class="col-md-2">Type<select class="form-control" name="kind"><option value="">All types</option></select></label>
                <label class="col-md-5">Lens<select class="form-control" name="product"><option value="">Select lens</option></select></label>
            </div>
            <div class="form-row">
                <label class="col-md-3">Source<select name="source" class="form-control">
                    <option value="in-house">In-house</option>
                    @if(in_array('purchases-index', $permissions))<option value="third-party">Third-party</option>@endif
                </select></label>
                <label class="col-md-3" hidden>Supplier<select name="supplier" class="form-control">
                    <option value="">Choose supplier</option>
                    @foreach($suppliers as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select></label>
                <label class="col-md-3">Quantity<select name="side" class="form-control">
                    <option value="pair">Pair</option><option value="re">Right only</option><option value="le">Left only</option>
                </select></label>
                <label class="col-md-3">Pair rate (₹)<input class="form-control" name="rate" type="number" step="0.0001" min="0" @readonly(!in_array('products-edit', $permissions))></label>
                <label class="col-md-3" hidden>Override reason<input class="form-control" name="reason" maxlength="200"></label>
            </div>
            <p class="small text-muted" id="ld-price" aria-live="polite"></p>
            @foreach(['re'=>'Right','le'=>'Left'] as $eye => $label)
                <div class="form-row align-items-center" id="ld-{{ $eye }}">
                    <strong class="col-md-1">{{ $label }}</strong>
                    @foreach(['sph'=>'SPH','cyl'=>'CYL','axis'=>'AXIS °','addition'=>'ADD'] as $key => $field)
                        <label class="col-6 col-md-2">{{ $field }}<input class="form-control" name="{{ $eye }}_{{ $key }}" maxlength="12" aria-label="{{ $label }} {{ $field }}" placeholder="{{ $key === 'sph' ? 'Power or PL' : '' }}"></label>
                    @endforeach
                    @if(in_array('warehouse-stock-report',$permissions))
                    <label class="col-md-3">Blank SKU (optional)
                        <input class="form-control" name="{{ $eye }}_blank" list="ld-{{ $eye }}-options" placeholder="SKU, base or addition">
                        <datalist id="ld-{{ $eye }}-options"></datalist>
                    </label>
                    @else
                        <span hidden><input type="hidden" name="{{ $eye }}_blank"></span>
                    @endif
                </div>
            @endforeach
            <details class="mb-2"><summary>More lens details</summary>
                <div class="form-row">
                    <label class="col-md-4">Coating / SRC / UNC<input class="form-control" name="coating" maxlength="120"></label>
                    <label class="col-md-3">Diameter<input class="form-control" name="dia" maxlength="16"></label>
                </div>
            </details>
            <div class="d-flex align-items-center justify-content-end">
                <strong id="ld-line" class="mr-3"></strong>
                <button type="button" class="btn btn-outline-secondary mr-2" id="ld-reset">Reset line</button>
                <button type="button" class="btn btn-primary" id="ld-add">Add lens</button>
            </div>
        </fieldset>
        <div id="ld-error" tabindex="-1" class="alert alert-danger d-none" role="alert"></div>
        <div class="desk-card-wrapper p-3">
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>Lens / prescription</th><th>Source</th><th>Pairs</th><th>Pair rate</th><th>Net</th><th>Actions</th></tr></thead>
                <tbody id="ld-lines"></tbody>
            </table></div>
            <div class="form-row align-items-center">
                <label class="col-md-6">Remarks<input class="form-control" name="remarks" maxlength="1000"></label>
                <div class="col-md-6 text-right"><div id="ld-subtotal"></div><strong class="h5" id="ld-total" aria-live="polite"></strong></div>
            </div>
            <div class="d-flex flex-wrap justify-content-end">
                <button type="button" id="ld-clear" class="btn btn-outline-secondary m-1">Clear</button>
                @if($labReceiptEnabled)<button type="submit" value="print" class="btn btn-outline-primary m-1">Create &amp; Print Lab</button>@endif
                <button type="submit" class="btn btn-primary m-1">Create Order</button>
            </div>
        </div>
    </form>
    @endif
</div>
@endsection
@push('scripts')
@include('lensdesk::switch')
@if($canCreate)
<script>{!! file_get_contents(base_path('Modules/LensDesk/js/create.js')) !!}</script>
@endif
@endpush

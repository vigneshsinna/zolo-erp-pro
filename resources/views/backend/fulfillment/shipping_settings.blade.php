@extends('backend.layout.main')
@section('title', 'Shipping Label Settings')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<x-settings-command-bar active="shipping_labels">
    <a href="{{ route('packingSlip.index') }}" class="btn btn-secondary"><i class="dripicons-box"></i> Packing Slips</a>
    <button type="submit" form="shipping-settings-form" class="btn btn-primary"><i class="dripicons-checkmark"></i> Save Shipping Settings</button>
</x-settings-command-bar>

<section class="settings-workspace-view warranty-workspace-view">
    <x-success-message key="message" />
    @if($errors->any())
        <div class="alert alert-danger py-2"><ul class="mb-0 pl-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ route('fulfillment.shipping-settings.update') }}" id="shipping-settings-form">
        @csrf

        <div class="warranty-grid-2">
            <!-- Paper & Label Format -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title">
                    <span><i class="dripicons-ticket mr-1 text-primary"></i> Shipping Label Preferences</span>
                    <label class="warranty-check-item font-weight-bold">
                        <input type="checkbox" name="shipping_labels_enabled" value="1" @checked((bool) $config->shipping_labels_enabled)> Labels Active
                    </label>
                </h2>

                <div class="form-group mb-3">
                    <label>Default Courier Label Paper Format *</label>
                    <select name="default_shipping_format" class="form-control">
                        @foreach($shippingFormats as $fmtKey => $fmtLabel)
                            <option value="{{ $fmtKey }}" @selected(old('default_shipping_format', $config->default_shipping_format) === $fmtKey)>{{ $fmtLabel }}</option>
                        @endforeach
                    </select>
                    <small class="form-text text-muted">Controls default layout when opening Packing Slips, Combined Labels, or Bulk Courier Prints. Users can switch paper modes live inside preview.</small>
                </div>

                <div class="border-top pt-3 mt-1 warranty-check-stack">
                    <label class="warranty-check-item font-weight-bold">
                        <input type="checkbox" name="bulk_print_enabled" value="1" @checked((bool) ($config->bulk_print_enabled ?? false))>
                        <span>Enable Bulk Printing Add-on (select multiple bills/orders in Sales Register &amp; side panel to print Invoices, Lab Receipts, Shipping Labels, or Multi-Order Slips)</span>
                    </label>
                </div>
            </div>

            <!-- City / PIN Logistics Hub Routing -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title">
                    <span><i class="dripicons-direction mr-1 text-primary"></i> City / PIN Hub Routing Rules</span>
                    <button type="button" class="btn btn-primary btn-sm" id="add-hub-row-btn"><i class="dripicons-plus"></i> Add Hub Rule</button>
                </h2>

                <p class="small text-muted mb-3">Optional company routing table: if recipient city, address, or PIN matches <strong>Pattern</strong>, shipping labels display the configured <strong>City Label</strong> and <strong>Hub Code</strong> (for example <code>MAA</code>, <code>BLR</code>, <code>DXB</code>). Unmatched destinations automatically derive a clean city code.</p>

                <div id="shipping-hub-rows">
                    @foreach(($config->shipping_logistics_hubs_json ?? []) as $hIdx => $hub)
                        <div class="warranty-hub-row">
                            <input type="text" name="shipping_hubs[{{ $hIdx }}][pattern]" class="form-control" placeholder="Match text / PIN prefix (e.g. chennai, 600)" value="{{ $hub['pattern'] ?? '' }}">
                            <input type="text" name="shipping_hubs[{{ $hIdx }}][city_label]" class="form-control" placeholder="Display City (e.g. CHENNAI)" value="{{ $hub['city_label'] ?? '' }}">
                            <input type="text" name="shipping_hubs[{{ $hIdx }}][hub_code]" class="form-control" placeholder="Hub Code (e.g. MAA)" value="{{ $hub['hub_code'] ?? '' }}">
                            <button type="button" class="btn btn-sm btn-outline-danger remove-repeater-row"><i class="dripicons-cross"></i></button>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </form>
</section>

<script>
(function () {
    var hubContainer = document.getElementById('shipping-hub-rows');

    document.getElementById('add-hub-row-btn')?.addEventListener('click', function () {
        var idx = Date.now() + Math.floor(Math.random() * 10000);
        var div = document.createElement('div');
        div.className = 'warranty-hub-row';
        div.innerHTML =
            '<input type="text" name="shipping_hubs[' + idx + '][pattern]" class="form-control" placeholder="Match text / PIN prefix">' +
            '<input type="text" name="shipping_hubs[' + idx + '][city_label]" class="form-control" placeholder="Display City">' +
            '<input type="text" name="shipping_hubs[' + idx + '][hub_code]" class="form-control" placeholder="Hub Code">' +
            '<button type="button" class="btn btn-sm btn-outline-danger remove-repeater-row"><i class="dripicons-cross"></i></button>';
        hubContainer.appendChild(div);
    });

    document.addEventListener('click', function (e) {
        var removeBtn = e.target.closest('.remove-repeater-row');
        if (removeBtn) {
            removeBtn.closest('.warranty-hub-row')?.remove();
        }
    });
})();
</script>
@endsection

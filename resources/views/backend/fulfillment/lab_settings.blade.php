@extends('backend.layout.main')
@section('title', 'Lab / Job Receipt Settings')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<x-settings-command-bar active="lab_receipt">
    <a href="{{ route('sales.index') }}" class="btn btn-secondary"><i class="dripicons-cart"></i> Sales Desk</a>
    <button type="submit" form="lab-receipt-settings-form" class="btn btn-primary"><i class="dripicons-checkmark"></i> Save Lab Settings</button>
</x-settings-command-bar>

<section class="settings-workspace-view warranty-workspace-view">
    <x-success-message key="message" />
    @if($errors->any())
        <div class="alert alert-danger py-2"><ul class="mb-0 pl-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ route('fulfillment.lab-settings.update') }}" id="lab-receipt-settings-form">
        @csrf

        <div class="warranty-grid-2">
            <!-- Numbering & Automation -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title">
                    <span><i class="dripicons-article mr-1 text-primary"></i> Lab / Job Numbering &amp; Order Automation</span>
                    <label class="warranty-check-item font-weight-bold">
                        <input type="checkbox" name="lab_no_enabled" value="1" @checked((bool) $config->lab_no_enabled)> Feature Active
                    </label>
                </h2>

                <div class="warranty-grid-3">
                    <div class="form-group mb-3">
                        <label>Display Label</label>
                        <input type="text" id="lab-label-input" name="lab_no_label" class="form-control" value="{{ old('lab_no_label', $config->lab_no_label) }}" maxlength="40" placeholder="Leave blank for number only (e.g. 71), or enter prefix like Tray #">
                    </div>
                    <div class="form-group mb-3">
                        <label>Prefix</label>
                        <input type="text" id="lab-prefix-input" name="lab_no_prefix" class="form-control" value="{{ old('lab_no_prefix', $config->lab_no_prefix) }}" maxlength="30" placeholder="e.g. T- or blank">
                    </div>
                    <div class="form-group mb-3">
                        <label>Next Counter *</label>
                        <input type="number" id="lab-next-input" name="lab_no_next" class="form-control" value="{{ old('lab_no_next', $config->lab_no_next) }}" min="1" required>
                    </div>
                    <div class="form-group mb-3">
                        <label>Zero Padding Digits *</label>
                        <input type="number" id="lab-pad-input" name="lab_no_padding" class="form-control" value="{{ old('lab_no_padding', $config->lab_no_padding) }}" min="0" max="8" required>
                    </div>
                    <div class="form-group mb-3">
                        <label>Counter Reset Mode *</label>
                        <select name="lab_no_reset_mode" id="lab-reset-mode" class="form-control">
                            @foreach($labResetModes as $mode)
                                <option value="{{ $mode }}" @selected(old('lab_no_reset_mode', $config->lab_no_reset_mode) === $mode)>{{ ucfirst($mode) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group mb-3">
                        <label>Max Number (if Cyclic)</label>
                        <input type="number" name="lab_no_max" class="form-control" value="{{ old('lab_no_max', $config->lab_no_max) }}" min="1" placeholder="e.g. 999">
                    </div>
                </div>

                <div class="border-top pt-3 mt-1 warranty-check-stack">
                    <label class="warranty-check-item">
                        <input type="checkbox" name="lab_no_auto_on_create" value="1" @checked((bool) $config->lab_no_auto_on_create)>
                        <span>Auto-assign Job / Lab No. when creating a new Sales Order or Sales Bill</span>
                    </label>
                    <label class="warranty-check-item">
                        <input type="checkbox" name="lab_no_print_on_create" value="1" @checked((bool) ($config->lab_no_print_on_create ?? false))>
                        <span>Automatically open &amp; print Lab Receipt immediately when a new order is saved</span>
                    </label>
                    <label class="warranty-check-item">
                        <input type="checkbox" name="lab_no_auto_on_print" value="1" @checked((bool) $config->lab_no_auto_on_print)>
                        <span>Auto-assign Job / Lab No. when opening receipt if still unassigned</span>
                    </label>
                </div>
            </div>

            <!-- Print Layout & Sticker Appearance -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title">
                    <span><i class="dripicons-print mr-1 text-primary"></i> Lab Receipt Slip Formatting</span>
                </h2>

                <div class="warranty-grid-3">
                    <div class="form-group mb-3">
                        <label>Badge Print Position *</label>
                        <select name="lab_no_position" class="form-control">
                            @foreach($labPositions as $pos)
                                <option value="{{ $pos }}" @selected(old('lab_no_position', $config->lab_no_position) === $pos)>{{ ucwords(str_replace('-', ' ', $pos)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group mb-3">
                        <label>Font Size (px) *</label>
                        <input type="number" id="lab-size-input" name="lab_no_font_size" class="form-control" value="{{ old('lab_no_font_size', $config->lab_no_font_size) }}" min="11" max="36" required>
                    </div>
                    <div class="form-group mb-3">
                        <label>Ink / Text Color *</label>
                        <input type="color" id="lab-color-input" name="lab_no_color" class="form-control warranty-color-input" value="{{ old('lab_no_color', $config->lab_no_color ?: '#000000') }}">
                    </div>
                </div>

                <div class="border rounded p-3 bg-light text-center mt-2">
                    <div class="small text-muted text-uppercase font-weight-bold mb-2">Live Receipt Badge Preview</div>
                    <span class="warranty-lab-preview" id="lab-preview-badge">{{ trim(((($config->lab_no_label ?? '') !== '') ? ($config->lab_no_label . ' ') : '') . ($nextLabPreview ?: '1')) }}</span>
                </div>
            </div>
        </div>
    </form>
</section>

<script>
(function () {
    function updatePreview() {
        var label = (document.getElementById('lab-label-input')?.value || '').trim();
        var prefix = document.getElementById('lab-prefix-input')?.value || '';
        var nextVal = parseInt(document.getElementById('lab-next-input')?.value || '1', 10) || 1;
        var pad = parseInt(document.getElementById('lab-pad-input')?.value || '0', 10) || 0;
        var size = parseInt(document.getElementById('lab-size-input')?.value || '18', 10) || 18;
        var color = document.getElementById('lab-color-input')?.value || '#000000';
        var numStr = String(nextVal);
        while (numStr.length < pad) numStr = '0' + numStr;
        var badge = document.getElementById('lab-preview-badge');
        if (badge) {
            badge.textContent = (label ? label + ' ' : '') + prefix + numStr;
            badge.style.fontSize = size + 'px';
            badge.style.color = color;
        }
    }

    ['lab-label-input', 'lab-prefix-input', 'lab-next-input', 'lab-pad-input', 'lab-size-input', 'lab-color-input'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', updatePreview);
            el.addEventListener('change', updatePreview);
        }
    });
    updatePreview();
})();
</script>
@endsection

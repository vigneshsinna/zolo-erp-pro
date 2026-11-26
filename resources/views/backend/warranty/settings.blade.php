@extends('backend.layout.main')
@section('title', 'Warranty Module Settings')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<x-settings-command-bar active="warranty">
    <a href="{{ route('warranties.index') }}" class="btn btn-secondary"><i class="dripicons-list"></i> Warranty Desk</a>
    <button type="submit" form="warranty-settings-form" class="btn btn-primary"><i class="dripicons-checkmark"></i> Save Warranty Settings</button>
</x-settings-command-bar>

<section class="settings-workspace-view warranty-workspace-view">
    <x-success-message key="message" />
    @if($errors->any())
        <div class="alert alert-danger py-2"><ul class="mb-0 pl-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ route('warranty.settings.update') }}" id="warranty-settings-form">
        @csrf

        <div class="warranty-grid-2">
            <!-- Core Warranty Rules -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title">
                    <span><i class="dripicons-checkmark mr-1 text-primary"></i> Warranty Module Rules</span>
                    <label class="warranty-check-item font-weight-bold">
                        <input type="checkbox" name="warranty_enabled" value="1" @checked((bool) $config->warranty_enabled)> Module Active
                    </label>
                </h2>

                <p class="small text-muted mb-3">Common across all company profiles. Once enabled, control eligibility per category or per product without altering core accounting or stock posting.</p>

                <div class="warranty-grid-3">
                    <div class="form-group mb-3">
                        <label>Serial Number Prefix *</label>
                        <input type="text" name="serial_prefix" class="form-control" value="{{ old('serial_prefix', $config->serial_prefix) }}" maxlength="24" required>
                    </div>
                    <div class="form-group mb-3">
                        <label>Next Serial Sequence *</label>
                        <input type="number" name="serial_next_number" class="form-control" value="{{ old('serial_next_number', $config->serial_next_number) }}" min="1" required>
                    </div>
                    <div class="form-group mb-3">
                        <label>Zero Padding Digits *</label>
                        <input type="number" name="serial_padding" class="form-control" value="{{ old('serial_padding', $config->serial_padding) }}" min="0" max="10" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 form-group mb-3">
                        <label>Default Duration (Months) *</label>
                        <input type="number" name="default_warranty_months" class="form-control" value="{{ old('default_warranty_months', $config->default_warranty_months) }}" min="1" max="600" required>
                    </div>
                    <div class="col-md-8 form-group mb-3">
                        <label>Category Inheritance Policy *</label>
                        <select name="default_category_policy" class="form-control">
                            @foreach($categoryPolicies as $key => $label)
                                <option value="{{ $key }}" @selected(old('default_category_policy', $config->default_category_policy) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="border-top pt-3 mt-1 warranty-check-stack">
                    <label class="warranty-check-item">
                        <input type="checkbox" name="auto_create_on_sale" value="1" @checked((bool) $config->auto_create_on_sale)>
                        <span>Automatically issue manufacturer warranty cards when posting Sales Orders / Bills with eligible products</span>
                    </label>
                    <label class="warranty-check-item">
                        <input type="checkbox" name="require_end_user_on_warranty_sale" value="1" @checked((bool) $config->require_end_user_on_warranty_sale)>
                        <span>Require End-User (consumer / beneficiary) name on sales containing warrantable items</span>
                    </label>
                    <label class="warranty-check-item">
                        <input type="checkbox" name="allow_public_verification" value="1" @checked((bool) $config->allow_public_verification)>
                        <span>Enable public QR warranty card &amp; serial verification portal</span>
                    </label>
                </div>
            </div>

            <!-- Warranty Certificate & Optional Custom Fields -->
            <div class="warranty-section-card">
                <h2 class="warranty-section-title">
                    <span><i class="dripicons-document mr-1 text-primary"></i> Certificate Terms &amp; Custom Specs</span>
                </h2>

                <div class="form-group mb-3">
                    <label>Printed Warranty Card Terms &amp; Conditions</label>
                    <textarea name="card_terms_text" rows="5" class="form-control">{{ old('card_terms_text', $config->card_terms_text) }}</textarea>
                    <small class="form-text text-muted">Printed on official warranty certificates and shown on public QR verification pages.</small>
                </div>

                <div class="border-top pt-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
                        <strong class="small text-uppercase text-muted">Optional Industry / Product Spec Fields</strong>
                        <div class="d-flex flex-wrap">
                            @foreach($presetTemplates as $presetKey => $preset)
                                <button type="button" class="btn btn-outline-secondary btn-sm mr-1 mb-1 load-spec-preset" data-preset="{{ $presetKey }}">+ {{ $preset['label'] }}</button>
                            @endforeach
                            <button type="button" class="btn btn-primary btn-sm mb-1" id="add-spec-field-btn"><i class="dripicons-plus"></i> Add Field</button>
                        </div>
                    </div>
                    <p class="small text-muted mb-2">Custom attributes captured during order entry &amp; warranty registration (for example Device IMEI, Lens Rx Sph/Cyl/Axis, Inverter Serial). Leave empty if not needed.</p>
                    <div id="custom-spec-rows">
                        @foreach(($config->custom_spec_schema_json ?? []) as $idx => $field)
                            <div class="warranty-repeater-row">
                                <input type="text" name="custom_spec_fields[{{ $idx }}][key]" class="form-control" placeholder="field_key" value="{{ $field['key'] ?? '' }}">
                                <input type="text" name="custom_spec_fields[{{ $idx }}][label]" class="form-control" placeholder="Display Label" value="{{ $field['label'] ?? '' }}">
                                <select name="custom_spec_fields[{{ $idx }}][type]" class="form-control">
                                    <option value="text" @selected(($field['type'] ?? 'text') === 'text')>Text</option>
                                    <option value="number" @selected(($field['type'] ?? '') === 'number')>Number</option>
                                    <option value="date" @selected(($field['type'] ?? '') === 'date')>Date</option>
                                </select>
                                <input type="text" name="custom_spec_fields[{{ $idx }}][group]" class="form-control" placeholder="Group Title" value="{{ $field['group'] ?? 'Specifications' }}">
                                <button type="button" class="btn btn-sm btn-outline-danger remove-repeater-row"><i class="dripicons-cross"></i></button>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </form>
</section>

<script>
(function () {
    var presets = @json($presetTemplates);
    var specContainer = document.getElementById('custom-spec-rows');

    function addSpecRow(field) {
        var idx = Date.now() + Math.floor(Math.random() * 10000);
        var div = document.createElement('div');
        div.className = 'warranty-repeater-row';

        var keyInput = document.createElement('input');
        keyInput.type = 'text';
        keyInput.name = 'custom_spec_fields[' + idx + '][key]';
        keyInput.className = 'form-control';
        keyInput.placeholder = 'field_key';
        keyInput.value = field.key || '';

        var labelInput = document.createElement('input');
        labelInput.type = 'text';
        labelInput.name = 'custom_spec_fields[' + idx + '][label]';
        labelInput.className = 'form-control';
        labelInput.placeholder = 'Display Label';
        labelInput.value = field.label || '';

        var typeSelect = document.createElement('select');
        typeSelect.name = 'custom_spec_fields[' + idx + '][type]';
        typeSelect.className = 'form-control';
        ['text', 'number', 'date'].forEach(function (t) {
            var opt = document.createElement('option');
            opt.value = t;
            opt.textContent = t.charAt(0).toUpperCase() + t.slice(1);
            opt.selected = (field.type || 'text') === t;
            typeSelect.appendChild(opt);
        });

        var groupInput = document.createElement('input');
        groupInput.type = 'text';
        groupInput.name = 'custom_spec_fields[' + idx + '][group]';
        groupInput.className = 'form-control';
        groupInput.placeholder = 'Group Title';
        groupInput.value = field.group || 'Specifications';

        var rmBtn = document.createElement('button');
        rmBtn.type = 'button';
        rmBtn.className = 'btn btn-sm btn-outline-danger remove-repeater-row';
        rmBtn.innerHTML = '<i class="dripicons-cross"></i>';

        div.appendChild(keyInput);
        div.appendChild(labelInput);
        div.appendChild(typeSelect);
        div.appendChild(groupInput);
        div.appendChild(rmBtn);
        specContainer.appendChild(div);
    }

    document.getElementById('add-spec-field-btn')?.addEventListener('click', function () {
        addSpecRow({});
    });

    document.querySelectorAll('.load-spec-preset').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var preset = presets[btn.dataset.preset];
            if (!preset || !preset.fields) return;
            var existingKeys = Array.from(specContainer.querySelectorAll('input[name$="[key]"]')).map(function (i) { return i.value.trim(); });
            preset.fields.forEach(function (f) {
                if (existingKeys.indexOf(f.key) === -1) {
                    addSpecRow(f);
                    existingKeys.push(f.key);
                }
            });
        });
    });

    document.addEventListener('click', function (e) {
        var removeBtn = e.target.closest('.remove-repeater-row');
        if (removeBtn) {
            removeBtn.closest('.warranty-repeater-row')?.remove();
        }
    });
})();
</script>
@endsection

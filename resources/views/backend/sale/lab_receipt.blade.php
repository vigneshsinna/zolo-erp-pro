<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ ($labSettings['label'] ?? '') !== '' ? $labSettings['label'] . ' Receipt' : 'Lab Receipt' }} - {{ $lims_sale_data->reference_no }}</title>
    <style type="text/css">
        body {
            width: 320px;
            margin: 0;
            padding: 4px 6px;
            background: #ffffff;
            color: #000000;
            font-family: 'Ubuntu', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        }
        .hidden-print {
            margin-bottom: 8px;
        }
        .hidden-print-actions {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .hidden-print-actions td {
            padding: 0 3px;
            width: 50%;
        }
        .hidden-print-actions td:first-child { padding-left: 0; }
        .hidden-print-actions td:last-child { padding-right: 0; }
        .btn {
            display: block;
            width: 100%;
            box-sizing: border-box;
            padding: 7px 10px;
            text-decoration: none;
            border: none;
            border-radius: 4px;
            text-align: center;
            cursor: pointer;
            font-size: 13px;
            font-weight: 700;
            font-family: inherit;
        }
        .btn-back { background-color: #94a3b8; color: #ffffff; }
        .btn-primary { background-color: #7d287e; color: #ffffff; }
        .lab-edit-box {
            margin: 4px 0 8px 0;
            padding: 7px 8px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            background: #f8fafc;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        }
        .lab-edit-title {
            font-size: 11.5px;
            color: #374151;
            margin-bottom: 4px;
            font-weight: 700;
            line-height: 15px;
        }
        .lab-edit-row {
            display: flex;
            gap: 4px;
            align-items: center;
        }
        .lab-edit-row input {
            flex: 1;
            min-width: 0;
            padding: 4px 7px;
            font-size: 13px;
            font-weight: 700;
            border: 1px solid #9ca3af;
            border-radius: 4px;
            line-height: 18px;
        }
        .btn-save-lab {
            width: auto;
            padding: 5px 10px;
            background: #16a34a;
            color: #ffffff;
            font-size: 12px;
            line-height: 16px;
            border-radius: 4px;
        }
        .btn-auto-lab {
            width: auto;
            padding: 5px 8px;
            background: #0ea5e9;
            color: #ffffff;
            font-size: 12px;
            line-height: 16px;
            border-radius: 4px;
        }
        .qr-toggle-wrap {
            margin-top: 5px;
            font-size: 11px;
            color: #334155;
            font-family: sans-serif;
        }
        .qr-toggle-wrap label {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            font-weight: 600;
        }

        /* Compact 320px Sticker Canvas (Exact LenzBreeze Proportions) */
        #receipt-data {
            width: 100%;
            font-size: 14px;
            line-height: 20px;
            font-weight: 700;
            color: #000000;
        }
        .lab-sticker-item {
            position: relative;
            padding: 4px 0 6px 0;
            margin-bottom: 8px;
            border-bottom: 1px dashed #cbd5e1;
        }
        .lab-sticker-item:last-child {
            border-bottom: none;
            margin-bottom: 0;
        }
        .company_name {
            white-space: nowrap;
            text-overflow: ellipsis;
            overflow: hidden;
            display: block;
            max-width: 315px;
            text-transform: uppercase;
        }
        .company_name.has-top-right-lab {
            width: 100%;
            box-sizing: border-box;
            padding-right: 62px;
        }
        table.table-data {
            width: 100%;
            border-collapse: collapse;
        }
        table.table-data tr {
            border-bottom: 1px dotted #d1d5db;
        }
        table.table-data tr:last-child {
            border-bottom: none;
        }
        table.table-data td,
        table.table-data th {
            padding: 3px 0;
            vertical-align: top;
        }
        .rx-gap { margin: 0 8px; }
        .rx-eye { margin-left: 6px; }
        #receipt-data .lab-no-mark {
            font-weight: 800 !important;
            line-height: 1 !important;
            text-transform: none !important;
        }
        .warranty-qr-row {
            margin-top: 3px;
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 10px;
            font-weight: 600;
        }
        .warranty-qr-row img {
            width: 38px;
            height: 38px;
            image-rendering: pixelated;
        }

        @media print {
            html, body {
                width: 320px !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
            }
            .hidden-print {
                display: none !important;
            }
            @page {
                size: 100mm auto;
                margin: 0mm 3mm;
            }
            #receipt-data, #receipt-data * {
                font-size: 12px;
                line-height: 17px;
            }
            table.table-data td,
            table.table-data th {
                padding: 0 !important;
            }
            #receipt-data .lab-sticker-item {
                position: relative;
                display: block;
                break-inside: avoid;
                page-break-inside: avoid;
                min-height: 24mm;
                padding: 1.5mm 0 1mm 0;
                margin: 0 !important;
                border-bottom: none !important;
            }
            #receipt-data table.table-data {
                margin: 0 !important;
                width: 100%;
            }
        }
    </style>
</head>
<body>
@php
    $labPos = $labSettings['position'] ?? 'top-right';
    $labLabel = trim((string) ($labSettings['label'] ?? ''));
    $labFontSize = (int) ($labSettings['font_size'] ?? 18);
    $labColor = $labSettings['color'] ?? '#000000';
    $labNoVal = trim((string) ($lims_sale_data->lab_no ?? ''));
    $labDisplayText = $labNoVal !== '' ? ($labLabel !== '' ? ($labLabel . ' ' . $labNoVal) : $labNoVal) : '';
    $labMarkStyle = "font-size: {$labFontSize}px !important; color: {$labColor} !important; font-weight: 800 !important;";
    $warrantyActive = \Illuminate\Support\Facades\Schema::hasTable('company_warranty_settings')
        && app(\App\Services\Warranty\WarrantySettingsService::class)->isWarrantyEnabled($context);
    $isOrderSource = !empty($isOrderSource);

    $custOrderNo = trim((string) ($lims_sale_data->customer_order_no ?? ''));
    if ($custOrderNo === '' && !empty($lims_sale_data->sale_note)) {
        if (preg_match('/Order No[.:]?\s*(\S+)/i', (string) $lims_sale_data->sale_note, $matches)) {
            $custOrderNo = trim((string) $matches[1]);
        }
    }
    $endUserName = trim((string) ($lims_sale_data->end_user_name ?? ''));
    $custOrdParts = array_filter([$custOrderNo, ($endUserName !== '' && stripos($custOrderNo, $endUserName) === false) ? $endUserName : '']);
    $custOrdDisplay = implode(' · ', $custOrdParts);

    $custCityOrPlace = trim((string) ($lims_customer_data->place ?? $lims_customer_data->city ?? ''));
    $customerTitle = ($lims_customer_data->name ?? 'Walk-In') . ($custCityOrPlace !== '' ? ' (' . $custCityOrPlace . ')' : '');
    $orderNoText = $lims_sale_data->order_no ?? $lims_sale_data->reference_no ?? '';
    $dateFormat = !empty($general_setting?->date_format) ? $general_setting->date_format : 'd-m-Y';
    $createdAt = $lims_sale_data->created_at ?? null;
    $dateText = $createdAt
        ? date($dateFormat, is_string($createdAt) ? strtotime($createdAt) : $createdAt->timestamp)
        : date($dateFormat);
@endphp

<div class="hidden-print">
    <table class="hidden-print-actions">
        <tr>
            <td><a href="{{ route('sales.index', $isOrderSource ? ['orders' => 1] : []) }}" class="btn btn-back">&larr; Back</a></td>
            <td><button type="button" id="lab-receipt-print-btn" class="btn btn-primary">Print</button></td>
        </tr>
    </table>
    <div class="lab-edit-box">
        <div class="lab-edit-title">
            Lab / Tray No.
            <span id="lab-no-save-status" style="font-weight: 600; margin-left: 6px; font-size: 11px;"></span>
        </div>
        <div class="lab-edit-row">
            <input type="text" id="lab-no-input" value="{{ $labNoVal }}" placeholder="Enter or Auto" maxlength="64">
            <button type="button" id="lab-no-save-btn" class="btn btn-save-lab">Save</button>
            <button type="button" id="lab-no-auto-btn" class="btn btn-auto-lab" title="Assign next lab number">Auto</button>
        </div>
        @if($warrantyActive)
        <div class="qr-toggle-wrap">
            <label>
                <input type="checkbox" id="toggle-warranty-qr"> Show Warranty QR on eligible items
            </label>
        </div>
        @endif
    </div>
</div>

<div id="receipt-data">
    @foreach($lims_product_sale_data as $item)
        @php
            $product = $item->product;
            $lineWarranty = $warrantiesByLine->get($item->id);
            $isEligible = $lineWarranty !== null
                || ($product && $eligibilitySvc->resolveForProduct($product, $context)['eligible']);
            $qrPayload = $lineWarranty
                ? $warrantySvc->publicVerifyUrl($lineWarranty)
                : ($lims_sale_data->reference_no . '-' . $item->id);
            $hasRx = ($item->sph !== null && $item->sph !== '')
                || ($item->cyl !== null && $item->cyl !== '')
                || ($item->axis !== null && $item->axis !== '')
                || ($item->addition !== null && $item->addition !== '')
                || !empty($item->lr);
            $typeLabel = $product?->productType?->name ?: ($product?->name ?? 'Item');
        @endphp

        <div class="lab-sticker-item">
            @if($labPos === 'top-right')
                <div class="lab-no-container" style="position: absolute; top: 0; right: 2px; z-index: 2; {{ $labDisplayText === '' ? 'display:none;' : '' }}">
                    <span class="lab-no-mark lab-no-display" style="{{ $labMarkStyle }}">{{ $labDisplayText }}</span>
                </div>
            @endif

            <table class="table-data">
                <tbody>
                    <tr>
                        <td colspan="3">
                            <div class="company_name {{ ($labPos === 'top-right' && $labDisplayText !== '') ? 'has-top-right-lab' : '' }}">
                                {{ $customerTitle }}
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2">Ord No. {{ $orderNoText }}</td>
                        <td style="text-align: right; white-space: nowrap;">
                            Dt. {{ $dateText }}
                            @if($labPos === 'header-date')
                                <span class="lab-no-container" style="margin-left: 6px; {{ $labDisplayText === '' ? 'display:none;' : '' }}">
                                    <span class="lab-no-mark lab-no-display" style="{{ $labMarkStyle }}">{{ $labDisplayText }}</span>
                                </span>
                            @endif
                        </td>
                    </tr>
                    @if($custOrdDisplay !== '')
                    <tr>
                        <td colspan="3">Cust Ord No. {{ $custOrdDisplay }}</td>
                    </tr>
                    @endif
                    @if($hasRx)
                    <tr>
                        <td colspan="3">
                            <span>SPH: {{ $item->sph ?? '0.00' }}</span>
                            <span class="rx-gap">CYL: {{ $item->cyl ?? '0.00' }}</span>
                            <span>AXIS: {{ $item->axis ?? '—' }}</span>
                            @if(!empty($item->lr))
                                <span class="rx-eye">{{ strtoupper(trim((string) $item->lr)) }}</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td colspan="3">
                            <span>TYPE: {{ $typeLabel }}</span>
                            @if($item->addition !== null && $item->addition !== '')
                                <span class="rx-eye">ADD: {{ $item->addition }}</span>
                            @endif
                            @if(!empty($item->base))
                                <span class="rx-eye">BASE: {{ $item->base }}</span>
                            @endif
                            @if(!empty($item->dia))
                                <span class="rx-eye">DIA: {{ $item->dia }}</span>
                            @endif
                        </td>
                    </tr>
                    @else
                    <tr>
                        <td colspan="3">
                            <span>ITEM: {{ $product->name ?? 'Item' }}</span>
                            <span class="rx-gap">QTY: {{ (float) ($item->qty ?? 1) }}</span>
                            @if(!empty($item->imei_number))
                                <span class="rx-eye">SN: {{ $item->imei_number }}</span>
                            @endif
                        </td>
                    </tr>
                    @if($product?->productType?->name || $lineWarranty)
                    <tr>
                        <td colspan="3">
                            <span>TYPE: {{ $typeLabel }}</span>
                            @if($lineWarranty)
                                <span class="rx-eye">WRN: {{ $lineWarranty->serial_number }}</span>
                            @endif
                        </td>
                    </tr>
                    @endif
                    @endif
                </tbody>
            </table>

            @if($warrantyActive && $isEligible)
                <div class="warranty-qr-row" style="display: none;">
                    <img src="data:image/png;base64,{{ \DNS2D::getBarcodePNG($qrPayload, 'QRCODE', 3, 3) }}" alt="Warranty QR">
                    <div>
                        @if($lineWarranty)
                            <div>WRN: {{ $lineWarranty->serial_number }}</div>
                        @endif
                        <div>Scan for warranty</div>
                    </div>
                </div>
            @endif

            @if(in_array($labPos, ['bottom-right', 'bottom-left'], true))
                <div class="lab-no-container" style="text-align: {{ $labPos === 'bottom-left' ? 'left' : 'right' }}; padding: 1px 2px 0 2px; line-height: 1; {{ $labDisplayText === '' ? 'display:none;' : '' }}">
                    <span class="lab-no-mark lab-no-display" style="{{ $labMarkStyle }}">{{ $labDisplayText }}</span>
                </div>
            @endif
        </div>
    @endforeach
</div>

<script type="text/javascript">
(function () {
    var labInput = document.getElementById('lab-no-input');
    var saveBtn = document.getElementById('lab-no-save-btn');
    var autoBtn = document.getElementById('lab-no-auto-btn');
    var printBtn = document.getElementById('lab-receipt-print-btn');
    var statusEl = document.getElementById('lab-no-save-status');
    var labelPrefix = @json($labLabel);
    var isTopRight = @json($labPos === 'top-right');
    var lastSavedVal = @json($labNoVal);
    var updateUrl = @json(route('sale.lab_no.update', $lims_sale_data->id) . ($isOrderSource ? '?order=1' : ''));
    var autoPrintOnLoad = @json(!empty($autoPrint) || request()->boolean('autoprint'));
    var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

    function renderLive(val) {
        var clean = (val || '').trim();
        var fullText = clean !== '' ? (labelPrefix ? (labelPrefix + ' ' + clean) : clean) : '';
        document.querySelectorAll('.lab-no-display').forEach(function (el) { el.textContent = fullText; });
        document.querySelectorAll('.lab-no-container').forEach(function (el) { el.style.display = fullText !== '' ? '' : 'none'; });
        if (isTopRight) {
            document.querySelectorAll('.company_name').forEach(function (el) { el.classList.toggle('has-top-right-lab', fullText !== ''); });
        }
    }

    function setStatus(msg, isError) {
        if (!statusEl) return;
        statusEl.textContent = msg;
        statusEl.style.color = isError ? '#dc2626' : '#16a34a';
    }

    function persist(payload, cb) {
        setStatus('Saving...', false);
        fetch(updateUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(payload)
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && data.success) {
                lastSavedVal = (data.lab_no || '').trim();
                if (labInput) labInput.value = lastSavedVal;
                renderLive(lastSavedVal);
                setStatus(payload.action === 'auto' ? 'Auto-assigned!' : 'Saved!', false);
                if (typeof cb === 'function') cb();
            } else {
                setStatus((data && data.message) || 'Failed', true);
            }
        })
        .catch(function () {
            setStatus('Network error', true);
        });
    }

    if (labInput) {
        labInput.addEventListener('input', function () {
            renderLive(labInput.value);
            var isDirty = (labInput.value || '').trim() !== lastSavedVal;
            setStatus(isDirty ? '(unsaved)' : '', isDirty);
        });
        labInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                persist({ lab_no: labInput.value });
            }
        });
    }
    if (saveBtn) {
        saveBtn.addEventListener('click', function () { persist({ lab_no: labInput ? labInput.value : '' }); });
    }
    if (autoBtn) {
        autoBtn.addEventListener('click', function () { persist({ action: 'auto' }); });
    }
    if (printBtn) {
        printBtn.addEventListener('click', function () {
            var cur = labInput ? (labInput.value || '').trim() : lastSavedVal;
            if (cur !== lastSavedVal) {
                persist({ lab_no: cur }, function () { window.print(); });
            } else {
                window.print();
            }
        });
    }
    document.getElementById('toggle-warranty-qr')?.addEventListener('change', function () {
        var visible = this.checked;
        document.querySelectorAll('.warranty-qr-row').forEach(function (el) {
            el.style.display = visible ? 'flex' : 'none';
        });
    });

    if (autoPrintOnLoad) {
        window.addEventListener('load', function () {
            setTimeout(function () { window.print(); }, 180);
        });
    }
})();
</script>
</body>
</html>

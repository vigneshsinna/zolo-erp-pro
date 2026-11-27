<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bulk {{ ($labSettings['label'] ?? '') !== '' ? $labSettings['label'] . ' Receipts' : 'Lab Receipts' }} ({{ count($receiptEntries) }})</title>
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
        .btn-primary { background-color: #0284c7; color: #ffffff; }
        .bulk-count-banner {
            font-size: 11px;
            font-weight: 700;
            color: #334155;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 4px 8px;
            text-align: center;
        }
        .receipt-batch-group {
            font-size: 14px;
            line-height: 20px;
            font-weight: 700;
            color: #000000;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 2px dashed #94a3b8;
            page-break-after: always;
            break-after: page;
        }
        .receipt-batch-group:last-child {
            border-bottom: none;
            page-break-after: auto;
            break-after: auto;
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
        table.table-data { width: 100%; border-collapse: collapse; }
        table.table-data tr { border-bottom: 1px dotted #d1d5db; }
        table.table-data tr:last-child { border-bottom: none; }
        table.table-data td, table.table-data th { padding: 3px 0; vertical-align: top; }
        .rx-gap { margin: 0 8px; }
        .rx-eye { margin-left: 6px; }
        .lab-no-mark { font-weight: 800 !important; line-height: 1 !important; text-transform: none !important; }
        @media print {
            html, body {
                width: 320px !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
            }
            .hidden-print { display: none !important; }
            @page { size: 100mm auto; margin: 0mm 3mm; }
            .receipt-batch-group {
                margin: 0 !important;
                padding: 0 !important;
                border-bottom: none !important;
            }
            .receipt-batch-group, .receipt-batch-group * {
                font-size: 12px;
                line-height: 17px;
            }
            table.table-data td, table.table-data th { padding: 0 !important; }
            .lab-sticker-item {
                position: relative;
                display: block;
                break-inside: avoid;
                page-break-inside: avoid;
                min-height: 24mm;
                padding: 1.5mm 0 1mm 0;
                margin: 0 !important;
                border-bottom: none !important;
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
    $labMarkStyle = "font-size: {$labFontSize}px !important; color: {$labColor} !important; font-weight: 800 !important;";
    $dateFormat = !empty($general_setting?->date_format) ? $general_setting->date_format : 'd-m-Y';
@endphp

<div class="hidden-print">
    <table class="hidden-print-actions">
        <tr>
            <td><a href="{{ route('sales.index', ['view' => 'orders']) }}" class="btn btn-back">&larr; Back</a></td>
            <td><button type="button" onclick="window.print()" class="btn btn-primary">Print All ({{ count($receiptEntries) }})</button></td>
        </tr>
    </table>
    <div class="bulk-count-banner">
        Bulk Lab Receipts: {{ count($receiptEntries) }} selected bill(s)
    </div>
</div>

@foreach($receiptEntries as $entry)
    @php
        $lims_sale_data = $entry['sale'];
        $lims_customer_data = $entry['customer'];
        $warrantiesByLine = $entry['warrantiesByLine'];
        $labNoVal = trim((string) ($lims_sale_data->lab_no ?? ''));
        $labDisplayText = $labNoVal !== '' ? ($labLabel !== '' ? ($labLabel . ' ' . $labNoVal) : $labNoVal) : '';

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
        $createdAt = $lims_sale_data->created_at ?? null;
        $dateText = $createdAt
            ? date($dateFormat, is_string($createdAt) ? strtotime($createdAt) : $createdAt->timestamp)
            : date($dateFormat);
    @endphp
    <div class="receipt-batch-group">
        @foreach($entry['items'] as $item)
            @php
                $product = $item->product;
                $lineWarranty = $warrantiesByLine->get($item->id);
                $hasRx = ($item->sph !== null && $item->sph !== '')
                    || ($item->cyl !== null && $item->cyl !== '')
                    || ($item->axis !== null && $item->axis !== '')
                    || ($item->addition !== null && $item->addition !== '')
                    || !empty($item->lr);
                $typeLabel = $product?->productType?->name ?: ($product?->name ?? 'Item');
            @endphp
            <div class="lab-sticker-item">
                @if($labPos === 'top-right' && $labDisplayText !== '')
                    <div class="lab-no-container" style="position: absolute; top: 0; right: 2px; z-index: 2;">
                        <span class="lab-no-mark" style="{{ $labMarkStyle }}">{{ $labDisplayText }}</span>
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
                                @if($labPos === 'header-date' && $labDisplayText !== '')
                                    <span style="margin-left: 6px;"><span class="lab-no-mark" style="{{ $labMarkStyle }}">{{ $labDisplayText }}</span></span>
                                @endif
                            </td>
                        </tr>
                        @if($custOrdDisplay !== '')
                        <tr><td colspan="3">Cust Ord No. {{ $custOrdDisplay }}</td></tr>
                        @endif
                        @if($hasRx)
                        <tr>
                            <td colspan="3">
                                <span>SPH: {{ $item->sph ?? '0.00' }}</span>
                                <span class="rx-gap">CYL: {{ $item->cyl ?? '0.00' }}</span>
                                <span>AXIS: {{ $item->axis ?? '—' }}</span>
                                @if(!empty($item->lr))<span class="rx-eye">{{ strtoupper(trim((string) $item->lr)) }}</span>@endif
                            </td>
                        </tr>
                        <tr>
                            <td colspan="3">
                                <span>TYPE: {{ $typeLabel }}</span>
                                @if($item->addition !== null && $item->addition !== '')<span class="rx-eye">ADD: {{ $item->addition }}</span>@endif
                                @if(!empty($item->base))<span class="rx-eye">BASE: {{ $item->base }}</span>@endif
                                @if(!empty($item->dia))<span class="rx-eye">DIA: {{ $item->dia }}</span>@endif
                            </td>
                        </tr>
                        @else
                        <tr>
                            <td colspan="3">
                                <span>ITEM: {{ $product->name ?? 'Item' }}</span>
                                <span class="rx-gap">QTY: {{ (float) ($item->qty ?? 1) }}</span>
                                @if(!empty($item->imei_number))<span class="rx-eye">SN: {{ $item->imei_number }}</span>@endif
                            </td>
                        </tr>
                        @if($product?->productType?->name || $lineWarranty)
                        <tr>
                            <td colspan="3">
                                <span>TYPE: {{ $typeLabel }}</span>
                                @if($lineWarranty)<span class="rx-eye">WRN: {{ $lineWarranty->serial_number }}</span>@endif
                            </td>
                        </tr>
                        @endif
                        @endif
                    </tbody>
                </table>
                @if(in_array($labPos, ['bottom-right', 'bottom-left'], true) && $labDisplayText !== '')
                    <div style="text-align: {{ $labPos === 'bottom-left' ? 'left' : 'right' }}; padding: 1px 2px 0 2px; line-height: 1;">
                        <span class="lab-no-mark" style="{{ $labMarkStyle }}">{{ $labDisplayText }}</span>
                    </div>
                @endif
            </div>
        @endforeach
    </div>
@endforeach

@if(!empty($autoPrint))
<script>
window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 180); });
</script>
@endif
</body>
</html>

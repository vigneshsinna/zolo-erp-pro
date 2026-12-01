<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bulk Invoices ({{ count($renderedInvoices) }}) - {{ $company->trade_name ?: $company->legal_name }}</title>
    <style>
        @page { size: A4; margin: 8mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e2e8f0; color: #000; font: 10px/1.35 "DejaVu Sans", Arial, Helvetica, sans-serif; }
        .bulk-toolbar {
            position: sticky;
            top: 0;
            z-index: 20;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 18px;
            background: #0f172a;
            color: #ffffff;
            border-bottom: 1px solid #334155;
        }
        .bulk-toolbar-title { font-size: 13px; font-weight: 700; }
        .bulk-toolbar-actions { display: flex; gap: 8px; }
        .bulk-btn {
            display: inline-block;
            padding: 7px 14px;
            border-radius: 5px;
            border: 1px solid #475569;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            color: #ffffff;
            background: #1e293b;
        }
        .bulk-btn-primary {
            background: #0284c7;
            border-color: #0284c7;
        }
        .bulk-invoice-doc {
            background: #ffffff;
            width: 204mm;
            margin: 14px auto;
            padding: 6px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.14);
            page-break-after: always;
            break-after: page;
        }
        .bulk-invoice-doc:last-child {
            page-break-after: auto;
            break-after: auto;
        }
        .sheet { width: 194mm; margin: 8px auto; position: relative; }
        .copy { page-break-after: always; } .copy:last-child { page-break-after: auto; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 2px 4px; vertical-align: top; }
        .box { border: 1px solid #000; }
        .box > tbody > tr > td, .box > thead > tr > th, .box > tbody > tr > th { border: 1px solid #000; }
        .top td { border: 0; padding: 1px 0 3px; font-size: 10px; }
        .title { text-align: center; font-size: 13px; font-weight: bold; letter-spacing: .5px; text-transform: uppercase; text-decoration: underline; }
        .company { text-align: center; padding: 5px 6px; }
        .company h1 { margin: 0 0 2px; font-size: 18px; text-transform: uppercase; }
        .company p { margin: 0; }
        .letterhead td { border: 0; vertical-align: middle; }
        .letterhead td.logo { width: 30mm; padding: 4px 6px; }
        .letterhead td.logo img { max-width: 28mm; max-height: 18mm; }
        .label { font-weight: bold; text-decoration: underline; }
        .party-name { font-size: 12px; font-weight: bold; text-transform: uppercase; }
        .meta td { border: 0; padding: 1px 3px; }
        .meta td.k { width: 34%; white-space: nowrap; }
        .meta td.v { font-weight: bold; }
        .meta td.sep { width: 8px; padding: 1px 0; }
        .items th { font-size: 9.5px; background: #f2f2f2; text-align: center; }
        .items td { border-top: 0 !important; border-bottom: 0 !important; }
        .items tfoot td { border-top: 1px solid #000 !important; font-weight: bold; }
        .items thead { display: table-header-group; }
        .items tr { page-break-inside: avoid; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .c { text-align: center; }
        .totals td { border: 0; padding: 1px 4px; }
        .totals tr.grand td { border-top: 1px solid #000; border-bottom: 1px solid #000; font-weight: bold; font-size: 11px; padding: 3px 4px; }
        .words { font-weight: bold; font-style: italic; }
        .sign { text-align: right; padding-top: 22px; font-weight: bold; }
        .small { font-size: 9px; color: #333; }
        .rx { font-size: 8.5px; color: #222; }
        .watermark { position: fixed; top: 44%; left: 14%; font-size: 54px; font-weight: bold; color: rgba(180,0,0,.18); transform: rotate(-28deg); border: 4px solid rgba(180,0,0,.18); padding: 6px 18px; }
        @media print {
            body { background: #fff; }
            .bulk-toolbar { display: none !important; }
            .bulk-invoice-doc {
                width: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
            .sheet { margin: 0; width: 100%; }
        }
    </style>
</head>
<body>
    <div class="bulk-toolbar">
        <div class="bulk-toolbar-title">
            {{ $company->trade_name ?: $company->legal_name }} &middot; Bulk Invoice Print ({{ count($renderedInvoices) }} documents)
        </div>
        <div class="bulk-toolbar-actions">
            <a href="{{ route('sales.index', ['view' => 'orders']) }}" class="bulk-btn">&larr; Back to Sales Register</a>
            <button type="button" onclick="window.print()" class="bulk-btn bulk-btn-primary">Print All ({{ count($renderedInvoices) }})</button>
        </div>
    </div>

    @foreach($renderedInvoices as $inv)
        <div class="bulk-invoice-doc" data-sale-id="{{ $inv['id'] }}" data-ref="{{ $inv['reference_no'] }}">
            {!! $inv['body_html'] !!}
        </div>
    @endforeach

    @if(!empty($autoPrint))
    <script>
        window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 200); });
    </script>
    @endif
</body>
</html>

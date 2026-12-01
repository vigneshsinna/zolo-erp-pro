<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Address Sticker - {{ $lims_sale_data->reference_no }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { width: 340px; margin: 0 auto; font-family: Arial, Helvetica, sans-serif; color: #0f172a; padding: 10px; background: #f8fafc; }
        .hidden-print { display: flex; gap: 8px; margin-bottom: 10px; }
        .btn { flex: 1; padding: 8px; border: none; border-radius: 5px; font-weight: 700; text-align: center; text-decoration: none; cursor: pointer; font-size: 12px; }
        .btn-back { background: #475569; color: #fff; }
        .btn-print { background: #0f766e; color: #fff; }
        .sticker-box { background: #fff; border: 2px solid #0f172a; border-radius: 6px; padding: 10px 12px; }
        .to-label { font-size: 10px; text-transform: uppercase; letter-spacing: 0.8px; color: #475569; font-weight: 700; }
        .recipient-name { font-size: 17px; font-weight: 900; text-transform: uppercase; margin: 3px 0 5px; line-height: 1.2; }
        .recipient-addr { font-size: 13px; line-height: 1.35; margin-bottom: 6px; }
        .recipient-phone { font-size: 14px; font-weight: 800; }
        .enduser-note { font-size: 11px; margin-top: 6px; padding-top: 5px; border-top: 1px dashed #cbd5e1; color: #334155; }
        .from-footer { margin-top: 8px; padding-top: 6px; border-top: 1.5px solid #0f172a; font-size: 11px; display: flex; justify-content: space-between; gap: 8px; }
        @media print {
            body { width: 100%; background: #fff; padding: 0; margin: 0; }
            .hidden-print { display: none !important; }
            .sticker-box { border: 1.5px solid #000; border-radius: 0; }
            @page { size: 100mm auto; margin: 2mm 3mm; }
        }
    </style>
</head>
<body>
    @php
        $toName = $lims_sale_data->shipping_name ?: ($lims_customer_data?->name ?: 'Recipient');
        $toAddress = $lims_sale_data->shipping_address ?: ($lims_customer_data?->address ?: '');
        $toCityPin = trim(implode(' - ', array_filter([
            $lims_sale_data->shipping_city ?: ($lims_customer_data?->city ?? ''),
            $lims_sale_data->shipping_zip ?: ($lims_customer_data?->postal_code ?? ''),
        ])));
        $toPhone = $lims_sale_data->shipping_phone ?: ($lims_customer_data?->phone_number ?: '');
        $fromName = $company ? ($company->trade_name ?: $company->legal_name) : ($lims_sale_data->warehouse?->name ?? 'Sender');
    @endphp

    <div class="hidden-print">
        <a href="{{ route('sales.index') }}" class="btn btn-back">&larr; Back</a>
        <button type="button" onclick="window.print()" class="btn btn-print">Print Address Label</button>
    </div>

    <div class="sticker-box">
        <div class="to-label">Ship To</div>
        <div class="recipient-name">{{ $toName }}</div>
        @if($toAddress)
            <div class="recipient-addr">{{ $toAddress }}</div>
        @endif
        @if($toCityPin)
            <div class="recipient-addr font-weight-bold"><strong>{{ $toCityPin }}</strong></div>
        @endif
        @if($toPhone)
            <div class="recipient-phone">Ph: {{ $toPhone }}</div>
        @endif

        @if(!empty($lims_sale_data->end_user_name))
            <div class="enduser-note">
                <strong>End-User Ref:</strong> {{ $lims_sale_data->end_user_name }}
                @if(!empty($lims_sale_data->customer_order_no)) &bull; Cust Ord: {{ $lims_sale_data->customer_order_no }} @endif
            </div>
        @endif

        <div class="from-footer">
            <div>
                <strong>From:</strong> {{ $fromName }}
                @if($company?->phone) ({{ $company->phone }}) @endif
            </div>
            <div><strong>Ref:</strong> {{ $lims_sale_data->reference_no }}</div>
        </div>
    </div>
</body>
</html>

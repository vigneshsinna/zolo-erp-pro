<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Warranty Certificate - {{ $warranty->serial_number }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; color: #0f172a; background: #f1f5f9; padding: 20px; }
        .no-print { max-width: 780px; margin: 0 auto 12px; display: flex; justify-content: space-between; align-items: center; }
        .btn { padding: 8px 16px; border-radius: 6px; border: none; cursor: pointer; font-weight: 700; text-decoration: none; font-size: 13px; }
        .btn-back { background: #475569; color: #fff; }
        .btn-print { background: #0f766e; color: #fff; }
        .cert-sheet { max-width: 780px; margin: 0 auto; background: #fff; border: 2px solid #0f172a; border-radius: 10px; padding: 22px 26px; }
        .cert-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0f172a; padding-bottom: 14px; margin-bottom: 16px; }
        .brand-left { display: flex; align-items: center; gap: 14px; }
        .brand-logo { max-height: 52px; max-width: 140px; object-fit: contain; }
        .brand-title { font-size: 20px; font-weight: 800; text-transform: uppercase; }
        .brand-sub { font-size: 11px; color: #475569; margin-top: 2px; }
        .cert-badge { text-align: right; }
        .cert-badge h2 { font-size: 15px; text-transform: uppercase; letter-spacing: 0.8px; color: #0f766e; }
        .serial-box { font-family: monospace; font-size: 17px; font-weight: 800; margin-top: 4px; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
        .info-panel { border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px 12px; }
        .info-panel h3 { font-size: 11px; text-transform: uppercase; color: #475569; letter-spacing: 0.6px; margin-bottom: 6px; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; }
        .kv { display: flex; justify-content: space-between; font-size: 12px; padding: 2px 0; }
        .kv strong { color: #334155; }
        .specs-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; font-size: 12px; }
        .specs-table th, .specs-table td { border: 1px solid #cbd5e1; padding: 5px 8px; text-align: left; }
        .specs-table th { background: #f8fafc; font-weight: 700; width: 32%; }
        .cert-footer { display: flex; justify-content: space-between; align-items: flex-end; border-top: 1px dashed #94a3b8; padding-top: 12px; margin-top: 10px; gap: 16px; }
        .terms { font-size: 10.5px; color: #475569; line-height: 1.45; white-space: pre-line; flex: 1; }
        .qr-box { text-align: center; }
        .qr-box img { width: 78px; height: 78px; }
        .qr-cap { font-size: 9px; color: #475569; margin-top: 2px; }
        @media print {
            body { background: #fff; padding: 0; }
            .no-print { display: none; }
            .cert-sheet { border-width: 1.5px; max-width: 100%; }
            @page { size: A4 portrait; margin: 12mm; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <a href="{{ route('warranties.show', $warranty->id) }}" class="btn btn-back">&larr; Back to Warranty</a>
        <button type="button" onclick="window.print()" class="btn btn-print">Print Certificate</button>
    </div>

    <div class="cert-sheet">
        <div class="cert-header">
            <div class="brand-left">
                @if($company->logo && is_file(public_path($company->logo)))
                    <img src="{{ asset($company->logo) }}" alt="{{ $company->trade_name ?: $company->legal_name }}" class="brand-logo">
                @endif
                <div>
                    <div class="brand-title">{{ $company->trade_name ?: $company->legal_name }}</div>
                    <div class="brand-sub">{{ trim(implode(' | ', array_filter([$company->address, $company->city, $company->phone]))) }}</div>
                </div>
            </div>
            <div class="cert-badge">
                <h2>Manufacturer Warranty</h2>
                <div class="serial-box">{{ $warranty->serial_number }}</div>
            </div>
        </div>

        <div class="grid-2">
            <div class="info-panel">
                <h3>End User (Beneficiary)</h3>
                <div class="kv"><span>Name:</span><strong>{{ $warranty->end_user_name }}</strong></div>
                <div class="kv"><span>Phone:</span><strong>{{ $warranty->end_user_phone ?: '—' }}</strong></div>
                <div class="kv"><span>Address:</span><strong>{{ $warranty->end_user_address ?: '—' }}</strong></div>
                <div class="kv"><span>Sold By (Retailer):</span><strong>{{ $warranty->retailer_display_name }}</strong></div>
            </div>
            <div class="info-panel">
                <h3>Coverage Summary</h3>
                <div class="kv"><span>Product:</span><strong>{{ $warranty->product_name }}</strong></div>
                <div class="kv"><span>Order Ref:</span><strong>{{ $warranty->sale_order_no ?: '—' }}</strong></div>
                <div class="kv"><span>Purchase Date:</span><strong>{{ $warranty->purchase_date?->format('d-M-Y') }}</strong></div>
                <div class="kv"><span>Valid Until:</span><strong>{{ $warranty->expiry_date?->format('d-M-Y') }} ({{ $warranty->warranty_months }} mo)</strong></div>
            </div>
        </div>

        @if(!empty($warranty->specs_json))
        <table class="specs-table">
            <thead>
                <tr><th colspan="2">Product / Technical Specifications</th></tr>
            </thead>
            <tbody>
                @foreach($warranty->specs_json as $k => $v)
                <tr>
                    <th>{{ ucwords(str_replace('_', ' ', (string) $k)) }}</th>
                    <td>{{ is_scalar($v) ? $v : json_encode($v) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif

        <div class="cert-footer">
            <div class="terms">
                <strong>Terms &amp; Conditions:</strong><br>{{ $config->card_terms_text ?: 'Valid against manufacturing defects within the stated coverage period.' }}
            </div>
            <div class="qr-box">
                <img src="data:image/png;base64,{{ \DNS2D::getBarcodePNG($verifyUrl, 'QRCODE') }}" alt="Verify QR">
                <div class="qr-cap">Scan to Verify</div>
            </div>
        </div>
    </div>
</body>
</html>

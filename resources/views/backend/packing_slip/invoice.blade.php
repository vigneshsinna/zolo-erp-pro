@php
    $general_setting = $general_setting
        ?? (\Illuminate\Support\Facades\Schema::hasTable('general_settings') ? \App\Models\GeneralSetting::latest()->first() : null);
    $companyName = ($company->trade_name ?? null) ?: ($company->legal_name ?? ($general_setting->site_title ?? config('app.name', 'Enterprise ERP')));
    $logoUrl = $companyLogoUrl ?? '';
    $currency = $currencySymbol ?? '₹';
    $labLabel = trim((string) ($warrantySettings->lab_no_label ?? '')) ?: 'Job / Lab No.';
    $defaultFrontendMode = $defaultPaperMode ?? 'a6';
    $explicitPaperMode = $requestedPaperMode ?? '';

    if (!function_exists('zoloRenderCode128')) {
        function zoloRenderCode128($code, $w = 1.25, $h = 22) {
            $val = trim((string) $code);
            if ($val === '') $val = 'SLIP000';
            $safeVal = preg_replace('/[^\x20-\x7E]/', '', $val) ?: 'SLIP000';
            try {
                return \DNS1D::getBarcodeSVG($safeVal, 'C128', $w, $h);
            } catch (\Throwable $e) {
                try {
                    return '<img src="data:image/png;base64,' . \DNS1D::getBarcodePNG($safeVal, 'C128', $w, $h) . '" alt="' . e($safeVal) . '">';
                } catch (\Throwable $e2) {
                    return '<span class="barcode-fallback">' . e($safeVal) . '</span>';
                }
            }
        }
    }

    if (!function_exists('zoloRenderQrPngDataUri')) {
        function zoloRenderQrPngDataUri(string $payload): string {
            try {
                $b64 = \DNS2D::getBarcodePNG($payload, 'QRCODE', 4, 4);
                return $b64 ? ('data:image/png;base64,' . $b64) : '';
            } catch (\Throwable $e) {
                return '';
            }
        }
    }

    if (!function_exists('zoloBuildPackingSlipCardData')) {
        function zoloBuildPackingSlipCardData(array $group, string $companyName, string $logoUrl, string $currency, string $labLabel, $company = null): array {
            $packing_slip = $group['packing_slip'] ?? null;
            $packing_slips = $group['packing_slips'] ?? ($packing_slip ? collect([$packing_slip]) : collect());
            $sale = $group['sale'] ?? ($packing_slip ? $packing_slip->sale : null);
            $sales = $group['sales'] ?? ($sale ? collect([$sale]) : collect());
            $items = $group['packing_slip_product_data'] ?? collect();
            $isMulti = !empty($group['isMultiOrder']) || ($sales->count() > 1) || ($packing_slips && $packing_slips->count() > 1);

            $customer = $sale?->customer;
            $recipientName = trim((string) ($sale?->shipping_name ?: ($customer?->name ?: 'Valued Customer')));
            $recipientCompany = trim((string) ($customer?->company_name ?? ''));
            $recipientPhone = trim((string) ($sale?->shipping_phone ?: ($customer?->phone_number ?: 'N/A')));
            $recipientAddress = trim((string) ($sale?->shipping_address ?: ($customer?->address ?: 'Address on file')));
            $recipientCity = trim((string) ($sale?->shipping_city ?: ($customer?->city ?: '')));
            $recipientState = trim((string) ($sale?->shipping_state ?: ($customer?->state ?: '')));
            $recipientPostal = trim((string) ($sale?->shipping_zip ?: ($customer?->postal_code ?: '')));
            $endUserName = trim((string) ($sale?->end_user_name ?? ''));

            $returnTitle = strtoupper($companyName);
            $warehouse = $sale?->warehouse;
            $rawWhName = trim((string) ($warehouse?->name ?? ''));
            $warehouseBranchTitle = ($rawWhName !== '' && stripos($returnTitle, $rawWhName) === false) ? ($rawWhName . ' Hub') : '';
            $warehouseAddress = trim((string) ($warehouse?->address ?? ($company->address ?? '')));
            $warehousePhone = trim((string) ($warehouse?->phone ?? ($company->phone ?? '')));

            $originHub = $group['origin_hub'] ?? ['hub_code' => 'ORG', 'city_label' => ($rawWhName ?: $companyName)];
            $destHub = $group['dest_hub'] ?? ['hub_code' => 'DST', 'city_label' => ($recipientCity ?: 'DESTINATION')];
            $originLogistics = ['code' => strtoupper((string) ($originHub['hub_code'] ?? 'ORG')), 'name' => (string) ($originHub['city_label'] ?? $companyName)];
            $destLogistics = ['code' => strtoupper((string) ($destHub['hub_code'] ?? 'DST')), 'name' => (string) ($destHub['city_label'] ?? 'Destination')];

            if ($isMulti) {
                $orderNumbers = $sales->map(fn ($s) => $s->order_no ?: $s->reference_no)->filter()->unique()->values()->all();
                if (empty($orderNumbers) && $packing_slips) {
                    $orderNumbers = $packing_slips->map(fn ($ps) => $ps->sale ? ($ps->sale->order_no ?: $ps->sale->reference_no) : ('P' . $ps->reference_no))->filter()->unique()->values()->all();
                }
                $orderCount = count($orderNumbers);
                $orderDisplay = implode(', ', $orderNumbers) ?: ($group['combined_refs'] ?? 'MULTI');
                $orderDisplayShort = $orderCount <= 1 ? ($orderNumbers[0] ?? 'N/A') : ($orderCount === 2 ? ($orderNumbers[0] . ', ' . $orderNumbers[1]) : ($orderCount . ' Orders: ' . ($orderNumbers[0] ?? '') . '...'));
                $primaryBarcodeRef = $orderNumbers[0] ?? 'MULTI-ORDER';
                $slipNumbers = $packing_slips->pluck('reference_no')->filter()->map(fn ($r) => 'P' . $r)->values()->all();
                $slipCount = count($slipNumbers);
                $slipBadgeRef = $slipCount > 2 ? ('MULTI (' . $slipCount . ' Slips)') : ($slipCount > 0 ? implode(', ', $slipNumbers) : ($sale?->reference_no ?? 'SLIP'));
                $slipBadgeRefShort = $slipBadgeRef;
                $slipBadgeRefFull = $slipCount > 0 ? implode(', ', $slipNumbers) : $slipBadgeRef;
            } else {
                $orderDisplay = $sale ? ($sale->order_no ?: $sale->reference_no) : 'N/A';
                $orderDisplayShort = $orderDisplay;
                $primaryBarcodeRef = $orderDisplay !== 'N/A' ? $orderDisplay : 'SLIP';
                $slipBadgeRef = $packing_slip && !empty($packing_slip->reference_no) ? ('P' . $packing_slip->reference_no) : ($sale?->reference_no ?? 'SLIP');
                $slipBadgeRefShort = $slipBadgeRef;
                $slipBadgeRefFull = $slipBadgeRef;
            }

            $orderDate = ($sale && $sale->created_at) ? date('d-m-Y', strtotime($sale->created_at)) : date('d-m-Y');
            $labNoVal = trim((string) ($sale?->lab_no ?? ''));
            $dispatchMetaLabel = $labNoVal !== '' ? strtoupper($labLabel) : 'DISPATCH';
            $dispatchMetaVal = $labNoVal !== '' ? $labNoVal : ((!empty($sale?->shipping_name)) ? 'Courier Express' : 'Standard Dispatch');

            if ($isMulti) {
                $grandTotal = (float) ($group['combined_amount'] ?? $sales->sum('grand_total'));
                $paidAmount = (float) $sales->sum('paid_amount');
            } else {
                $grandTotal = (float) ($group['combined_amount'] ?? $sale?->grand_total ?? 0);
                $paidAmount = (float) ($sale?->paid_amount ?? 0);
            }
            $totalDue = max(0.0, $grandTotal - $paidAmount);
            $isPaid = $totalDue <= 0.01;

            $qrManifestLines = [
                '=== SHIPPING SLIP ===',
                'Slip: ' . $slipBadgeRef,
                'Order(s): ' . $orderDisplay,
                'Customer: ' . $recipientName,
                'Date: ' . $orderDate,
                '--- BOX CONTENTS ---',
            ];

            $totalPackedQty = 0.0;
            $preparedItems = [];

            foreach ($items as $key => $item) {
                $prod = $item->product ?? \App\Models\Product::with('unit')->find($item->product_id);
                $variantCode = null;
                if (!empty($item->variant_id)) {
                    $pv = \App\Models\ProductVariant::where('product_id', $item->product_id)->where('variant_id', $item->variant_id)->first();
                    if ($pv && !empty($pv->item_code)) $variantCode = $pv->item_code;
                }
                $itemBarcode = $variantCode ?: ($prod && !empty($prod->code) ? $prod->code : ('ITM-' . ($item->product_id ?? $key + 1)));
                $seed = $itemBarcode . ($item->packing_slip_id ?? ($sale?->id ?? 0));
                $maskedToken = 'TRK-' . strtoupper(substr(hash('crc32b', $seed), 0, 6));

                $qty = (float) ($item->qty ?? 1);
                $totalPackedQty += $qty;
                $unitCode = trim((string) ($prod?->unit?->unit_code ?: ''));
                $unitPrice = (float) ($item->net_unit_price ?? 0);
                $rowTotal = (float) ($item->total ?? ($unitPrice * $qty));
                $orderTag = $isMulti ? (string) ($item->sale_reference ?? '') : '';
                $prodName = $prod?->name ?? 'Item';

                $qrManifestLines[] = ($key + 1) . '. ' . $prodName . ' [' . $itemBarcode . '] x' . $qty . ($unitCode ? ' ' . $unitCode : '');

                $rxSpecs = [];
                if (($item->sph ?? null) !== null && $item->sph !== '') $rxSpecs[] = 'SPH: ' . $item->sph;
                if (($item->cyl ?? null) !== null && $item->cyl !== '') $rxSpecs[] = 'CYL: ' . $item->cyl;
                if (($item->axis ?? null) !== null && $item->axis !== '') $rxSpecs[] = 'AX: ' . $item->axis;
                if (!empty($item->base)) $rxSpecs[] = 'BASE: ' . $item->base;
                if (($item->addition ?? null) !== null && $item->addition !== '') $rxSpecs[] = 'ADD: ' . $item->addition;
                if (!empty($item->lr)) $rxSpecs[] = 'EYE: ' . strtoupper((string) $item->lr);

                $preparedItems[] = [
                    'line' => str_pad((string) ($key + 1), 2, '0', STR_PAD_LEFT),
                    'order_tag' => $orderTag,
                    'barcode' => $itemBarcode,
                    'token' => $maskedToken,
                    'name' => $prodName,
                    'rx' => implode(' | ', $rxSpecs),
                    'qty' => $qty,
                    'unit_code' => $unitCode,
                    'unit_price' => $unitPrice,
                    'total' => $rowTotal,
                ];
            }

            $itemCount = count($preparedItems);
            if ($itemCount >= 5) {
                $layoutMode = 'layout-compact-crowd';
                $densityClass = 'density-ultra-compact';
            } elseif ($itemCount >= 3) {
                $layoutMode = 'layout-filled-routing';
                $densityClass = 'density-compact';
            } else {
                $layoutMode = 'layout-filled-routing';
                $densityClass = 'density-spacious';
            }

            $qrManifestLines[] = '--------------------';
            $qrManifestLines[] = 'Total Items: ' . $itemCount . ' (Units: ' . $totalPackedQty . ')';
            $qrManifestLines[] = $isPaid ? 'Payment: PREPAID' : ('Payment: COD Due ' . $currency . ' ' . number_format($totalDue, 2));
            $qrManifestLines[] = 'Verified Dispatch';

            $qrSvgMarkup = zoloRenderQrPngDataUri(implode("\n", $qrManifestLines));
            $hubBadge = $group['hub'] ?? null;

            return compact(
                'isMulti', 'recipientName', 'recipientCompany', 'recipientPhone',
                'recipientAddress', 'recipientCity', 'recipientState', 'recipientPostal', 'endUserName',
                'companyName', 'returnTitle', 'warehouseBranchTitle', 'warehouseAddress', 'warehousePhone',
                'originLogistics', 'destLogistics', 'hubBadge', 'orderDisplay', 'orderDisplayShort',
                'primaryBarcodeRef', 'slipBadgeRef', 'slipBadgeRefShort', 'slipBadgeRefFull',
                'orderDate', 'dispatchMetaLabel', 'dispatchMetaVal', 'grandTotal', 'paidAmount', 'totalDue', 'isPaid',
                'totalPackedQty', 'preparedItems', 'layoutMode', 'densityClass', 'qrSvgMarkup', 'logoUrl', 'currency'
            );
        }
    }

    $effectiveSlipGroups = !empty($slipGroups) ? $slipGroups : [[
        'packing_slip' => $packing_slip ?? null,
        'packing_slips' => $packing_slips ?? ($packing_slip ? collect([$packing_slip]) : collect()),
        'sale' => $sale ?? null,
        'sales' => collect([$sale ?? null])->filter(),
        'packing_slip_product_data' => $packing_slip_product_data ?? collect(),
        'isMultiOrder' => !empty($isMultiOrder),
    ]];
    $totalSlipCount = count($effectiveSlipGroups);
    $isBulkView = !empty($isBulkPrint) || $totalSlipCount > 1;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Shipping Label - {{ $effectiveSlipGroups[0]['combined_refs'] ?? ($sale->reference_no ?? 'Slip') }}</title>

    <style id="dynamic-print-page-style">
        @page { size: 105mm 148mm; margin: 0; }
    </style>

    <style type="text/css">
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 7.2pt;
            line-height: 1.15;
            color: #000000;
            background-color: #f1f5f9;
            -webkit-font-smoothing: antialiased;
        }

        /* Screen Controls & Full On-Page Settings Toolbar */
        .screen-toolbar {
            max-width: 1600px;
            width: 95%;
            margin: 16px auto 24px;
            background: #0f172a;
            color: #f8fafc;
            border-radius: 12px;
            padding: 16px 24px;
            box-shadow: 0 10px 32px rgba(0, 0, 0, 0.25);
            border: 1px solid #1e293b;
        }

        .toolbar-main-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding-bottom: 12px;
            border-bottom: 1px solid #334155;
        }

        .toolbar-title {
            font-size: 14.5px;
            font-weight: 800;
            letter-spacing: 0.4px;
            color: #f8fafc;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .screen-toolbar .btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 18px;
            font-size: 13px;
            font-weight: 700;
            border-radius: 6px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .btn-back { background: #334155; color: #f8fafc; }
        .btn-back:hover { background: #475569; color: #ffffff; }
        .btn-print { background: #7d287e; color: #ffffff; font-size: 13.5px; }
        .btn-print:hover { background: #631f64; }

        .settings-panel {
            margin-top: 14px;
            display: flex;
            flex-wrap: wrap;
            gap: 12px 20px;
            align-items: center;
            justify-content: space-between;
            font-size: 13px;
        }

        .settings-group {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .settings-group label {
            cursor: pointer;
            user-select: none;
            display: flex;
            align-items: center;
            gap: 6px;
            font-weight: 600;
            color: #e2e8f0;
            font-size: 12.5px;
        }

        .settings-group input[type="checkbox"] {
            cursor: pointer;
            width: 16px;
            height: 16px;
            accent-color: #a752a8;
        }

        .btn-toggle-group {
            display: inline-flex;
            flex-wrap: wrap;
            border-radius: 5px;
            overflow: hidden;
            border: 1px solid #475569;
            background: #1e293b;
        }

        .btn-toggle-group button {
            background: transparent;
            color: #cbd5e1;
            border: none;
            border-right: 1px solid #334155;
            padding: 5px 10px;
            font-size: 11.5px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .btn-toggle-group button:last-child { border-right: none; }
        .btn-toggle-group button.active { background: #7d287e; color: #ffffff; font-weight: 700; }

        .toolbar-pills { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

        .toolbar-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 11.5px;
            font-weight: 700;
            background: #1e293b;
            color: #94a3b8;
            border: 1px solid #334155;
        }
        .toolbar-pill.pill-success { background: rgba(16, 185, 129, 0.14); color: #6ee7b7; border-color: rgba(16, 185, 129, 0.35); }
        .toolbar-pill.pill-info { background: rgba(14, 165, 233, 0.14); color: #7dd3fc; border-color: rgba(14, 165, 233, 0.35); }

        .toolbar-tip {
            width: 100%;
            margin-top: 4px;
            padding: 7px 12px;
            background: #1e293b;
            border-radius: 6px;
            font-size: 11.5px;
            color: #94a3b8;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Sheet & Card Preview Stage */
        .preview-pages-container {
            width: 100%;
            max-width: 980px;
            margin: 0 auto 40px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 22px;
            transform-origin: top center;
            transition: transform 0.15s ease;
        }

        .print-sheet {
            background: #ffffff;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.14);
            box-sizing: border-box;
            position: relative;
        }

        .print-sheet .a6-slip-wrapper { margin: 0 !important; box-shadow: none; }

        .sheet-a6 { background: transparent; box-shadow: none; padding: 0; }
        .sheet-a6 .a6-slip-wrapper { box-shadow: 0 6px 24px rgba(0, 0, 0, 0.15); }

        .sheet-a5-full {
            width: 148mm; height: 208mm; padding: 4mm 3mm;
            display: flex; justify-content: center; align-items: center; overflow: hidden;
        }
        .sheet-a5-full .a6-slip-wrapper { zoom: 1.35; }

        .sheet-a5-dual {
            width: 210mm; height: 146mm; padding: 2.5mm;
            display: grid; grid-template-columns: repeat(2, 1fr); column-gap: 3mm;
            align-items: center; justify-items: center; overflow: hidden;
        }
        .sheet-a5-dual .a6-slip-wrapper { zoom: 0.955; }
        .sheet-a5-dual::after {
            content: ""; position: absolute; top: 2.5mm; bottom: 2.5mm; left: 50%;
            border-left: 1px dashed #94a3b8; pointer-events: none;
        }

        .sheet-a5-half {
            width: 148mm; height: 208mm; padding: 5mm 0 0;
            display: flex; justify-content: center; align-items: flex-start;
        }

        .sheet-a4-quad {
            width: 210mm; height: 295mm; padding: 3.5mm 3mm;
            display: grid; grid-template-columns: repeat(2, 1fr); grid-template-rows: repeat(2, 1fr); gap: 3mm;
            align-items: center; justify-items: center; overflow: hidden;
        }
        .sheet-a4-quad .a6-slip-wrapper { zoom: 0.945; }
        .sheet-a4-quad::before {
            content: ""; position: absolute; left: 3mm; right: 3mm; top: 50%;
            border-top: 1px dashed #cbd5e1; pointer-events: none;
        }
        .sheet-a4-quad::after {
            content: ""; position: absolute; top: 3.5mm; bottom: 3.5mm; left: 50%;
            border-left: 1px dashed #cbd5e1; pointer-events: none;
        }

        .sheet-a4-quarter {
            width: 210mm; height: 295mm; padding: 4mm 0 0 4mm;
            display: flex; justify-content: flex-start; align-items: flex-start;
        }

        .sheet-a4-combo {
            width: 210mm; height: 295mm; padding: 4mm 2mm;
            display: grid; grid-template-columns: repeat(2, 1fr); column-gap: 2mm;
            align-items: start; justify-items: center;
        }
        .sheet-a4-combo .a6-slip-wrapper { zoom: 0.96; }

        .empty-preview-notice {
            padding: 36px 24px; background: #ffffff; border: 2px dashed #94a3b8; border-radius: 10px;
            color: #475569; font-size: 13px; font-weight: 700; text-align: center;
        }

        .zoom-100 { transform: scale(1.0); }
        .zoom-115 { transform: scale(1.15); margin-bottom: 70px; }
        .zoom-130 { transform: scale(1.30); margin-bottom: 140px; }

        /* Fixed-Size A6 Card (Never shrinks or expands when table rows toggle) */
        .a6-slip-wrapper {
            width: 105mm;
            height: 148mm;
            min-height: 148mm;
            max-height: 148mm;
            box-sizing: border-box;
            background: #ffffff;
            padding: 2.5mm 3.5mm;
            border: 1px solid #000000;
            box-shadow: 0 6px 24px rgba(0, 0, 0, 0.15);
            position: relative;
            margin: 0 auto 24px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
        }

        .slip-section-top { flex-shrink: 0; width: 100%; }
        .slip-section-middle { flex: 1; width: 100%; display: flex; flex-direction: column; justify-content: flex-start; min-height: 0; overflow: hidden; margin: 1px 0; }
        .slip-section-bottom { flex-shrink: 0; width: 100%; }

        body.hide-page-1 .slip-page-1 { display: none !important; }
        body.hide-page-2 .slip-page-2 { display: none !important; }

        .slip-header {
            display: flex; justify-content: space-between; align-items: center;
            border-bottom: 2px solid #000000; padding-bottom: 4px; margin-bottom: 3px; min-height: 44px;
        }

        .slip-brand { display: flex; align-items: center; gap: 8px; }
        .slip-logo-img { max-height: 46px; height: 42px; max-width: 195px; object-fit: contain; display: block; }
        .slip-brand-text { font-size: 11pt; font-weight: 900; text-transform: uppercase; letter-spacing: 0.3px; }
        .slip-brand-sub { font-size: 6pt; color: #334155; font-weight: 600; }

        .slip-doc-badge { text-align: right; }
        .slip-doc-badge .main-title {
            font-size: 9.5pt; font-weight: 900; text-transform: uppercase; letter-spacing: 0.5px;
            line-height: 1; background: #000000; color: #ffffff; padding: 4px 9px; display: inline-block;
        }
        .slip-doc-badge .pkg-ref { font-size: 8.2pt; font-weight: 800; margin-top: 3px; letter-spacing: 0.4px; }

        .top-barcode-block { text-align: center; padding: 1.5px 0; border-bottom: 1px dashed #000000; margin-bottom: 2px; }
        .top-barcode-svg-wrap { display: flex; justify-content: center; align-items: center; height: 22px; overflow: hidden; }
        .top-barcode-svg-wrap svg, .top-barcode-svg-wrap img { max-height: 22px; width: auto; max-width: 82mm; image-rendering: pixelated; }
        .barcode-caption { font-size: 6.8pt; font-weight: 700; letter-spacing: 1.2px; font-family: 'Courier New', Courier, monospace; margin-top: 0.5px; line-height: 1; }
        .barcode-fallback { font-family: monospace; font-size: 7pt; font-weight: 700; }

        .meta-grid { width: 100%; table-layout: fixed; border-collapse: collapse; margin-bottom: 2px; font-size: 6.2pt; }
        .meta-grid td { width: 25%; border: 1px solid #000000; padding: 1.5px 2.5px; vertical-align: top; overflow: hidden; }
        .meta-grid .meta-label { font-size: 5.2pt; font-weight: 700; color: #374151; text-transform: uppercase; display: block; margin-bottom: 0.5px; }
        .meta-grid .meta-val { font-size: 6.5pt; font-weight: 800; color: #000000; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block; }

        .address-grid { width: 100%; border-collapse: collapse; margin-bottom: 2px; border: 1.5px solid #000000; box-sizing: border-box; }
        .address-grid td { vertical-align: top; box-sizing: border-box; }
        .address-grid .ship-to-col { width: 58%; border-right: 1.5px solid #000000; background: #fafafa; }
        .address-grid .ship-from-col { width: 42%; background: #ffffff; }
        .addr-heading { font-weight: 900; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1.5px solid #000000; display: flex; justify-content: space-between; }
        .customer-name { font-weight: 900; text-transform: uppercase; color: #000000; letter-spacing: 0.2px; overflow: hidden; text-overflow: ellipsis; }
        .customer-company { font-weight: 700; color: #1e293b; }
        .addr-line { color: #000000; word-break: break-word; font-weight: 500; }
        .addr-phone { font-weight: 900; color: #000000; border-top: 1px dotted #999999; }
        .hub-name { font-weight: 900; color: #000000; overflow: hidden; text-overflow: ellipsis; text-transform: uppercase; }
        .hub-branch { font-size: 7.2pt; font-weight: 700; color: #334155; margin-bottom: 1.5px; line-height: 1.15; }
        .hub-addr { color: #111111; word-break: break-word; }
        .hub-phone { font-weight: 800; color: #000000; }

        /* Dynamic Address Density Modes */
        .density-spacious .address-grid { min-height: 38mm; height: 38mm; }
        .density-spacious .address-grid td { height: 38mm; padding: 5px 7px; font-size: 8.2pt; line-height: 1.28; }
        .density-spacious .addr-heading { font-size: 7.2pt; margin-bottom: 3px; padding-bottom: 2px; }
        .density-spacious .customer-name { font-size: 11.5pt; line-height: 1.15; margin-bottom: 3px; }
        .density-spacious .customer-company { font-size: 8.5pt; margin-bottom: 2px; }
        .density-spacious .addr-line { font-size: 8.2pt; line-height: 1.28; font-weight: 600; }
        .density-spacious .addr-phone { font-size: 9.2pt; margin-top: 4px; padding-top: 3px; border-top-width: 1.5px; }
        .density-spacious .hub-name { font-size: 9.5pt; line-height: 1.15; margin-bottom: 2px; }
        .density-spacious .hub-branch { font-size: 7.6pt; margin-bottom: 2px; }
        .density-spacious .hub-addr { font-size: 7.4pt; line-height: 1.24; }
        .density-spacious .hub-phone { font-size: 8.2pt; margin-top: 3px; }

        .density-compact .address-grid { min-height: 25mm; height: 25mm; }
        .density-compact .address-grid td { height: 25mm; padding: 3px 5px; font-size: 7.4pt; line-height: 1.2; }
        .density-compact .addr-heading { font-size: 6.5pt; margin-bottom: 2px; padding-bottom: 1.5px; }
        .density-compact .customer-name { font-size: 10pt; line-height: 1.15; margin-bottom: 2px; }
        .density-compact .customer-company { font-size: 7.5pt; margin-bottom: 1px; }
        .density-compact .addr-line { font-size: 7.2pt; line-height: 1.2; font-weight: 500; }
        .density-compact .addr-phone { font-size: 8.2pt; margin-top: 2px; padding-top: 2px; }
        .density-compact .hub-name { font-size: 8.5pt; margin-bottom: 1.5px; }
        .density-compact .hub-branch { font-size: 7pt; margin-bottom: 1px; }
        .density-compact .hub-addr { font-size: 6.8pt; line-height: 1.18; }
        .density-compact .hub-phone { font-size: 7.5pt; margin-top: 2px; }
        .density-compact .items-table td { padding: 2px 3px; }
        .density-compact .item-barcode-svg-wrap { max-height: 15px; }

        .density-ultra-compact .address-grid { min-height: 17mm; height: 17mm; }
        .density-ultra-compact .address-grid td { height: 17mm; padding: 2px 4px; font-size: 6.6pt; line-height: 1.14; }
        .density-ultra-compact .addr-heading { font-size: 5.6pt; margin-bottom: 1px; padding-bottom: 1px; }
        .density-ultra-compact .customer-name { font-size: 8.5pt; line-height: 1.1; margin-bottom: 1px; }
        .density-ultra-compact .customer-company { font-size: 6.5pt; margin-bottom: 1px; }
        .density-ultra-compact .addr-line { font-size: 6.5pt; line-height: 1.14; font-weight: 500; }
        .density-ultra-compact .addr-phone { font-size: 7.2pt; margin-top: 1px; padding-top: 1px; }
        .density-ultra-compact .hub-name { font-size: 7.5pt; margin-bottom: 1px; }
        .density-ultra-compact .hub-branch { font-size: 6.2pt; margin-bottom: 0.5px; }
        .density-ultra-compact .hub-addr { font-size: 6.2pt; line-height: 1.14; }
        .density-ultra-compact .hub-phone { font-size: 6.8pt; margin-top: 1px; }
        .density-ultra-compact .items-table td { padding: 1px 2px; font-size: 5.8pt; }
        .density-ultra-compact .item-barcode-svg-wrap { max-height: 12px; }
        .density-ultra-compact .item-barcode-code { font-size: 4.8pt; }
        .density-ultra-compact .top-barcode-svg-wrap { height: 18px; }
        .density-ultra-compact .top-barcode-svg-wrap svg, .density-ultra-compact .top-barcode-svg-wrap img { max-height: 18px; }

        /* Items Section */
        .items-section-banner {
            background: #000000; color: #ffffff; padding: 1.5px 3px;
            display: flex; justify-content: space-between; align-items: center;
            font-size: 5.8pt; font-weight: 800; text-transform: uppercase; letter-spacing: 0.3px; margin-top: 1px;
        }

        .items-table { width: 100%; border-collapse: collapse; border: 1px solid #000000; border-top: none; margin-bottom: 2px; }
        .items-table th { background: #e5e7eb; font-size: 5.8pt; font-weight: 800; text-transform: uppercase; padding: 1.5px 2.5px; border: 1px solid #000000; text-align: left; line-height: 1; }
        .items-table td { border: 1px solid #000000; padding: 2px 2.5px; vertical-align: middle; font-size: 6.5pt; }

        .items-table .col-line { width: 6%; text-align: center; font-weight: 700; }
        .items-table .col-order { width: 13%; font-weight: 700; font-size: 5.8pt; }
        .items-table .col-barcode { width: 36%; text-align: center; }
        .items-table .col-desc { display: none; width: 26%; }
        .items-table .col-ref { width: 18%; }
        .items-table .col-qty { width: 9%; text-align: center; font-weight: 800; }
        .items-table .col-price { display: table-cell; width: 13%; text-align: right; font-weight: 700; }
        .items-table .col-check { width: 6%; text-align: center; }

        body.show-item-details .col-desc { display: table-cell !important; }
        body.show-item-details .col-barcode { width: 22% !important; }
        body.show-item-details .col-ref { width: 14% !important; }

        body.hide-prices .col-price { display: none !important; }
        body.hide-prices .price-summary-row { display: none !important; }
        body.hide-prices:not(.show-item-details) .col-barcode { width: 49% !important; }
        body.hide-payment-status .payment-status-badge { display: none !important; }

        body.hide-package-table .package-contents-container { display: none !important; }
        body.hide-package-table .slip-section-middle { flex: 0 0 auto !important; margin: 2px 0 !important; }
        body.hide-package-table.hide-payment-status .slip-section-middle { display: none !important; }

        /* Expand Address Grid + 3-Box Routing When Package Table Is Hidden */
        body.hide-package-table .slip-page-1 .address-grid { min-height: 48mm !important; height: 48mm !important; }
        body.hide-package-table .slip-page-1 .address-grid td { height: 48mm !important; padding: 6px 8px !important; font-size: 8.8pt !important; line-height: 1.35 !important; }
        body.hide-package-table .slip-page-1 .addr-heading { font-size: 7.5pt !important; margin-bottom: 3px !important; padding-bottom: 2px !important; }
        body.hide-package-table .slip-page-1 .customer-name { font-size: 13pt !important; line-height: 1.2 !important; margin-bottom: 3px !important; }
        body.hide-package-table .slip-page-1 .customer-company { font-size: 9.5pt !important; margin-bottom: 2px !important; }
        body.hide-package-table .slip-page-1 .addr-line { font-size: 9pt !important; line-height: 1.35 !important; font-weight: 600 !important; }
        body.hide-package-table .slip-page-1 .addr-phone { font-size: 10pt !important; margin-top: 5px !important; padding-top: 4px !important; border-top-width: 1.5px !important; }
        body.hide-package-table .slip-page-1 .hub-name { font-size: 11pt !important; line-height: 1.2 !important; margin-bottom: 2px !important; }
        body.hide-package-table .slip-page-1 .hub-branch { font-size: 8.5pt !important; margin-bottom: 2px !important; }
        body.hide-package-table .slip-page-1 .hub-addr { font-size: 8.2pt !important; line-height: 1.3 !important; }
        body.hide-package-table .slip-page-1 .hub-phone { font-size: 9.2pt !important; margin-top: 4px !important; }

        body.hide-package-table .slip-page-1 .dispatch-three-boxes { min-height: 28mm !important; height: 28mm !important; margin-top: 4px !important; }
        body.hide-package-table .slip-page-1 .dispatch-box { min-height: 28mm !important; height: 28mm !important; padding: 3px 4px !important; }
        body.hide-package-table .slip-page-1 .dispatch-box.box-qr { width: 30mm !important; padding: 2px !important; }
        body.hide-package-table .slip-page-1 .dispatch-qr-img { width: 70px !important; height: 70px !important; }
        body.hide-package-table .slip-page-1 .dispatch-box .box-code { font-size: 20pt !important; }
        body.hide-package-table .slip-page-1 .dispatch-box .box-sub { font-size: 7.2pt !important; }
        body.hide-package-table .slip-page-1 .dispatch-box .box-tag { font-size: 6.8pt !important; }

        body.hide-package-table.hide-payment-status .slip-page-1 .address-grid { min-height: 54mm !important; height: 54mm !important; }
        body.hide-package-table.hide-payment-status .slip-page-1 .address-grid td { height: 54mm !important; padding: 7px 9px !important; }
        body.hide-package-table.hide-payment-status .slip-page-1 .dispatch-three-boxes { min-height: 32mm !important; height: 32mm !important; }
        body.hide-package-table.hide-payment-status .slip-page-1 .dispatch-box { min-height: 32mm !important; height: 32mm !important; }

        .item-barcode-container { display: flex; flex-direction: column; align-items: center; justify-content: center; }
        .item-barcode-svg-wrap { max-height: 16px; overflow: hidden; display: flex; align-items: center; justify-content: center; }
        .item-barcode-svg-wrap svg, .item-barcode-svg-wrap img { max-height: 16px; width: auto; max-width: 40mm; image-rendering: pixelated; }
        .item-barcode-code { font-family: 'Courier New', Courier, monospace; font-size: 5.5pt; font-weight: 700; letter-spacing: 0.5px; line-height: 1; margin-top: 0.5px; }
        .item-token { font-weight: 800; font-size: 6.2pt; color: #000000; }
        .item-subtoken { font-size: 5pt; color: #6b7280; text-transform: uppercase; }
        .item-real-name { font-weight: 700; font-size: 6.5pt; color: #111111; line-height: 1.1; }
        .item-rx-specs { font-size: 5.5pt; color: #4b5563; margin-top: 1px; }
        .check-box-square { width: 9px; height: 9px; border: 1px solid #000000; display: inline-block; margin: auto; }

        .summary-banner {
            display: flex; justify-content: space-between; align-items: center;
            border: 1px solid #000000; padding: 2px 4px; background: #f8fafc; margin-bottom: 2px; font-size: 6.8pt;
        }
        .summary-banner .payment-mode { font-weight: 800; text-transform: uppercase; }

        /* 3-Box Dispatch Routing & Box QR */
        .dispatch-three-boxes { display: flex; align-items: stretch; justify-content: space-between; gap: 3.5px; width: 100%; margin-top: 2px; box-sizing: border-box; }
        .dispatch-box {
            border: 1.5px solid #000000; background: #ffffff; box-sizing: border-box;
            display: flex; flex-direction: column; align-items: center; justify-content: center;
            text-align: center; padding: 3px 2px; overflow: hidden; border-radius: 2px;
        }
        .dispatch-box.box-from, .dispatch-box.box-to { flex: 1; min-width: 0; }
        .dispatch-box.box-qr { width: 27mm; flex-shrink: 0; padding: 2px; }
        .dispatch-box .box-tag { font-size: 5.8pt; font-weight: 800; letter-spacing: 0.8px; color: #475569; text-transform: uppercase; line-height: 1; margin-bottom: 2px; }
        .dispatch-box .box-code { font-size: 16pt; font-weight: 900; letter-spacing: 0.8px; color: #000000; line-height: 1; margin: 1px 0; }
        .dispatch-box .box-sub { font-size: 6.2pt; font-weight: 700; color: #1e293b; line-height: 1.1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 96%; margin-top: 1px; }
        .dispatch-qr-img { width: 58px; height: 58px; display: block; image-rendering: pixelated; }

        .layout-filled-routing .dispatch-three-boxes { min-height: 25mm; }
        .layout-filled-routing .dispatch-box { min-height: 25mm; padding: 3px 4px; }
        .layout-filled-routing .dispatch-box.box-qr { width: 28mm; }
        .layout-filled-routing .dispatch-qr-img { width: 62px; height: 62px; }
        .layout-filled-routing .dispatch-box .box-tag { font-size: 6pt; margin-bottom: 2px; }
        .layout-filled-routing .dispatch-box .box-code { font-size: 18pt; }
        .layout-filled-routing .dispatch-box .box-sub { font-size: 6.5pt; margin-top: 2px; }

        .layout-compact-crowd .dispatch-three-boxes { min-height: 16mm; gap: 2.5px; }
        .layout-compact-crowd .dispatch-box { min-height: 16mm; padding: 1.5px 2px; border-width: 1.2px; }
        .layout-compact-crowd .dispatch-box.box-qr { width: 20mm; padding: 1px; }
        .layout-compact-crowd .dispatch-qr-img { width: 42px; height: 42px; }
        .layout-compact-crowd .dispatch-box .box-tag { font-size: 5pt; margin-bottom: 1px; }
        .layout-compact-crowd .dispatch-box .box-code { font-size: 13pt; }
        .layout-compact-crowd .dispatch-box .box-sub { font-size: 5.2pt; margin-top: 0.5px; }
        .layout-compact-crowd .slip-footer-notes { font-size: 4.8pt; margin-top: 1px; }

        .slip-footer-notes {
            display: flex; justify-content: space-between; align-items: flex-end;
            margin-top: 2px; padding-top: 2px; font-size: 5.2pt; line-height: 1.15; color: #475569; width: 100%;
        }
        .slip-footer-notes .dispatch-tag { font-weight: 900; color: #000000; letter-spacing: 0.4px; text-transform: uppercase; white-space: nowrap; }

        /* Page 2 (Invoice & Details Table) */
        .invoice-items-table { width: 100%; border-collapse: collapse; border: 1px solid #000000; margin-bottom: 3px; }
        .invoice-items-table th { background: #e2e8f0; font-size: 5.8pt; font-weight: 800; text-transform: uppercase; padding: 2px 3px; border: 1px solid #000000; text-align: left; }
        .invoice-items-table td { border: 1px solid #000000; padding: 2px 3px; vertical-align: top; font-size: 6.4pt; }
        .invoice-summary-table { width: 48%; margin-left: auto; border-collapse: collapse; border: 1px solid #000000; margin-bottom: 3px; font-size: 6.4pt; }
        .invoice-summary-table td { padding: 1.5px 3px; border: 1px solid #000000; }
        .invoice-summary-table .sum-label { font-weight: 700; background: #f8fafc; }
        .invoice-summary-table .sum-val { text-align: right; font-weight: 800; }
        .sign-line { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 6px; padding-top: 4px; border-top: 1px dashed #64748b; font-size: 5.8pt; }

        @media print {
            html, body {
                width: 100% !important; margin: 0 !important; padding: 0 !important;
                background: #ffffff !important; color: #000000 !important;
                -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important;
            }
            .hidden-print, .screen-toolbar { display: none !important; }
            .preview-pages-container { width: 100% !important; max-width: 100% !important; margin: 0 !important; padding: 0 !important; display: block !important; gap: 0 !important; transform: none !important; }
            .print-sheet { box-shadow: none !important; margin: 0 !important; page-break-after: always !important; break-after: page !important; page-break-inside: avoid !important; break-inside: avoid !important; overflow: hidden !important; }
            .print-sheet:last-child { page-break-after: avoid !important; break-after: avoid !important; }
            .a6-slip-wrapper {
                width: 105mm !important; height: 148mm !important; min-height: 148mm !important; max-height: 148mm !important;
                box-sizing: border-box !important; display: flex !important; flex-direction: column !important; justify-content: space-between !important;
                overflow: hidden !important; padding: 2.5mm 3.5mm !important; border: 1px solid #000000 !important;
                box-shadow: none !important; margin: 0 !important; page-break-inside: avoid !important; break-inside: avoid !important;
            }
            body.paper-mode-a6 .print-sheet { width: 104mm !important; height: 146mm !important; margin: 0 auto !important; display: flex !important; justify-content: center !important; align-items: center !important; background: #ffffff !important; }
            body.paper-mode-a6 .a6-slip-wrapper { zoom: 0.985 !important; }
            body.paper-mode-a5-full .print-sheet { width: 148mm !important; height: 208mm !important; padding: 4mm 3mm !important; display: flex !important; justify-content: center !important; align-items: center !important; }
            body.paper-mode-a5-full .a6-slip-wrapper { zoom: 1.35 !important; }
            body.paper-mode-a5-dual .print-sheet { width: 210mm !important; height: 146mm !important; padding: 2.5mm !important; display: grid !important; grid-template-columns: repeat(2, 1fr) !important; column-gap: 3mm !important; align-items: center !important; justify-items: center !important; }
            body.paper-mode-a5-dual .a6-slip-wrapper { zoom: 0.955 !important; }
            body.paper-mode-a5 .print-sheet { width: 148mm !important; height: 208mm !important; padding: 4mm 0 0 !important; display: flex !important; justify-content: center !important; align-items: flex-start !important; }
            body.paper-mode-a4-quad .print-sheet { width: 210mm !important; height: 295mm !important; padding: 3.5mm 3mm !important; display: grid !important; grid-template-columns: repeat(2, 1fr) !important; grid-template-rows: repeat(2, 1fr) !important; gap: 3mm !important; align-items: center !important; justify-items: center !important; }
            body.paper-mode-a4-quad .a6-slip-wrapper { zoom: 0.945 !important; }
            body.paper-mode-a4 .print-sheet { width: 210mm !important; height: 295mm !important; padding: 4mm 0 0 4mm !important; display: flex !important; justify-content: flex-start !important; align-items: flex-start !important; }
            body.paper-mode-a4-combo .print-sheet { width: 210mm !important; height: 295mm !important; padding: 4mm 2mm !important; display: grid !important; grid-template-columns: repeat(2, 1fr) !important; column-gap: 2mm !important; align-items: start !important; justify-items: center !important; }
            body.paper-mode-a4-combo .a6-slip-wrapper { zoom: 0.96 !important; }
        }
    </style>
</head>
<body class="paper-mode-{{ $defaultFrontendMode }} show-prices show-package-table">

<div class="screen-toolbar hidden-print">
    <div class="toolbar-main-row">
        <a href="{{ route('sales.index') }}" class="btn btn-back">&larr; Back to Sales</a>
        <div class="toolbar-title">
            @if($isBulkView)
                BULK SHIPPING LABELS ({{ $totalSlipCount }} {{ $totalSlipCount === 1 ? 'BILL / ORDER' : 'BILLS / ORDERS' }})
            @else
                SHIPPING LABEL &amp; PACKING SLIP CUSTOMIZATION
            @endif
        </div>
        <div class="toolbar-pills">
            <span class="toolbar-pill pill-info" id="sheet-summary-pill">Loading...</span>
            <span class="toolbar-pill pill-success" id="default-saved-pill">&#10004; Default Saved</span>
            <button type="button" onclick="window.print();" class="btn btn-print">&#128424; Print {{ $isBulkView ? 'All Labels' : 'Slip' }}</button>
        </div>
    </div>

    <div id="custom-settings-panel" class="settings-panel">
        <div class="settings-group">
            <label><input type="checkbox" id="toggle-package-table" checked><span>Show Package Table</span></label>
            <label><input type="checkbox" id="toggle-item-visibility"><span>Show Item Details</span></label>
            <label><input type="checkbox" id="toggle-price-visibility" checked><span>Show Prices</span></label>
            <label><input type="checkbox" id="toggle-payment-status" checked><span>Show Payment Status</span></label>
        </div>

        <div class="settings-group">
            <span style="color:#94a3b8; font-weight:600;">Paper Format:</span>
            <div class="btn-toggle-group">
                <button type="button" id="btn-paper-a5-dual" data-paper="a5-dual" title="A5 Landscape: 2 shipping labels side-by-side">A5 Dual (2 Labels)</button>
                <button type="button" id="btn-paper-a5-full" data-paper="a5-full" title="A5 Portrait: 1 enlarged label filling A5 sheet">A5 Full (1 Large)</button>
                <button type="button" id="btn-paper-a5" data-paper="a5" title="A5 Portrait: True A6 label on 1/2 A5 sheet">A5 (1/2 Sheet)</button>
                <button type="button" id="btn-paper-a6" data-paper="a6" title="Exact A6 / 4x6 inch thermal sticker">A6 / 4x6&quot; Thermal</button>
                <button type="button" id="btn-paper-a4-quad" data-paper="a4-quad" title="A4 Portrait: 4 shipping labels in 2x2 grid">A4 4-Up (4 Labels)</button>
                <button type="button" id="btn-paper-a4" data-paper="a4" title="A4 Portrait: True A6 label in top-left 1/4 quadrant">A4 (1/4th Sheet)</button>
                <button type="button" id="btn-paper-a4-combo" data-paper="a4-combo" title="A4 Portrait: 2 labels / Slip + Invoice side-by-side">A4 (2-Up / Combo)</button>
            </div>
        </div>

        <div class="settings-group">
            <span style="color:#94a3b8; font-weight:600;">Print:</span>
            <label><input type="checkbox" id="toggle-page-1" checked><span>Slip</span></label>
            <label><input type="checkbox" id="toggle-page-2" @checked(!$isBulkView)><span>Invoice</span></label>
        </div>

        <div class="settings-group">
            <span style="color:#94a3b8; font-weight:600;">Zoom:</span>
            <div class="btn-toggle-group">
                <button type="button" class="active" id="btn-zoom-100" data-zoom="100">100%</button>
                <button type="button" id="btn-zoom-115" data-zoom="115">115%</button>
                <button type="button" id="btn-zoom-130" data-zoom="130">130%</button>
            </div>
        </div>

        <div class="toolbar-tip">
            <strong>Auto-Default &amp; Multi-Sheet Packing:</strong> Every paper format &amp; checkbox choice is saved as your default. Choose <strong>A5 Dual (2 Labels)</strong> for 2 side-by-side labels per A5 sheet, <strong>A4 4-Up</strong> for 4 labels per A4 sheet, or uncheck <strong>Invoice</strong> when bulk printing labels only.
        </div>
    </div>
</div>

<div id="hidden-cards-bin" style="display:none;" aria-hidden="true"></div>

<div class="preview-pages-container zoom-100" id="preview-container">
@foreach($effectiveSlipGroups as $groupIdx => $group)
    @php
        $c = zoloBuildPackingSlipCardData($group, $companyName, $logoUrl, $currency, $labLabel, $company ?? null);
    @endphp

    {{-- PAGE 1: SHIPPING LABEL / PACKING SLIP (Strict A6 Base Card) --}}
    <div class="a6-slip-wrapper slip-page-1 {{ $c['layoutMode'] }} {{ $c['densityClass'] }}" @if($groupIdx === 0) id="page-1-packing-slip" @endif data-group-index="{{ $groupIdx }}">
        <div class="slip-section-top">
            <div class="slip-header">
                <div class="slip-brand">
                    @if(!empty($c['logoUrl']))
                        <img src="{{ $c['logoUrl'] }}" alt="{{ $c['companyName'] }}" class="slip-logo-img">
                    @else
                        <div>
                            <div class="slip-brand-text">{{ $c['companyName'] }}</div>
                            @if(!empty($c['warehouseBranchTitle']))
                                <div class="slip-brand-sub">{{ $c['warehouseBranchTitle'] }}</div>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="slip-doc-badge">
                    <div class="main-title">{{ $c['isMulti'] ? 'PACKING SLIP (MULTI-ORDER)' : 'PACKING SLIP' }}</div>
                    <div class="pkg-ref">#{{ $c['slipBadgeRef'] }}</div>
                </div>
            </div>

            <div class="top-barcode-block">
                <div class="top-barcode-svg-wrap">{!! zoloRenderCode128($c['primaryBarcodeRef'], 1.35, 22) !!}</div>
                <div class="barcode-caption">* {{ $c['primaryBarcodeRef'] }} *</div>
            </div>

            <table class="meta-grid">
                <tr>
                    <td><span class="meta-label">DATE</span><span class="meta-val">{{ $c['orderDate'] }}</span></td>
                    <td><span class="meta-label">ORDER ID</span><span class="meta-val" title="{{ $c['orderDisplay'] }}">{{ $c['orderDisplayShort'] }}</span></td>
                    <td><span class="meta-label">SLIP REF</span><span class="meta-val" title="{{ $c['slipBadgeRefFull'] }}">{{ $c['slipBadgeRefShort'] }}</span></td>
                    <td><span class="meta-label">{{ $c['dispatchMetaLabel'] }}</span><span class="meta-val">{{ $c['dispatchMetaVal'] }}</span></td>
                </tr>
            </table>

            <table class="address-grid">
                <tr>
                    <td class="ship-to-col">
                        <div class="addr-heading"><span>SHIP TO:</span><span>CUSTOMER</span></div>
                        <div class="customer-name">{{ $c['recipientName'] }}</div>
                        @if(!empty($c['recipientCompany']) && strcasecmp($c['recipientCompany'], $c['recipientName']) !== 0)
                            <div class="customer-company">{{ $c['recipientCompany'] }}</div>
                        @endif
                        <div class="addr-line">{{ $c['recipientAddress'] }}</div>
                        @if(!empty($c['recipientCity']) || !empty($c['recipientState']) || !empty($c['recipientPostal']))
                            <div class="addr-line" style="font-weight:700; margin-top:1px;">{{ implode(', ', array_filter([$c['recipientCity'], $c['recipientState'], $c['recipientPostal']])) }}</div>
                        @endif
                        @if(!empty($c['endUserName']))
                            <div class="addr-line" style="margin-top:1px;"><strong>End-User:</strong> {{ $c['endUserName'] }}</div>
                        @endif
                        <div class="addr-phone">TEL: {{ $c['recipientPhone'] }}</div>
                    </td>

                    <td class="ship-from-col">
                        <div class="addr-heading"><span>RETURN TO:</span><span>HUB</span></div>
                        <div class="hub-name">{{ $c['returnTitle'] }}</div>
                        @if(!empty($c['warehouseBranchTitle']))<div class="hub-branch">{{ $c['warehouseBranchTitle'] }}</div>@endif
                        @if(!empty($c['warehouseAddress']))<div class="hub-addr">{{ $c['warehouseAddress'] }}</div>@endif
                        @if(!empty($c['warehousePhone']))<div class="hub-phone">TEL: {{ $c['warehousePhone'] }}</div>@endif
                    </td>
                </tr>
            </table>
        </div>

        <div class="slip-section-middle">
            <div class="package-contents-container">
                <div class="items-section-banner">
                    <span>PACKAGE CONTENTS</span>
                    <span>{{ count($c['preparedItems']) }} ITEM(S)</span>
                </div>

                <table class="items-table">
                    <thead>
                        <tr>
                            <th class="col-line">#</th>
                            @if($c['isMulti'])<th class="col-order">ORDER</th>@endif
                            <th class="col-barcode">PRODUCT BARCODE</th>
                            <th class="col-desc">ITEM SPECIFICATION</th>
                            <th class="col-ref">REF</th>
                            <th class="col-qty">QTY</th>
                            <th class="col-price">PRICE</th>
                            <th class="col-check">&#10003;</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($c['preparedItems'] as $itm)
                            <tr>
                                <td class="col-line">{{ $itm['line'] }}</td>
                                @if($c['isMulti'])<td class="col-order">{{ $itm['order_tag'] }}</td>@endif
                                <td class="col-barcode">
                                    <div class="item-barcode-container">
                                        <div class="item-barcode-svg-wrap">{!! zoloRenderCode128($itm['barcode'], 1.15, 16) !!}</div>
                                        <div class="item-barcode-code">* {{ $itm['barcode'] }} *</div>
                                    </div>
                                </td>
                                <td class="col-desc">
                                    <div class="item-real-name">{{ $itm['name'] }}</div>
                                    @if(!empty($itm['rx']))<div class="item-rx-specs">{{ $itm['rx'] }}</div>@endif
                                </td>
                                <td class="col-ref">
                                    <div class="item-token">{{ $itm['token'] }}</div>
                                    <div class="item-subtoken">PKG-ITM-{{ $itm['line'] }}</div>
                                </td>
                                <td class="col-qty">{{ $itm['qty'] }}@if(!empty($itm['unit_code'])) {{ $itm['unit_code'] }}@endif</td>
                                <td class="col-price">{{ $c['currency'] }} {{ number_format($itm['total'], 2) }}</td>
                                <td class="col-check"><div class="check-box-square"></div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <div class="price-summary-row summary-banner" style="margin-top:1px;">
                    <div>Total Value: <strong>{{ $c['currency'] }} {{ number_format($c['grandTotal'], 2) }}</strong></div>
                    <div>Paid: <strong>{{ $c['currency'] }} {{ number_format($c['paidAmount'], 2) }}</strong> &bull; Due: <strong style="color:#dc2626;">{{ $c['currency'] }} {{ number_format($c['totalDue'], 2) }}</strong></div>
                </div>
            </div>

            <div class="summary-banner payment-status-badge">
                <div>Total Box Units: <strong>{{ $c['totalPackedQty'] }} Unit(s)</strong> ({{ count($c['preparedItems']) }} Lines)</div>
                <div class="payment-mode">
                    @if($c['isPaid'])
                        <span style="color:#059669;">&#10004; PREPAID SHIPMENT</span>
                    @else
                        <span style="color:#dc2626;">&#9888; COD DUE: {{ $c['currency'] }} {{ number_format($c['totalDue'], 2) }}</span>
                    @endif
                </div>
            </div>
        </div>

        <div class="slip-section-bottom">
            <div class="dispatch-three-boxes">
                <div class="dispatch-box box-from">
                    <div class="box-tag">FROM</div>
                    <div class="box-code">{{ $c['originLogistics']['code'] }}</div>
                    <div class="box-sub" title="{{ $c['originLogistics']['name'] }}">{{ $c['originLogistics']['name'] }}</div>
                </div>

                <div class="dispatch-box box-to">
                    <div class="box-tag">TO</div>
                    <div class="box-code">{{ $c['destLogistics']['code'] }}</div>
                    <div class="box-sub" title="{{ $c['destLogistics']['name'] }}">{{ $c['destLogistics']['name'] }}</div>
                </div>

                <div class="dispatch-box box-qr">
                    @if(!empty($c['qrSvgMarkup']))
                        <img src="{{ $c['qrSvgMarkup'] }}" alt="Box QR Code" class="dispatch-qr-img">
                    @endif
                    <div class="box-tag" style="margin-top:1px;">BOX QR</div>
                </div>
            </div>

            <div class="slip-footer-notes">
                <div>&bull; Keep packing slip for warranty and return claims. Inspect seal upon delivery.</div>
                <div class="dispatch-tag">&#10004; DISPATCH VERIFIED</div>
            </div>
        </div>
    </div>

    {{-- PAGE 2: INVOICE & PACKING DETAILS (Strict A6 Base Card) --}}
    <div class="a6-slip-wrapper slip-page-2 {{ $c['layoutMode'] }} {{ $c['densityClass'] }}" @if($groupIdx === 0) id="page-2-invoice-details" @endif data-group-index="{{ $groupIdx }}">
        <div class="slip-section-top">
            <div class="slip-header">
                <div class="slip-brand">
                    @if(!empty($c['logoUrl']))
                        <img src="{{ $c['logoUrl'] }}" alt="{{ $c['companyName'] }}" class="slip-logo-img">
                    @else
                        <div class="slip-brand-text">{{ $c['companyName'] }}</div>
                    @endif
                </div>
                <div class="slip-doc-badge">
                    <div class="main-title">INVOICE &amp; DETAILS</div>
                    <div class="pkg-ref">DATE: {{ $c['orderDate'] }}</div>
                </div>
            </div>

            <table class="meta-grid">
                <tr>
                    <td><span class="meta-label">ORDER ID</span><span class="meta-val" title="{{ $c['orderDisplay'] }}">{{ $c['orderDisplayShort'] }}</span></td>
                    <td><span class="meta-label">PACKING SLIP</span><span class="meta-val" title="{{ $c['slipBadgeRefFull'] }}">{{ $c['slipBadgeRefShort'] }}</span></td>
                    <td><span class="meta-label">CUSTOMER</span><span class="meta-val" title="{{ $c['recipientName'] }}">{{ $c['recipientName'] }}</span></td>
                    <td><span class="meta-label">PAYMENT</span><span class="meta-val">{{ $c['isPaid'] ? 'PAID' : 'DUE / COD' }}</span></td>
                </tr>
            </table>
        </div>

        <div class="slip-section-middle">
            <div class="items-section-banner" style="margin-top:2px;">
                <span>DETAILED ITEM BREAKDOWN &amp; SPECIFICATIONS</span>
                <span>{{ count($c['preparedItems']) }} LINE(S)</span>
            </div>

            <table class="invoice-items-table">
                <thead>
                    <tr>
                        <th style="width:6%; text-align:center;">#</th>
                        @if($c['isMulti'])<th style="width:14%;">ORDER</th>@endif
                        <th style="width:44%;">PRODUCT &amp; SPECIFICATION</th>
                        <th style="width:16%;">CODE</th>
                        <th style="width:8%; text-align:center;">QTY</th>
                        <th style="width:12%; text-align:right;">PRICE</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($c['preparedItems'] as $itm)
                        <tr>
                            <td style="text-align:center; font-weight:bold;">{{ $itm['line'] }}</td>
                            @if($c['isMulti'])<td style="font-weight:bold; font-size:5.8pt;">{{ $itm['order_tag'] }}</td>@endif
                            <td>
                                <div style="font-weight:800; font-size:6.8pt; color:#000000;">{{ $itm['name'] }}</div>
                                @if(!empty($itm['rx']))<div style="font-size:5.6pt; color:#334155; margin-top:1px; font-weight:500;">{{ $itm['rx'] }}</div>@endif
                            </td>
                            <td style="font-family:monospace; font-size:6pt;">{{ $itm['barcode'] }}</td>
                            <td style="text-align:center; font-weight:bold;">{{ $itm['qty'] }}@if(!empty($itm['unit_code'])) {{ $itm['unit_code'] }}@endif</td>
                            <td style="text-align:right; font-weight:bold;">{{ $c['currency'] }} {{ number_format($itm['total'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <table class="invoice-summary-table">
                <tr><td class="sum-label">Total Units:</td><td class="sum-val">{{ $c['totalPackedQty'] }}</td></tr>
                <tr><td class="sum-label">Grand Total:</td><td class="sum-val">{{ $c['currency'] }} {{ number_format($c['grandTotal'], 2) }}</td></tr>
                <tr><td class="sum-label">Paid Amount:</td><td class="sum-val">{{ $c['currency'] }} {{ number_format($c['paidAmount'], 2) }}</td></tr>
                <tr><td class="sum-label" style="color:#dc2626;">Balance Due:</td><td class="sum-val" style="color:#dc2626;">{{ $c['currency'] }} {{ number_format($c['totalDue'], 2) }}</td></tr>
            </table>
        </div>

        <div class="slip-section-bottom">
            <div class="sign-line">
                <div>
                    <strong>{{ !empty($isOpticalProfile) ? 'Optical Lab Quality Checked' : 'Quality Checked & Packed' }}</strong><br>
                    <span>Inspected &amp; Packed by: _________________</span>
                </div>
                <div style="text-align:right;">
                    <strong>For {{ $c['returnTitle'] }}</strong><br>
                    <span>Authorized Signatory</span>
                </div>
            </div>
        </div>
    </div>
@endforeach
</div>

<script type="text/javascript">
(function () {
    const STORAGE_KEY = 'zolo_packing_slip_config_v1';
    const DEFAULT_PAPER_MODE = @json($defaultFrontendMode);
    const REQUESTED_PAPER_MODE = @json($explicitPaperMode);
    const IS_BULK_VIEW = @json($isBulkView);

    const PAPER_META = {
        'a5-dual':  { label: 'A5 Dual (2 Labels)',   perSheet: 2, sheetClass: 'sheet-a5-dual',    pageRule: '@page { size: A5 landscape; margin: 0; }', unitName: 'A5 Dual Sheet' },
        'a5-full':  { label: 'A5 Full (1 Large)',    perSheet: 1, sheetClass: 'sheet-a5-full',    pageRule: '@page { size: A5 portrait; margin: 0; }',  unitName: 'A5 Full Sheet' },
        'a5':       { label: 'A5 (1/2 Sheet)',       perSheet: 1, sheetClass: 'sheet-a5-half',    pageRule: '@page { size: A5 portrait; margin: 0; }',  unitName: 'A5 Sheet' },
        'a6':       { label: 'A6 / 4x6" Thermal',    perSheet: 1, sheetClass: 'sheet-a6',         pageRule: '@page { size: 105mm 148mm; margin: 0; }',  unitName: 'Thermal Label' },
        'a4-quad':  { label: 'A4 4-Up (4 Labels)',   perSheet: 4, sheetClass: 'sheet-a4-quad',    pageRule: '@page { size: A4 portrait; margin: 0; }',  unitName: 'A4 4-Up Sheet' },
        'a4':       { label: 'A4 (1/4th Sheet)',     perSheet: 1, sheetClass: 'sheet-a4-quarter', pageRule: '@page { size: A4 portrait; margin: 0; }',  unitName: 'A4 Sheet' },
        'a4-combo': { label: 'A4 (2-Up / Combo)',    perSheet: 2, sheetClass: 'sheet-a4-combo',   pageRule: '@page { size: A4 portrait; margin: 0; }',  unitName: 'A4 Sheet' }
    };

    let slipConfig = {
        showPackageTable: true,
        showItems: false,
        showPrices: true,
        showPayment: true,
        paperMode: DEFAULT_PAPER_MODE || 'a6',
        showPage1: true,
        showPage2: !IS_BULK_VIEW,
        zoom: '100'
    };

    let ALL_CARDS = [];

    function readCookieConfig() {
        try {
            const match = document.cookie.match(new RegExp('(?:^|; )' + STORAGE_KEY + '=([^;]*)'));
            if (match && match[1]) return JSON.parse(decodeURIComponent(match[1]));
        } catch (e) {}
        return null;
    }

    function normalizePaperMode(mode) {
        if (mode === 'a4-single') return 'a4-combo';
        if (mode === 'thermal-100mm' || mode === 'thermal_100mm') return 'a6';
        return PAPER_META[mode] ? mode : (PAPER_META[DEFAULT_PAPER_MODE] ? DEFAULT_PAPER_MODE : 'a6');
    }

    function updateDefaultBadge(justSaved) {
        const pill = document.getElementById('default-saved-pill');
        if (!pill) return;
        const meta = PAPER_META[normalizePaperMode(slipConfig.paperMode)];
        pill.innerHTML = justSaved ? ('&#10004; Default Updated: ' + meta.label) : ('&#10004; Default: ' + meta.label);
    }

    function saveSettings(showPulse) {
        try {
            const payload = JSON.stringify(slipConfig);
            localStorage.setItem(STORAGE_KEY, payload);
            document.cookie = STORAGE_KEY + '=' + encodeURIComponent(payload) + '; path=/; max-age=31536000; SameSite=Lax';
        } catch (e) {}
        updateDefaultBadge(!!showPulse);
    }

    function rebuildPrintSheets() {
        const container = document.getElementById('preview-container');
        const hiddenBin = document.getElementById('hidden-cards-bin');
        if (!container || !hiddenBin || !ALL_CARDS.length) return;

        const mode = normalizePaperMode(slipConfig.paperMode);
        const meta = PAPER_META[mode];
        const activeCards = [];

        ALL_CARDS.forEach(function (card) {
            const isP1 = card.classList.contains('slip-page-1');
            const isP2 = card.classList.contains('slip-page-2');
            if ((isP1 && slipConfig.showPage1) || (isP2 && slipConfig.showPage2)) {
                activeCards.push(card);
            } else {
                hiddenBin.appendChild(card);
            }
        });

        container.innerHTML = '';
        const summaryPill = document.getElementById('sheet-summary-pill');

        if (activeCards.length === 0) {
            const notice = document.createElement('div');
            notice.className = 'empty-preview-notice';
            notice.textContent = 'Enable "Slip" or "Invoice" in the Print controls above to preview and print.';
            container.appendChild(notice);
            if (summaryPill) summaryPill.textContent = '0 Pages';
            return;
        }

        let sheetCount = 0;
        for (let i = 0; i < activeCards.length; i += meta.perSheet) {
            const sheet = document.createElement('div');
            sheet.className = 'print-sheet ' + meta.sheetClass;
            for (let j = i; j < i + meta.perSheet && j < activeCards.length; j++) {
                sheet.appendChild(activeCards[j]);
            }
            container.appendChild(sheet);
            sheetCount++;
        }

        if (summaryPill) {
            const cardWord = activeCards.length === 1 ? 'Page' : 'Pages';
            const sheetWord = sheetCount === 1 ? meta.unitName : (meta.unitName + 's');
            summaryPill.textContent = activeCards.length + ' ' + cardWord + ' \u2022 ' + sheetCount + ' ' + sheetWord;
        }
    }

    function applyPackageTableVisibility(show, skipSave) {
        slipConfig.showPackageTable = !!show;
        document.body.classList.toggle('show-package-table', slipConfig.showPackageTable);
        document.body.classList.toggle('hide-package-table', !slipConfig.showPackageTable);
        ['toggle-item-visibility', 'toggle-price-visibility'].forEach(function (id) {
            const el = document.getElementById(id);
            if (!el) return;
            el.disabled = !slipConfig.showPackageTable;
            const lbl = el.closest('label');
            if (lbl) {
                lbl.style.opacity = slipConfig.showPackageTable ? '1' : '0.4';
                lbl.style.cursor = slipConfig.showPackageTable ? 'pointer' : 'not-allowed';
            }
        });
        if (!skipSave) saveSettings(true);
    }

    function applyItemVisibility(show, skipSave) {
        slipConfig.showItems = !!show;
        document.body.classList.toggle('show-item-details', slipConfig.showItems);
        if (!skipSave) saveSettings(true);
    }

    function applyPriceVisibility(show, skipSave) {
        slipConfig.showPrices = !!show;
        document.body.classList.toggle('show-prices', slipConfig.showPrices);
        document.body.classList.toggle('hide-prices', !slipConfig.showPrices);
        if (!skipSave) saveSettings(true);
    }

    function applyPaymentVisibility(show, skipSave) {
        slipConfig.showPayment = !!show;
        document.body.classList.toggle('hide-payment-status', !slipConfig.showPayment);
        if (!skipSave) saveSettings(true);
    }

    function applyPaperMode(mode, skipSave) {
        const normalized = normalizePaperMode(mode);
        slipConfig.paperMode = normalized;
        document.body.classList.remove('paper-mode-a6', 'paper-mode-a5', 'paper-mode-a5-full', 'paper-mode-a5-dual', 'paper-mode-a4', 'paper-mode-a4-quad', 'paper-mode-a4-combo');
        document.querySelectorAll('.btn-toggle-group button[data-paper]').forEach(function (b) {
            b.classList.toggle('active', b.getAttribute('data-paper') === normalized);
        });
        document.body.classList.add('paper-mode-' + normalized);
        const dynPageStyle = document.getElementById('dynamic-print-page-style');
        if (dynPageStyle && PAPER_META[normalized]) dynPageStyle.innerHTML = PAPER_META[normalized].pageRule;
        rebuildPrintSheets();
        if (!skipSave) saveSettings(true);
    }

    function applyPageVisibility(pageNum, show, skipSave) {
        if (pageNum === 1) {
            slipConfig.showPage1 = !!show;
            document.body.classList.toggle('hide-page-1', !slipConfig.showPage1);
        } else {
            slipConfig.showPage2 = !!show;
            if (IS_BULK_VIEW) slipConfig.bulkShowPage2 = !!show;
            document.body.classList.toggle('hide-page-2', !slipConfig.showPage2);
        }
        rebuildPrintSheets();
        if (!skipSave) saveSettings(true);
    }

    function applyZoom(zoom, skipSave) {
        slipConfig.zoom = (zoom === '115' || zoom === '130') ? zoom : '100';
        const container = document.getElementById('preview-container');
        if (!container) return;
        container.classList.remove('zoom-100', 'zoom-115', 'zoom-130');
        container.classList.add('zoom-' + slipConfig.zoom);
        document.querySelectorAll('.btn-toggle-group button[data-zoom]').forEach(function (b) {
            b.classList.toggle('active', b.getAttribute('data-zoom') === slipConfig.zoom);
        });
        if (!skipSave) saveSettings(true);
    }

    document.addEventListener('DOMContentLoaded', function () {
        ALL_CARDS = Array.from(document.querySelectorAll('#preview-container > .a6-slip-wrapper'));
        try {
            const saved = localStorage.getItem(STORAGE_KEY) ? JSON.parse(localStorage.getItem(STORAGE_KEY)) : readCookieConfig();
            if (saved && typeof saved === 'object') slipConfig = Object.assign(slipConfig, saved);
        } catch (e) {}

        if (IS_BULK_VIEW) {
            const params = new URLSearchParams(window.location.search);
            if (params.get('show_invoice') === '1') slipConfig.showPage2 = true;
            else if (params.get('show_invoice') === '0') slipConfig.showPage2 = false;
            else if (slipConfig.bulkShowPage2 !== undefined) slipConfig.showPage2 = !!slipConfig.bulkShowPage2;
            else slipConfig.showPage2 = false;
        }

        slipConfig.paperMode = REQUESTED_PAPER_MODE
            ? normalizePaperMode(REQUESTED_PAPER_MODE)
            : normalizePaperMode(slipConfig.paperMode);

        const elTable = document.getElementById('toggle-package-table');
        const elItems = document.getElementById('toggle-item-visibility');
        const elPrice = document.getElementById('toggle-price-visibility');
        const elPay = document.getElementById('toggle-payment-status');
        const elP1 = document.getElementById('toggle-page-1');
        const elP2 = document.getElementById('toggle-page-2');

        if (elTable) { elTable.checked = !!slipConfig.showPackageTable; elTable.addEventListener('change', function () { applyPackageTableVisibility(this.checked); }); }
        if (elItems) { elItems.checked = !!slipConfig.showItems; elItems.addEventListener('change', function () { applyItemVisibility(this.checked); }); }
        if (elPrice) { elPrice.checked = !!slipConfig.showPrices; elPrice.addEventListener('change', function () { applyPriceVisibility(this.checked); }); }
        if (elPay) { elPay.checked = !!slipConfig.showPayment; elPay.addEventListener('change', function () { applyPaymentVisibility(this.checked); }); }
        if (elP1) { elP1.checked = !!slipConfig.showPage1; elP1.addEventListener('change', function () { applyPageVisibility(1, this.checked); }); }
        if (elP2) { elP2.checked = !!slipConfig.showPage2; elP2.addEventListener('change', function () { applyPageVisibility(2, this.checked); }); }

        document.querySelectorAll('.btn-toggle-group button[data-paper]').forEach(function (btn) {
            btn.addEventListener('click', function () { applyPaperMode(this.getAttribute('data-paper')); });
        });
        document.querySelectorAll('.btn-toggle-group button[data-zoom]').forEach(function (btn) {
            btn.addEventListener('click', function () { applyZoom(this.getAttribute('data-zoom')); });
        });

        applyPackageTableVisibility(slipConfig.showPackageTable, true);
        applyItemVisibility(slipConfig.showItems, true);
        applyPriceVisibility(slipConfig.showPrices, true);
        applyPaymentVisibility(slipConfig.showPayment, true);
        applyPageVisibility(1, slipConfig.showPage1, true);
        applyPageVisibility(2, slipConfig.showPage2, true);
        applyPaperMode(slipConfig.paperMode, true);
        applyZoom(slipConfig.zoom, true);
        saveSettings(false);
    });
})();
</script>
</body>
</html>

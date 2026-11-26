<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Periodic Billing Summary ({{ ucfirst($mode) }})</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #0f172a; padding: 20px; }
        .no-print { margin-bottom: 14px; display: flex; justify-content: flex-end; }
        .btn { padding: 7px 14px; background: #0f766e; color: #fff; border: none; border-radius: 5px; font-weight: 700; cursor: pointer; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        .sub { color: #475569; font-size: 11.5px; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; }
        th { background: #f1f5f9; font-size: 11px; text-transform: uppercase; text-align: left; }
        .text-right { text-align: right; }
        tfoot th { background: #e2e8f0; font-weight: 800; }
        @media print { .no-print { display: none; } body { padding: 0; } @page { size: A4 portrait; margin: 12mm; } }
    </style>
</head>
<body>
    <div class="no-print"><button type="button" onclick="window.print()" class="btn">Print Statement</button></div>
    <h1>{{ $company?->trade_name ?: ($company?->legal_name ?? 'Billing Summary') }}</h1>
    <div class="sub">Consolidated {{ ucfirst($mode) }} Billing Report &bull; {{ $startDate }} to {{ $endDate }}</div>

    <table>
        <thead>
            <tr>
                <th>Period</th>
                <th class="text-right">GST Bills</th>
                <th class="text-right">GST Amount</th>
                <th class="text-right">Est / Non-GST</th>
                <th class="text-right">Estimate Amount</th>
                <th class="text-right">Returns</th>
                <th class="text-right">Net Billable</th>
                <th class="text-right">Paid</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $r)
                <tr>
                    <td>{{ $r['period'] }}</td>
                    <td class="text-right">{{ $r['gst_count'] }}</td>
                    <td class="text-right">{{ number_format($r['gst_total'], 2) }}</td>
                    <td class="text-right">{{ $r['estimate_count'] }}</td>
                    <td class="text-right">{{ number_format($r['estimate_total'], 2) }}</td>
                    <td class="text-right">{{ number_format($r['returns_total'], 2) }}</td>
                    <td class="text-right"><strong>{{ number_format($r['net_total'], 2) }}</strong></td>
                    <td class="text-right">{{ number_format($r['paid_total'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <th>Totals ({{ $totals['bill_count'] }} Bills)</th>
                <th></th>
                <th class="text-right">{{ number_format($totals['gst_total'], 2) }}</th>
                <th></th>
                <th class="text-right">{{ number_format($totals['estimate_total'], 2) }}</th>
                <th class="text-right">{{ number_format($totals['returns_total'], 2) }}</th>
                <th class="text-right">{{ number_format($totals['net_total'], 2) }}</th>
                <th class="text-right">{{ number_format($totals['paid_total'], 2) }}</th>
            </tr>
        </tfoot>
    </table>
</body>
</html>

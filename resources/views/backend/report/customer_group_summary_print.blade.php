<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Customer Group Summary - {{ $groupName }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #0f172a; padding: 20px; }
        .no-print { margin-bottom: 12px; display: flex; justify-content: space-between; }
        .btn { padding: 7px 14px; border-radius: 5px; border: none; font-weight: 700; cursor: pointer; text-decoration: none; font-size: 12px; }
        .btn-back { background: #475569; color: #fff; }
        .btn-print { background: #0f766e; color: #fff; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        .sub { color: #475569; font-size: 11.5px; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #cbd5e1; padding: 6px 8px; }
        th { background: #f1f5f9; font-size: 11px; text-transform: uppercase; text-align: left; }
        .text-right { text-align: right; }
        tfoot th { background: #e2e8f0; font-weight: 800; }
        @media print { .no-print { display: none; } body { padding: 0; } @page { size: A4 portrait; margin: 12mm; } }
    </style>
</head>
<body>
    <div class="no-print">
        <a href="{{ route('report.customer_group') }}" class="btn btn-back">&larr; Back</a>
        <button type="button" onclick="window.print()" class="btn btn-print">Print Summary</button>
    </div>

    <h1>{{ $company?->trade_name ?: ($company?->legal_name ?? 'Customer Group Summary') }}</h1>
    <div class="sub">Group: <strong>{{ $groupName }}</strong> &bull; Period: {{ $startingDate }} to {{ $endingDate }}</div>

    <table>
        <thead>
            <tr>
                <th>Customer / Party</th>
                <th>Phone</th>
                <th class="text-right">Bills</th>
                <th class="text-right">Sales Total</th>
                <th class="text-right">Paid</th>
                <th class="text-right">Returns</th>
                <th class="text-right">Net Balance Due</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    <td><strong>{{ $row['name'] }}</strong></td>
                    <td>{{ $row['phone'] ?: '—' }}</td>
                    <td class="text-right">{{ $row['bill_count'] }}</td>
                    <td class="text-right">{{ number_format($row['sales_total'], 2) }}</td>
                    <td class="text-right">{{ number_format($row['paid_total'], 2) }}</td>
                    <td class="text-right">{{ number_format($row['returns_total'], 2) }}</td>
                    <td class="text-right"><strong>{{ number_format($row['balance_due'], 2) }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center">No customer activity matched the selected period.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <th colspan="2">Grand Totals</th>
                <th class="text-right">{{ $totals['bill_count'] }}</th>
                <th class="text-right">{{ number_format($totals['sales_total'], 2) }}</th>
                <th class="text-right">{{ number_format($totals['paid_total'], 2) }}</th>
                <th class="text-right">{{ number_format($totals['returns_total'], 2) }}</th>
                <th class="text-right">{{ number_format($totals['balance_due'], 2) }}</th>
            </tr>
        </tfoot>
    </table>
</body>
</html>

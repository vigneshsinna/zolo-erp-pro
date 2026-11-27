<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} — {{ $letterhead['name'] }}</title>
    <style>
        @page { size: A4 {{ $landscape ? 'landscape' : 'portrait' }}; margin: 10mm; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, Arial, Helvetica, sans-serif; font-size: {{ count($headers) > 10 ? '7.5pt' : '8.5pt' }}; color: #0f172a; margin: 0; padding: 0; }
        .lh-table { width: 100%; border-collapse: collapse; border-bottom: 2px solid #0f172a; margin-bottom: 8px; }
        .lh-table td { border: 0; padding: 0 0 6px 0; vertical-align: top; }
        .lh-logo { width: 72px; padding-right: 10px !important; }
        .lh-logo img { max-width: 68px; max-height: 40px; }
        .lh-name { font-size: 13pt; font-weight: bold; color: #0f172a; line-height: 1.2; }
        .lh-line { font-size: 8pt; color: #475569; line-height: 1.35; }
        .lh-stamp { text-align: right; font-size: 7.5pt; color: #64748b; white-space: nowrap; }
        .rep-title { text-align: center; font-size: 11pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4px; margin: 6px 0 3px; color: #0f172a; }
        .rep-meta { text-align: center; font-size: 8pt; color: #475569; margin-bottom: 8px; }
        .rep-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .rep-table thead th { background: #f1f5f9; color: #0f172a; border: 1px solid #cbd5e1; padding: 4px 5px; font-size: 7pt; font-weight: bold; text-transform: uppercase; text-align: left; word-wrap: break-word; }
        .rep-table tbody td { border: 1px solid #cbd5e1; padding: 4px 5px; vertical-align: top; word-wrap: break-word; }
        .rep-table tbody tr.zebra td { background: #f8fafc; }
        .rep-table tfoot td { background: #f1f5f9; border: 1px solid #cbd5e1; border-top: 2px solid #0f172a; padding: 5px; font-weight: bold; }
        .num { text-align: right !important; }
        .empty { text-align: center; color: #64748b; padding: 14px; }
        .rep-foot { margin-top: 8px; font-size: 7.5pt; color: #64748b; width: 100%; border-collapse: collapse; }
        .rep-foot td { border: 0; padding: 0; }
    </style>
</head>
<body>
    <table class="lh-table">
        <tr>
            @if(!empty($letterhead['logo_data_uri']))
                <td class="lh-logo"><img src="{{ $letterhead['logo_data_uri'] }}" alt=""></td>
            @endif
            <td>
                <div class="lh-name">{{ $letterhead['name'] }}</div>
                @if(!empty($letterhead['legal_name']))<div class="lh-line">{{ $letterhead['legal_name'] }}</div>@endif
                @if(!empty($letterhead['address']))<div class="lh-line">{{ $letterhead['address'] }}</div>@endif
                @if(!empty($letterhead['contact_line']))<div class="lh-line">{{ $letterhead['contact_line'] }}</div>@endif
            </td>
            <td class="lh-stamp">
                @if(!empty($letterhead['fy']))<div>{{ $letterhead['fy'] }}</div>@endif
                <div>Printed {{ $letterhead['printed_at'] }}</div>
                @if(!empty($letterhead['printed_by']))<div>By {{ $letterhead['printed_by'] }}</div>@endif
            </td>
        </tr>
    </table>

    <div class="rep-title">{{ $title }}</div>
    @php
        $metaStrings = [];
        foreach ($filters as $label => $value) {
            if ($value !== '' && $value !== null) {
                $metaStrings[] = $label . ': ' . $value;
            }
        }
    @endphp
    @if(!empty($metaStrings))
        <div class="rep-meta">{{ implode('   ·   ', $metaStrings) }}</div>
    @endif

    <table class="rep-table">
        <thead>
            <tr>
                @foreach($headers as $i => $h)
                    <th class="{{ !empty($numericCols[$i]) ? 'num' : '' }}">{{ $h }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $rIdx => $row)
                <tr class="{{ ($rIdx % 2) === 1 ? 'zebra' : '' }}">
                    @foreach($headers as $i => $h)
                        @php
                            $val = $row[$i] ?? '';
                            $isNum = !empty($numericCols[$i]);
                            if ($isNum && !empty($groupedCols[$i]) && preg_match('/^-?\d+(\.\d+)?$/', str_replace([',', '₹', ' '], '', (string) $val))) {
                                $val = number_format((float) str_replace([',', '₹', ' '], '', (string) $val), $decimalsByCol[$i] ?? 2);
                            }
                        @endphp
                        <td class="{{ $isNum ? 'num' : '' }}">{{ $val }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ max(1, count($headers)) }}" class="empty">No records matched the selected filters.</td></tr>
            @endforelse
        </tbody>
        @if(!empty($totals))
            <tfoot>
                <tr>
                    @foreach($headers as $i => $h)
                        @php
                            $tval = $totals[$i] ?? '';
                            $isNum = !empty($numericCols[$i]);
                            if ($isNum && !empty($groupedCols[$i]) && preg_match('/^-?\d+(\.\d+)?$/', str_replace([',', '₹', ' '], '', (string) $tval))) {
                                $tval = number_format((float) str_replace([',', '₹', ' '], '', (string) $tval), $decimalsByCol[$i] ?? 2);
                            }
                        @endphp
                        <td class="{{ $isNum ? 'num' : '' }}">{{ $tval }}</td>
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>

    <table class="rep-foot">
        <tr>
            <td>{{ count($rows) }} {{ count($rows) === 1 ? 'record' : 'records' }}</td>
            <td style="text-align:right;">{{ $letterhead['name'] }} &mdash; End of report</td>
        </tr>
    </table>
</body>
</html>

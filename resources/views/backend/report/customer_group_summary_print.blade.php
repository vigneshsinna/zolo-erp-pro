@extends('backend.reports.layouts.global-print')

@section('title', 'Customer Group Summary - ' . $groupName)
@section('report_title', 'Customer Group Summary')
@section('report_meta')
    <span><b>Group:</b> {{ $groupName }}</span>
    <span><b>Period:</b> {{ $startingDate }} to {{ $endingDate }}</span>
@endsection

@section('actions')
    <a href="{{ route('report.customer_group') }}" class="erp-report-btn erp-report-btn-secondary">&larr; Back</a>
    <a href="{{ route('report.customerGroupExcel', request()->only(['customer_group_id', 'starting_date', 'ending_date'])) }}" class="erp-report-btn erp-report-btn-secondary">Export Excel</a>
    <button type="button" onclick="window.print()" class="erp-report-btn erp-report-btn-primary">Print Summary</button>
@endsection

@section('content')
    <table class="erp-print-table">
        <thead>
            <tr>
                <th>Customer / Party</th>
                <th>Phone</th>
                <th class="num">Bills</th>
                <th class="num">Sales Total</th>
                <th class="num">Paid</th>
                <th class="num">Returns</th>
                <th class="num">Net Balance Due</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    <td><strong>{{ $row['name'] }}</strong></td>
                    <td>{{ $row['phone'] ?: '—' }}</td>
                    <td class="num">{{ $row['bill_count'] }}</td>
                    <td class="num">{{ number_format($row['sales_total'], 2) }}</td>
                    <td class="num">{{ number_format($row['paid_total'], 2) }}</td>
                    <td class="num">{{ number_format($row['returns_total'], 2) }}</td>
                    <td class="num"><strong>{{ number_format($row['balance_due'], 2) }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="7" class="erp-print-empty">No customer activity matched the selected period.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2">Grand Totals</td>
                <td class="num">{{ $totals['bill_count'] }}</td>
                <td class="num">{{ number_format($totals['sales_total'], 2) }}</td>
                <td class="num">{{ number_format($totals['paid_total'], 2) }}</td>
                <td class="num">{{ number_format($totals['returns_total'], 2) }}</td>
                <td class="num">{{ number_format($totals['balance_due'], 2) }}</td>
            </tr>
        </tfoot>
    </table>
@endsection

@section('end_note')
    <div class="erp-print-end"><span>{{ count($rows) }} {{ count($rows) === 1 ? 'record' : 'records' }}</span><span>— End of report —</span></div>
@endsection

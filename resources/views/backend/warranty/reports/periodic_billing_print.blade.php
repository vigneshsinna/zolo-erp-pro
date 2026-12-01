@extends('backend.reports.layouts.global-print')

@section('title', 'Periodic Billing Summary (' . ucfirst($mode) . ')')
@section('page_class', 'erp-print-wide')
@section('report_title', 'Consolidated ' . ucfirst($mode) . ' Billing Summary')
@section('report_meta')
    <span><b>Mode:</b> {{ ucfirst($mode) }}</span>
    <span><b>Period:</b> {{ $startDate }} to {{ $endDate }}</span>
@endsection

@section('actions')
    <a href="{{ route('warranty.reports.periodic_billing', request()->except('print')) }}" class="erp-report-btn erp-report-btn-secondary">&larr; Back</a>
    <a href="{{ route('warranty.reports.periodic_billing', array_merge(request()->except('print'), ['export' => 'excel'])) }}" class="erp-report-btn erp-report-btn-secondary">Export Excel</a>
    <a href="{{ route('warranty.reports.periodic_billing', array_merge(request()->except('print'), ['export' => 'pdf'])) }}" class="erp-report-btn erp-report-btn-secondary">Export PDF</a>
    <button type="button" onclick="window.print()" class="erp-report-btn erp-report-btn-primary">Print Statement</button>
@endsection

@section('content')
    <table class="erp-print-table">
        <thead>
            <tr>
                <th>Period</th>
                <th class="num">GST Bills</th>
                <th class="num">GST Amount</th>
                <th class="num">Est / Non-GST</th>
                <th class="num">Estimate Amount</th>
                <th class="num">Returns</th>
                <th class="num">Net Billable</th>
                <th class="num">Paid</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td>{{ $r['period'] }}</td>
                    <td class="num">{{ $r['gst_count'] }}</td>
                    <td class="num">{{ number_format($r['gst_total'], 2) }}</td>
                    <td class="num">{{ $r['estimate_count'] }}</td>
                    <td class="num">{{ number_format($r['estimate_total'], 2) }}</td>
                    <td class="num">{{ number_format($r['returns_total'], 2) }}</td>
                    <td class="num"><strong>{{ number_format($r['net_total'], 2) }}</strong></td>
                    <td class="num">{{ number_format($r['paid_total'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="erp-print-empty">No billing records found for this period.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td>Totals ({{ $totals['bill_count'] }} Bills)</td>
                <td></td>
                <td class="num">{{ number_format($totals['gst_total'], 2) }}</td>
                <td></td>
                <td class="num">{{ number_format($totals['estimate_total'], 2) }}</td>
                <td class="num">{{ number_format($totals['returns_total'], 2) }}</td>
                <td class="num">{{ number_format($totals['net_total'], 2) }}</td>
                <td class="num">{{ number_format($totals['paid_total'], 2) }}</td>
            </tr>
        </tfoot>
    </table>
@endsection

@section('end_note')
    <div class="erp-print-end"><span>{{ count($rows) }} {{ count($rows) === 1 ? 'period' : 'periods' }}</span><span>— End of report —</span></div>
@endsection

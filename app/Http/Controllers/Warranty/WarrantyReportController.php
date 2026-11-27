<?php

namespace App\Http\Controllers\Warranty;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Warranty;
use App\Services\Platform\CompanyContext;
use App\Services\Reports\GlobalReportExportService;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WarrantyReportController extends Controller
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
        private readonly GlobalReportExportService $reportExporter,
    ) {
    }

    private function context(Request $request): CompanyContext
    {
        return $request->attributes->get(CompanyContext::class);
    }

    public function register(Request $request)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);

        $query = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'product', 'category', 'sale'])
            ->orderByDesc('purchase_date')
            ->orderByDesc('id');

        if ($request->filled('date_from')) {
            $query->whereDate('purchase_date', '>=', (string) $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('purchase_date', '<=', (string) $request->input('date_to'));
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->input('category_id'));
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->input('product_id'));
        }
        if ($request->filled('search')) {
            $query->search((string) $request->input('search'));
        }

        $status = (string) $request->input('status', 'all');
        $today = now()->toDateString();
        if (in_array($status, ['expiring_30', 'expiring_60', 'expiring_90'], true)) {
            $days = (int) substr($status, 9);
            $query->expiringSoon($days);
        } elseif ($status === 'expired') {
            $query->where(function ($q) use ($today) {
                $q->where('status', Warranty::STATUS_EXPIRED)
                    ->orWhere(fn ($q2) => $q2->where('status', Warranty::STATUS_ACTIVE)->whereDate('expiry_date', '<', $today));
            });
        } elseif ($status !== 'all' && in_array($status, Warranty::STATUSES, true)) {
            $query->where('status', $status);
        }

        $exportFormat = (string) $request->input('export', '');
        if ($exportFormat === 'csv') {
            $rows = $query->limit(5000)->get();

            return $this->streamRegisterCsv($rows);
        }
        if (in_array($exportFormat, ['excel', 'xlsx', 'pdf'], true)) {
            $exportRows = $query->limit(5000)->get();
            $headers = ['Serial No', 'Product', 'Category', 'Retailer', 'End User', 'Phone', 'Order Ref', 'Job/Lab No', 'Purchase Date', 'Months', 'Expiry Date', 'Status'];
            $body = $exportRows->map(fn ($row) => [
                $row->serial_number,
                $row->product_name,
                $row->category?->name ?? '—',
                $row->retailer_display_name,
                $row->end_user_name,
                $row->end_user_phone ?? '—',
                $row->sale_order_no ?? '—',
                $row->lab_no ?? '—',
                $row->purchase_date?->format('Y-m-d') ?? '—',
                $row->warranty_months,
                $row->expiry_date?->format('Y-m-d') ?? '—',
                ucfirst(str_replace('_', ' ', (string) $row->effective_status)),
            ])->all();
            $filters = array_filter([
                'From' => $request->input('date_from'),
                'To' => $request->input('date_to'),
                'Status' => $status !== 'all' ? ucfirst(str_replace('_', ' ', $status)) : null,
            ]);

            return $exportFormat === 'pdf'
                ? $this->reportExporter->downloadPdf('Warranty Register & Expiry Report', $headers, $body, null, $filters, $context)
                : $this->reportExporter->downloadExcel('Warranty Register & Expiry Report', $headers, $body, null, $filters, $context);
        }

        $rows = $query->paginate(30)->withQueryString();
        $base = Warranty::withoutGlobalScopes()->where('company_id', $context->companyId);
        $summary = [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('status', Warranty::STATUS_ACTIVE)->whereDate('expiry_date', '>=', $today)->count(),
            'expiring_30' => (clone $base)->expiringSoon(30)->count(),
            'expired' => (clone $base)->where(function ($q) use ($today) {
                $q->where('status', Warranty::STATUS_EXPIRED)
                    ->orWhere(fn ($q2) => $q2->where('status', Warranty::STATUS_ACTIVE)->whereDate('expiry_date', '<', $today));
            })->count(),
        ];

        $customers = Customer::withoutGlobalScopes()->where('company_id', $context->companyId)->orderBy('name')->get(['id', 'name']);
        $categories = Category::withoutGlobalScopes()->where('company_id', $context->companyId)->orderBy('name')->get(['id', 'name']);
        $products = Product::withoutGlobalScopes()->where('company_id', $context->companyId)->orderBy('name')->get(['id', 'name', 'code']);

        return view('backend.warranty.reports.warranty_register', compact('rows', 'summary', 'customers', 'categories', 'products', 'config'));
    }

    public function claims(Request $request)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);

        $query = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where(function ($q) {
                $q->whereNotNull('claim_date')
                    ->orWhereIn('status', [Warranty::STATUS_UNDER_CLAIM, Warranty::STATUS_APPROVED, Warranty::STATUS_REJECTED, Warranty::STATUS_RESOLVED]);
            })
            ->with(['customer', 'product', 'category'])
            ->orderByDesc('claim_date')
            ->orderByDesc('id');

        if ($request->filled('date_from')) {
            $query->whereDate('claim_date', '>=', (string) $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('claim_date', '<=', (string) $request->input('date_to'));
        }
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }

        $claims = $query->get();

        $totalClaims = $claims->count();
        $resolvedClaims = $claims->where('status', Warranty::STATUS_RESOLVED);
        $approvedClaims = $claims->where('status', Warranty::STATUS_APPROVED);
        $openClaims = $claims->where('status', Warranty::STATUS_UNDER_CLAIM);

        $tatDaysList = $resolvedClaims
            ->filter(fn ($c) => $c->claim_date !== null && $c->updated_at !== null)
            ->map(fn ($c) => max(0, $c->claim_date->diffInDays($c->updated_at->startOfDay())));

        $metrics = [
            'total_claims' => $totalClaims,
            'open_claims' => $openClaims->count(),
            'approved_claims' => $approvedClaims->count(),
            'resolved_claims' => $resolvedClaims->count(),
            'resolution_rate' => $totalClaims > 0 ? round(($resolvedClaims->count() / $totalClaims) * 100, 1) : 0.0,
            'avg_tat_days' => $tatDaysList->isNotEmpty() ? round($tatDaysList->avg(), 1) : 0.0,
        ];

        $productBreakdown = $claims->groupBy('product_name')->map(function ($group, $name) {
            return [
                'product_name' => $name,
                'total' => $group->count(),
                'open' => $group->where('status', Warranty::STATUS_UNDER_CLAIM)->count(),
                'approved' => $group->where('status', Warranty::STATUS_APPROVED)->count(),
                'rejected' => $group->where('status', Warranty::STATUS_REJECTED)->count(),
                'resolved' => $group->where('status', Warranty::STATUS_RESOLVED)->count(),
            ];
        })->values();

        $customers = Customer::withoutGlobalScopes()->where('company_id', $context->companyId)->orderBy('name')->get(['id', 'name']);

        $exportFormat = (string) $request->input('export', '');
        if (in_array($exportFormat, ['excel', 'xlsx', 'pdf'], true)) {
            $headers = ['Serial No', 'Product', 'Retailer', 'End User', 'Claim Date', 'Status', 'Issue / Notes'];
            $body = $claims->map(fn ($c) => [
                $c->serial_number,
                $c->product_name,
                $c->retailer_display_name,
                $c->end_user_name,
                $c->claim_date?->format('Y-m-d') ?? '—',
                ucfirst(str_replace('_', ' ', (string) $c->status)),
                $c->claim_reason ?: ($c->resolution_notes ?? '—'),
            ])->all();
            $filters = array_filter([
                'From' => $request->input('date_from'),
                'To' => $request->input('date_to'),
                'Stage' => ($request->filled('status') && $request->input('status') !== 'all') ? ucfirst(str_replace('_', ' ', (string) $request->input('status'))) : null,
            ]);

            return $exportFormat === 'pdf'
                ? $this->reportExporter->downloadPdf('Warranty Claims & Turnaround Report', $headers, $body, null, $filters, $context)
                : $this->reportExporter->downloadExcel('Warranty Claims & Turnaround Report', $headers, $body, null, $filters, $context);
        }

        return view('backend.warranty.reports.warranty_claims', compact('claims', 'metrics', 'productBreakdown', 'customers', 'config'));
    }

    public function periodicBilling(Request $request)
    {
        $context = $this->context($request);
        $mode = in_array($request->input('mode'), ['daily', 'monthly', 'yearly'], true) ? $request->input('mode') : 'monthly';
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);
        $startDate = (string) $request->input('start_date', sprintf('%04d-%02d-01', $year, $month));
        $endDate = (string) $request->input('end_date', date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $month))));
        $customerId = $request->filled('customer_id') ? (int) $request->input('customer_id') : null;
        $customerGroupId = $request->filled('customer_group_id') ? (int) $request->input('customer_group_id') : null;

        if ($mode === 'daily' && !$request->filled('start_date')) {
            $startDate = now()->startOfMonth()->toDateString();
            $endDate = now()->endOfMonth()->toDateString();
        } elseif ($mode === 'yearly' && !$request->filled('start_date')) {
            $startDate = sprintf('%04d-01-01', $year);
            $endDate = sprintf('%04d-12-31', $year);
        }

        $salesQuery = Sale::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->whereNull('deleted_at')
            ->whereNull('reversed_at')
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->with(['customer']);

        if ($customerId) {
            $salesQuery->where('customer_id', $customerId);
        } elseif ($customerGroupId) {
            $groupCustIds = Customer::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->where('customer_group_id', $customerGroupId)
                ->pluck('id');
            $salesQuery->whereIn('customer_id', $groupCustIds);
        }

        $sales = $salesQuery->orderBy('created_at')->orderBy('id')->get();
        $hasIsNonGst = app(SchemaCache::class)->hasColumn(DB::connection(), 'sales', 'is_non_gst');

        $isEstimate = fn ($sale) => ($hasIsNonGst && !empty($sale->is_non_gst)) || ((float) ($sale->total_tax ?? 0) <= 0 && (float) ($sale->order_tax ?? 0) <= 0);

        $returnsByPeriod = [];
        if (Schema::hasTable('returns')) {
            $retQuery = DB::table('returns')
                ->where('company_id', $context->companyId)
                ->whereDate('created_at', '>=', $startDate)
                ->whereDate('created_at', '<=', $endDate);
            if ($customerId) {
                $retQuery->where('customer_id', $customerId);
            }
            foreach ($retQuery->get(['created_at', 'grand_total']) as $ret) {
                $periodKey = match ($mode) {
                    'daily' => substr((string) $ret->created_at, 0, 10),
                    'yearly' => substr((string) $ret->created_at, 0, 4),
                    default => substr((string) $ret->created_at, 0, 7),
                };
                $returnsByPeriod[$periodKey] = ($returnsByPeriod[$periodKey] ?? 0.0) + (float) $ret->grand_total;
            }
        }

        $buckets = [];
        foreach ($sales as $sale) {
            $dt = (string) ($sale->created_at?->toDateString() ?? substr((string) $sale->created_at, 0, 10));
            $key = match ($mode) {
                'daily' => $dt,
                'yearly' => substr($dt, 0, 4),
                default => substr($dt, 0, 7),
            };
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'period' => $key,
                    'gst_count' => 0,
                    'gst_total' => 0.0,
                    'gst_tax' => 0.0,
                    'estimate_count' => 0,
                    'estimate_total' => 0.0,
                    'returns_total' => (float) ($returnsByPeriod[$key] ?? 0.0),
                    'gross_total' => 0.0,
                    'net_total' => 0.0,
                    'paid_total' => 0.0,
                ];
            }
            $amt = (float) ($sale->grand_total ?? 0);
            $tax = (float) ($sale->total_tax ?? 0) + (float) ($sale->order_tax ?? 0);
            if ($isEstimate($sale)) {
                $buckets[$key]['estimate_count']++;
                $buckets[$key]['estimate_total'] += $amt;
            } else {
                $buckets[$key]['gst_count']++;
                $buckets[$key]['gst_total'] += $amt;
                $buckets[$key]['gst_tax'] += $tax;
            }
            $buckets[$key]['gross_total'] += $amt;
            $buckets[$key]['paid_total'] += (float) ($sale->paid_amount ?? 0);
        }

        ksort($buckets);
        foreach ($buckets as &$b) {
            $b['net_total'] = round($b['gross_total'] - $b['returns_total'], 2);
        }
        unset($b);

        $rows = array_values($buckets);
        $totals = [
            'gst_total' => array_sum(array_column($rows, 'gst_total')),
            'gst_tax' => array_sum(array_column($rows, 'gst_tax')),
            'estimate_total' => array_sum(array_column($rows, 'estimate_total')),
            'returns_total' => array_sum(array_column($rows, 'returns_total')),
            'net_total' => array_sum(array_column($rows, 'net_total')),
            'paid_total' => array_sum(array_column($rows, 'paid_total')),
            'bill_count' => $sales->count(),
        ];

        $company = Company::find($context->companyId);
        $customers = Customer::withoutGlobalScopes()->where('company_id', $context->companyId)->orderBy('name')->get(['id', 'name']);
        $customerGroups = Schema::hasTable('customer_groups')
            ? CustomerGroup::where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            : collect();

        $exportFormat = (string) $request->input('export', '');
        if (in_array($exportFormat, ['excel', 'xlsx', 'pdf'], true)) {
            $headers = ['Period', 'GST Bills', 'GST Amount', 'Est / Non-GST', 'Estimate Amount', 'Returns', 'Net Billable', 'Paid'];
            $body = array_map(fn ($r) => [
                $r['period'],
                $r['gst_count'],
                number_format((float) $r['gst_total'], 2, '.', ''),
                $r['estimate_count'],
                number_format((float) $r['estimate_total'], 2, '.', ''),
                number_format((float) $r['returns_total'], 2, '.', ''),
                number_format((float) $r['net_total'], 2, '.', ''),
                number_format((float) $r['paid_total'], 2, '.', ''),
            ], $rows);
            $footer = [
                'Totals (' . $totals['bill_count'] . ' Bills)',
                '',
                number_format((float) $totals['gst_total'], 2, '.', ''),
                '',
                number_format((float) $totals['estimate_total'], 2, '.', ''),
                number_format((float) $totals['returns_total'], 2, '.', ''),
                number_format((float) $totals['net_total'], 2, '.', ''),
                number_format((float) $totals['paid_total'], 2, '.', ''),
            ];
            $filters = ['Mode' => ucfirst($mode), 'Period' => $startDate . ' to ' . $endDate];
            $title = 'Consolidated ' . ucfirst($mode) . ' Billing Summary';

            return $exportFormat === 'pdf'
                ? $this->reportExporter->downloadPdf($title, $headers, $body, $footer, $filters, $context, $company)
                : $this->reportExporter->downloadExcel($title, $headers, $body, $footer, $filters, $context, $company);
        }

        if ($request->boolean('print')) {
            $letterhead = $this->reportExporter->letterhead($context, $company);

            return view('backend.warranty.reports.periodic_billing_print', compact(
                'rows', 'totals', 'mode', 'startDate', 'endDate', 'company', 'letterhead'
            ));
        }

        return view('backend.warranty.reports.periodic_billing', compact(
            'rows', 'totals', 'mode', 'year', 'month', 'startDate', 'endDate', 'customerId', 'customerGroupId', 'customers', 'customerGroups'
        ));
    }

    private function streamRegisterCsv($rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Serial No', 'Product', 'Category', 'Retailer', 'End User', 'End User Phone', 'Order Ref', 'Job/Lab No', 'Purchase Date', 'Months', 'Expiry Date', 'Status']);
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->serial_number,
                    $row->product_name,
                    $row->category?->name ?? '',
                    $row->retailer_display_name,
                    $row->end_user_name,
                    $row->end_user_phone ?? '',
                    $row->sale_order_no ?? '',
                    $row->lab_no ?? '',
                    $row->purchase_date?->format('Y-m-d'),
                    $row->warranty_months,
                    $row->expiry_date?->format('Y-m-d'),
                    $row->effective_status,
                ]);
            }
            fclose($out);
        }, 'warranty-register-' . now()->format('Ymd') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}

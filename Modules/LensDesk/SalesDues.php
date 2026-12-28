<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Http\Controllers\DueManagementController;
use App\Models\{Company, Customer, Payment, Sale, Supplier, Warehouse};
use App\Services\Accounting\SettlementAccountService;
use App\Services\Platform\CompanyContextResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Keep the ERP's payment methods and view. Only the sales read model changes.
final class SalesDues extends DueManagementController
{
    public function index(Request $request)
    {
        if (!$request->attributes->get(self::class) || $request->input('tab', 'sales') !== 'sales') {
            return parent::index($request);
        }
        $context = app(CompanyContextResolver::class)->forActor();
        $companyId = $context->companyId;
        $tab = 'sales';
        $search = trim((string) $request->input('search', ''));
        $partyId = $request->filled('party_id') ? (int) $request->party_id : null;
        $billId = $request->filled('bill_id') ? (int) $request->bill_id : ($request->filled('bill') ? (int) $request->bill : null);
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $warehouseId = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        $dueFilter = $request->input('due_filter', 'all'); // 'all', 'overdue', 'unpaid', 'partial'

        // View mode persistence: remember last clicked view mode in session
        if ($request->has('view')) {
            $viewMode = $request->input('view') === 'party_wise' ? 'party_wise' : 'bill_wise';
            session(['dues_view_mode' => $viewMode]);
        } else {
            $viewMode = session('dues_view_mode', 'bill_wise');
        }

        $today = Carbon::today();
        $rows = collect();

        $totalDue = 0.0;
        $totalOverdue = 0.0;
        $uniqueParties = collect();

        $query = Sale::visibleIn($context)
            ->select(['id', 'company_id', 'reference_no', 'warehouse_id', 'customer_id', 'grand_total', 'paid_amount', 'created_at', 'credit_days'])
            ->with(['customer:id,name,phone_number,city,credit_days', 'warehouse:id,name'])
            ->whereNotNull('posted_at')
            ->whereNull('reversed_at')
            ->whereRaw('grand_total > paid_amount + 0.009');

        if ($billId) {
            $query->where('id', $billId);
        }
        if ($partyId) {
            $query->where('customer_id', $partyId);
        }
        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }
        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        }
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('reference_no', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone_number', 'like', "%{$search}%");
                  });
                if (is_numeric($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        $sales = $query->orderBy('customer_id', 'asc')->orderBy('created_at', 'asc')->orderBy('id', 'asc')->get();


        $returns = collect();
        foreach ($sales->pluck('id')->chunk(1000) as $ids) {
            $returns = $returns->union(DB::table('returns')->where('company_id', $companyId)
                ->whereIn('sale_id', $ids)->groupBy('sale_id')
                ->selectRaw('sale_id, SUM(grand_total / COALESCE(exchange_rate, 1)) AS returned')
                ->pluck('returned', 'sale_id'));
        }

        foreach ($sales as $sale) {
            $returned = (float) $returns->get($sale->id, 0);
            $billed = (float) $sale->grand_total;
            $paid = (float) ($sale->paid_amount ?? 0);
            $due = max(0.0, $billed - $returned - $paid);

            if ($due <= 0.009) {
                continue;
            }

            $creditDays = (int) ($sale->credit_days ?? $sale->customer?->credit_days ?? 30);
            $invoiceDate = Carbon::parse($sale->created_at);
            $dueDate = (clone $invoiceDate)->addDays($creditDays);
            $isOverdue = $today->greaterThan($dueDate);
            $daysOverdue = $isOverdue ? (int) $dueDate->diffInDays($today, false) : 0;
            $daysLeft = !$isOverdue ? (int) $today->diffInDays($dueDate, false) : 0;

            if ($dueFilter === 'overdue' && !$isOverdue) continue;
            if ($dueFilter === 'unpaid' && $paid > 0.009) continue;
            if ($dueFilter === 'partial' && $paid <= 0.009) continue;

            $totalDue += $due;
            if ($isOverdue) {
                $totalOverdue += $due;
            }
            if ($sale->customer_id) {
                $uniqueParties->put($sale->customer_id, true);
            }

            $sale->billed_amt = $billed;
            $sale->returned_amt = $returned;
            $sale->paid_amt = $paid;
            $sale->due_amt = $due;
            $sale->due_date_formatted = $dueDate->format('d-m-Y');
            $sale->due_date_raw = $dueDate->format('Y-m-d');
            $sale->is_overdue = $isOverdue;
            $sale->days_overdue = $daysOverdue;
            $sale->days_left = $daysLeft;
            $sale->party_id = $sale->customer_id;
            $sale->party_name = $sale->customer?->name ?? 'Walk-in Customer';
            $sale->party_phone = $sale->customer?->phone_number ?? '';
            $sale->party_city = $sale->customer?->city ?? '';
            $sale->warehouse_title = $sale->warehouse?->name ?? '—';
            $sale->doc_type = 'Sale Invoice';

            $rows->push($sale);
        }
        // If party-wise view is requested, group by party
        $partyGroups = collect();
        if ($viewMode === 'party_wise') {
            $partyGroups = $rows->groupBy('party_id')->map(function ($items) {
                $name = $items->first()->party_name;
                // Ensure date-wise ordering (oldest bill first for FIFO display)
                $sortedBills = $items->sortBy('created_at')->values();
                return (object) [
                    'party_name' => $name,
                    'party_phone' => $items->first()->party_phone,
                    'party_city' => $items->first()->party_city,
                    'party_id' => $items->first()->party_id,
                    'bill_count' => $items->count(),
                    'total_billed' => $items->sum('billed_amt'),
                    'total_paid' => $items->sum('paid_amt'),
                    'total_due' => $items->sum('due_amt'),
                    'has_overdue' => $items->contains('is_overdue', true),
                    'bills' => $sortedBills->map(fn($b) => [
                        'id' => $b->id,
                        'ref' => $b->reference_no,
                        'date' => date('d-m-Y', strtotime($b->created_at)),
                        'billed' => (float)$b->billed_amt,
                        'paid' => (float)$b->paid_amt,
                        'due' => (float)$b->due_amt,
                        'due_date' => $b->due_date_formatted,
                        'is_overdue' => (bool)$b->is_overdue,
                        'days_overdue' => (int)($b->days_overdue ?? 0),
                        'days_left' => (int)($b->days_left ?? 0),
                    ])->values()->all(),
                    'items' => $items,
                ];
            })->values();
        }

        // Active settlement accounts (cash & bank leaf accounts)
        $accounts = app(SettlementAccountService::class)->options($context);

        $customers = Customer::where('is_active', true)
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name', 'phone_number']);

        $suppliers = Supplier::where('is_active', true)
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name', 'phone_number']);

        $warehouses = Warehouse::where('is_active', true)
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get(['id', 'name']);

        $company = Company::find($companyId);
        $generalSetting = cache()->get('general_setting') ?? DB::table('general_settings')->first();

        // Historical settlement payments & receipts register for current company & tab
        $historicalQuery = Payment::visibleIn($context)
            ->with(['account'])
            ->orderByDesc('payment_at')
            ->orderByDesc('id');

        $historicalQuery->where('sale_id', '>', 0)->with('sale.customer');
        $historicalPayments = $historicalQuery->limit(25)->get();

        return view('backend.dues.index', compact(
            'rows',
            'partyGroups',
            'tab',
            'viewMode',
            'dueFilter',
            'search',
            'partyId',
            'startDate',
            'endDate',
            'warehouseId',
            'totalDue',
            'totalOverdue',
            'uniqueParties',
            'accounts',
            'customers',
            'suppliers',
            'warehouses',
            'company',
            'generalSetting',
            'historicalPayments'
        ));
    }
}

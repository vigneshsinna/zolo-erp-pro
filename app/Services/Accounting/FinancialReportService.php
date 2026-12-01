<?php

namespace App\Services\Accounting;

use App\Models\Accounting\ChartOfAccount;
use Illuminate\Support\Facades\DB;
use App\Models\Accounting\AccountAllocation;
use App\Models\Accounting\AccountOpenItem;
use App\Models\Accounting\FiscalYear;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalItem;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\ERP\CompanyWriteGuard;
use App\Support\LedgerAmount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FinancialReportService
{
    private array $memoAllBranches = [];
    private array $memoMainBranch = [];

    private function requestMemoKey(CompanyContext $context, string $extra = ''): string
    {
        $reqKey = app()->bound('request') ? (string) spl_object_id(request()) : 'cli';
        return $reqKey.':'.$context->companyId.':'.$context->branchId.':'.(auth()->id() ?? 0).':'.$extra;
    }

    private function isMainBranch(CompanyContext $context): bool
    {
        $key = $this->requestMemoKey($context);
        return $this->memoMainBranch[$key] ??= (
            $this->allBranches($context)
            || \App\Models\CompanyBranch::whereKey($context->branchId)->value('code') === 'MAIN'
        );
    }

    private function nextDate(string $date): string
    {
        return CarbonImmutable::parse($date)->addDay()->toDateString();
    }

    private function sumUnits(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_string($value) && preg_match('/^-?\d{1,14}(?:\.\d{1,4})?$/D', $value)) {
            return LedgerAmount::units($value);
        }
        return LedgerAmount::units((float) $value);
    }

    /** Batch-compute historical opening balances via a single indexed SQL aggregation instead of N+1 cursor scans. */
    public function openingBalances(iterable $accounts, CompanyContext $context, string $start): array
    {
        $accountList = [];
        foreach ($accounts as $account) {
            $accountList[$account->id] = $account;
        }
        if ($accountList === []) {
            return [];
        }

        $all = $this->allBranches($context);
        $main = $all || $this->isMainBranch($context);

        $sums = DB::table('journal_items')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_items.journal_entry_id')
            ->where('journal_items.company_id', $context->companyId)
            ->whereIn('journal_items.chart_of_account_id', array_keys($accountList))
            ->where('journal_entries.company_id', $context->companyId)
            ->where('journal_entries.status', 'posted')
            ->when(!$all, fn ($q) => $q->where(fn ($q) => $q->where('journal_entries.branch_id', $context->branchId)
                ->when($main, fn ($q) => $q->orWhereNull('journal_entries.branch_id'))))
            ->where(fn ($q) => $q->whereNull('journal_entries.financial_year_id')
                ->orWhereExists(fn ($fy) => $fy->selectRaw('1')
                    ->from('fiscal_years')
                    ->whereColumn('fiscal_years.id', 'journal_entries.financial_year_id')
                    ->where('fiscal_years.company_id', $context->companyId)))
            ->where('journal_entries.entry_date', '<', $start)
            ->groupBy('journal_items.chart_of_account_id')
            ->selectRaw('journal_items.chart_of_account_id, COALESCE(SUM(journal_items.debit), 0) as debit_sum, COALESCE(SUM(journal_items.credit), 0) as credit_sum')
            ->get()
            ->keyBy('chart_of_account_id');

        $balances = [];
        foreach ($accountList as $id => $account) {
            $amount = $main ? LedgerAmount::units($account->opening_balance) : 0;
            if ($row = $sums->get($id)) {
                $change = $this->sumUnits($row->debit_sum) - $this->sumUnits($row->credit_sum);
                $amount += $account->isDebitNormal() ? $change : -$change;
            }
            $balances[$id] = (float) LedgerAmount::decimal($amount);
        }

        return $balances;
    }

    /** Carry prior posted activity into the selected period without changing historical FY dates. */
    public function openingBalance(ChartOfAccount $account, CompanyContext $context, string $start): float
    {
        return $this->openingBalances([$account], $context, $start)[$account->id] ?? 0.0;
    }
    public function range(CompanyContext $context, ?string $start = null, ?string $end = null): array
    {
        $year = FiscalYear::where('company_id', $context->companyId)->findOrFail($context->financialYearId);
        $start ??= $year->start_date->toDateString();
        $end ??= $year->end_date->toDateString();
        Validator::make(['start' => $start, 'end' => $end], [
            'start' => 'required|date_format:Y-m-d', 'end' => 'required|date_format:Y-m-d|after_or_equal:start',
        ])->validate();
        if ($start < $year->start_date->toDateString() || $end > $year->end_date->toDateString()) {
            throw ValidationException::withMessages(['date' => 'Report dates must fall inside the selected financial year.']);
        }
        return [$start, $end];
    }

    /** Undated legacy headers belong to MAIN only, until reviewed opening/history migration. */
    public function scopeEntries(Builder $query, CompanyContext $context, bool $currentYearOnly = true): Builder
    {
        $query->forCompany($context)->where('status', 'posted');
        if ($currentYearOnly) {
            $query->where(fn ($q) => $q->where('financial_year_id', $context->financialYearId)->orWhereNull('financial_year_id'));
        }
        // The legal entity's statements: every branch, for a user who holds every branch of the company.
        if ($this->allBranches($context)) {
            return $query;
        }
        $main = $this->isMainBranch($context);
        return $query->where(fn ($q) => $q->where('branch_id', $context->branchId)->when($main, fn ($q) => $q->orWhereNull('branch_id')));
    }

    /** True when the request asks for the whole company (?branch_scope=all) and the user is authorised for every active branch. */
    public function allBranches(CompanyContext $context): bool
    {
        $branchScope = app()->bound('request') ? (string) request()->query('branch_scope', '') : '';
        if ($branchScope !== 'all') {
            return false;
        }
        $key = $this->requestMemoKey($context, $branchScope);
        if (array_key_exists($key, $this->memoAllBranches)) {
            return $this->memoAllBranches[$key];
        }
        $active = \App\Models\CompanyBranch::where('company_id', $context->companyId)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id);
        $granted = collect(app(\App\Services\Platform\BranchAccess::class)->authorizedBranchIds($context))->map(fn ($id) => (int) $id);
        return $this->memoAllBranches[$key] = ($active->isNotEmpty() && $active->diff($granted)->isEmpty());
    }

    public function lines(CompanyContext $context, string $start, string $end): Builder
    {
        $endNext = $this->nextDate($end);
        return JournalItem::forCompany($context)->whereHas('account', fn ($q) => $q->forCompany($context))
            ->whereHas('journalEntry', fn ($q) => $this->scopeEntries($q, $context)
                ->where('entry_date', '>=', $start)
                ->where('entry_date', '<', $endNext));
    }

    public function dayBook(CompanyContext $context, ?string $start = null, ?string $end = null, bool $cashOnly = false): array
    {
        $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        [$start, $end] = $this->range($context, $start, $end);
        $endNext = $this->nextDate($end);
        $query = $this->scopeEntries(JournalEntry::withOwnedItems($context), $context)
            ->where('entry_date', '>=', $start)
            ->where('entry_date', '<', $endNext);
        if ($cashOnly) {
            $query->whereHas('items', fn ($q) => $q->forCompany($context)->whereHas('account', fn ($q) => $q->forCompany($context)->whereIn('control_type', ['cash', 'bank'])));
        }
        $entries = $query->orderBy('entry_date')->orderBy('id')->paginate(50)->withQueryString();
        if ($cashOnly) {
            foreach ($entries as $entry) {
                $debit = $credit = 0;
                foreach ($entry->items as $line) {
                    if (in_array($line->account->control_type, ['cash', 'bank'], true)) {
                        $debit += LedgerAmount::units($line->debit);
                        $credit += LedgerAmount::units($line->credit);
                    }
                }
                $entry->cash_debit = LedgerAmount::decimal($debit);
                $entry->cash_credit = LedgerAmount::decimal($credit);
            }
        }
        return ['start_date' => $start, 'end_date' => $end, 'entries' => $entries];
    }

    /** Historical ageing reconstructs allocations as of the report date, including reversal dates. */
    public function ageing(CompanyContext $context, string $partyType, ?string $asOf = null, array $filters = [], ?int $actorId = null): array
    {
        if ($actorId !== null) {
            $context = app(CompanyContextResolver::class)->resolve(
                userId: $actorId,
                companyId: $context->companyId,
                branchId: $context->branchId,
                financialYearId: $context->financialYearId
            );
        } else {
            $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        }
        if (!in_array($partyType, ['customer', 'supplier'], true)) {
            throw new \InvalidArgumentException('Ageing requires customers or suppliers.');
        }
        if ($asOf === null) {
            // Ageing is "as of today" unless asked otherwise; kept inside the selected financial year.
            $year = FiscalYear::where('company_id', $context->companyId)->findOrFail($context->financialYearId);
            $timezone = \App\Models\Company::whereKey($context->companyId)->value('timezone') ?: config('app.timezone');
            $asOf = max($year->start_date->toDateString(), min($year->end_date->toDateString(), now($timezone)->toDateString()));
        }
        [, $asOf] = $this->range($context, null, $asOf);
        $filters = Validator::make($filters, [
            'bucket_cutoffs' => 'nullable|array|min:1|max:8', 'bucket_cutoffs.*' => 'required|integer|min:1|max:36500',
            'party_id' => 'nullable|integer|min:1', 'agent_id' => 'nullable|integer|min:1',
            'area_id' => 'nullable|integer|min:1', 'salesman_id' => 'nullable|integer|min:1',
            'ledger_group_id' => 'nullable|integer|min:1',
        ])->validate();
        $cutoffs = array_map('intval', $filters['bucket_cutoffs'] ?? [30, 60]);
        if ($cutoffs !== array_values(array_unique($cutoffs)) || $cutoffs !== (function ($values) { sort($values); return $values; })($cutoffs)) {
            throw ValidationException::withMessages(['bucket_cutoffs' => 'Use distinct ascending day cutoffs.']);
        }
        $partyModel = $partyType === 'customer' ? \App\Models\Customer::class : \App\Models\Supplier::class;
        foreach (['party_id' => $partyModel, 'agent_id' => \App\Models\Agent::class, 'area_id' => \App\Models\Area::class,
            'salesman_id' => \App\Models\Employee::class, 'ledger_group_id' => ChartOfAccount::class] as $field => $model) {
            if (!empty($filters[$field]) && (!app(\App\Support\Database\SchemaCache::class)->hasColumn(DB::connection(), (new $model)->getTable(), 'company_id')
                || !$model::where('company_id', $context->companyId)->whereKey($filters[$field])->exists())) {
                throw ValidationException::withMessages([$field => 'Select a company-owned report filter.']);
            }
        }
        $asOfNext = $this->nextDate($asOf);
        $items = AccountOpenItem::forCompany($context)->where('branch_id', $context->branchId)
            ->where('party_type', $partyType)->where('document_date', '<', $asOfNext)->orderBy('due_date')->get();
        $itemIds = $items->pluck('id');
        $allocations = $itemIds->isEmpty()
            ? collect()
            : AccountAllocation::forCompany($context)->where('allocation_date', '<', $asOfNext)
                ->where(fn ($q) => $q->whereIn('debit_open_item_id', $itemIds)->orWhereIn('credit_open_item_id', $itemIds))->get();
        $effects = [];
        foreach ($allocations as $allocation) {
            $amount = LedgerAmount::units($allocation->allocated_amount) * ($allocation->reversal_of_id ? -1 : 1);
            $effects[$allocation->debit_open_item_id] = ($effects[$allocation->debit_open_item_id] ?? 0) - $amount;
            $effects[$allocation->credit_open_item_id] = ($effects[$allocation->credit_open_item_id] ?? 0) + $amount;
        }
        $labels = []; $lower = 0;
        foreach ($cutoffs as $cutoff) { $labels[] = $lower.'-'.$cutoff; $lower = $cutoff + 1; }
        $labels[] = end($cutoffs).'+';
        $totals = array_fill_keys([...$labels, 'credits'], 0);
        $partyIds = $items->pluck('party_id')->filter()->unique();
        $parties = $partyIds->isEmpty()
            ? collect()
            : $partyModel::where('company_id', $context->companyId)->whereIn('id', $partyIds)->get()->keyBy('id');
        $accounts = ChartOfAccount::forCompany($context)->get()->keyBy('id');
        $main = $this->isMainBranch($context);
        $saleIds = $items->where('source_type', 'sale')->pluck('source_id')->filter()->unique();
        $sales = $saleIds->isEmpty()
            ? collect()
            : \App\Models\Sale::forCompany($context)
                ->whereIn('warehouse_id', \App\Models\Warehouse::where('company_id', $context->companyId)->where('branch_id', $context->branchId)->select('id'))
                ->whereIn('id', $saleIds)->get()->keyBy('id');
        $agents = $this->ageingNames('agents', $context);
        $areas = $this->ageingNames('areas', $context);
        $salesmen = $this->ageingNames('employees', $context);
        $rows = [];
        $unfiltered = 0;
        foreach ($items as $item) {
            $amount = LedgerAmount::units($item->original_amount) + ($effects[$item->id] ?? 0);
            if (!$amount) {
                continue;
            }
            $unfiltered += $amount;
            $party = $parties->get($item->party_id);
            $sale = $item->source_type === 'sale' ? $sales->get($item->source_id) : null;
            $agentId = $sale?->agent_id ?: $party?->agent_id;
            $areaId = $party?->area_id;
            $salesmanId = $sale?->salesman_id;
            $account = $accounts->get($item->account_id);
            foreach (['party_id' => $item->party_id, 'agent_id' => $agentId, 'area_id' => $areaId,
                'salesman_id' => $salesmanId, 'ledger_group_id' => $account?->parent_id] as $field => $value) {
                if (!empty($filters[$field]) && (int) $filters[$field] !== (int) $value) { continue 2; }
            }
            $days = max(0, (int) CarbonImmutable::parse($item->due_date)->diffInDays(CarbonImmutable::parse($asOf), false));
            $bucket = end($labels);
            foreach ($cutoffs as $index => $cutoff) { if ($days <= $cutoff) { $bucket = $labels[$index]; break; } }
            if ($amount < 0) { $bucket = 'credits'; }
            $totals[$bucket] += $amount;
            $rows[] = ['item' => $item, 'open_amount' => LedgerAmount::decimal($amount), 'days' => $days, 'bucket' => $bucket,
                'party_name' => $party?->name ?? 'Unassigned party', 'document_no' => $item->document_no,
                'document_date' => $item->document_date->toDateString(), 'due_date' => $item->due_date->toDateString(),
                'agent_id' => $agentId, 'agent_name' => $agents[$agentId] ?? null,
                'agent_basis' => $sale?->agent_id ? 'invoice' : 'current party',
                'area_id' => $areaId, 'area_name' => $areas[$areaId] ?? null,
                'salesman_id' => $salesmanId, 'salesman_name' => $salesmen[$salesmanId] ?? null,
                'ledger_group_id' => $account?->parent_id, 'ledger_group_name' => $accounts->get($account?->parent_id)?->name];
        }
        $control = 0;
        $controls = $accounts->where('control_type', $partyType === 'customer' ? 'ar' : 'ap');
        foreach ($controls as $account) {
            if ($main) { $control += LedgerAmount::units($account->opening_balance); }
        }
        $controlIds = $controls->keys()->all();
        if ($controlIds !== []) {
            $controlRow = DB::table('journal_items')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_items.journal_entry_id')
                ->where('journal_items.company_id', $context->companyId)
                ->whereIn('journal_items.chart_of_account_id', $controlIds)
                ->where('journal_entries.company_id', $context->companyId)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entries.entry_date', '<', $asOfNext)
                ->where(fn ($q) => $q->where('journal_entries.branch_id', $context->branchId)->when($main, fn ($q) => $q->orWhereNull('journal_entries.branch_id')))
                ->selectRaw('COALESCE(SUM(journal_items.debit), 0) as debit_sum, COALESCE(SUM(journal_items.credit), 0) as credit_sum')
                ->first();
            if ($controlRow) {
                $control += ($this->sumUnits($controlRow->debit_sum) - $this->sumUnits($controlRow->credit_sum)) * ($partyType === 'customer' ? 1 : -1);
            }
        }
        return ['as_of_date' => $asOf, 'party_type' => $partyType, 'rows' => $rows,
            'filters' => $filters, 'bucket_cutoffs' => $cutoffs, 'totals' => array_map(LedgerAmount::decimal(...), $totals),
            'metadata_basis' => 'Party names and areas are current metadata; agent uses the invoice value when available.',
            'reconciliation' => ['scope' => 'All parties in selected branch, all financial years through report date; filters affect displayed rows only.',
                'control_balance' => LedgerAmount::decimal($control), 'open_item_balance' => LedgerAmount::decimal($unfiltered),
                'difference' => LedgerAmount::decimal($control - $unfiltered), 'is_reconciled' => $control === $unfiltered,
                'filtered_balance' => LedgerAmount::decimal(array_sum($totals))]];
    }

    private function ageingNames(string $table, CompanyContext $context): array
    {
        $schema = app(\App\Support\Database\SchemaCache::class);
        if (!$schema->hasColumn(DB::connection(), $table, 'company_id')) { return []; }
        return DB::table($table)->where('company_id', $context->companyId)->pluck('name', 'id')->all();
    }

    public function monthlyLedger(int $accountId, CompanyContext $context): array
    {
        $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        $account = \App\Models\Accounting\ChartOfAccount::forCompany($context)->findOrFail($accountId);
        [$start, $end] = $this->range($context);
        $items = $this->lines($context, $start, $end)->where('chart_of_account_id', $accountId)->with('journalEntry')->get();
        $rows = [];
        for ($month = CarbonImmutable::parse($start)->startOfMonth(); $month->toDateString() <= $end; $month = $month->addMonth()) {
            $from = max($start, $month->toDateString());
            $to = min($end, $month->endOfMonth()->toDateString());
            $debit = $credit = 0;
            foreach ($items as $item) {
                $date = $item->journalEntry->entry_date->toDateString();
                if ($date >= $from && $date <= $to) {
                    $debit += LedgerAmount::units($item->debit);
                    $credit += LedgerAmount::units($item->credit);
                }
            }
            $rows[] = ['label' => $month->format('M Y'), 'start_date' => $from, 'end_date' => $to,
                'debit' => LedgerAmount::decimal($debit), 'credit' => LedgerAmount::decimal($credit)];
        }
        return ['account' => $account, 'months' => $rows];
    }
    /**
     * Aggregate debit and credit sums per chart_of_account_id in SQL without hydrating JournalItem models.
     *
     * @param  array<int, int|string>  $accountIds
     * @return array<int, array{debit: float, credit: float}>
     */
    private function periodActivitySums(CompanyContext $context, array $accountIds, ?string $startDate, ?string $endDate, bool $withClosing = false): array
    {
        if ($accountIds === []) {
            return [];
        }

        $all = $this->allBranches($context);
        $main = $this->isMainBranch($context);

        $query = DB::table('journal_items')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_items.journal_entry_id')
            ->where('journal_items.company_id', $context->companyId)
            ->whereIn('journal_items.chart_of_account_id', $accountIds)
            ->where('journal_entries.company_id', $context->companyId)
            ->where('journal_entries.status', 'posted')
            ->where(fn ($q) => $q->where('journal_entries.financial_year_id', $context->financialYearId)
                ->orWhereNull('journal_entries.financial_year_id'));

        if (!$all) {
            $query->where(fn ($q) => $q->where('journal_entries.branch_id', $context->branchId)
                ->when($main, fn ($q) => $q->orWhereNull('journal_entries.branch_id')));
        }
        if (!$withClosing) {
            $this->withoutClosingEntriesQuery($query, 'journal_entries');
        }
        if ($startDate) {
            $query->where('journal_entries.entry_date', '>=', $startDate);
        }
        if ($endDate) {
            $query->where('journal_entries.entry_date', '<', $this->nextDate($endDate));
        }

        $rows = $query->groupBy('journal_items.chart_of_account_id')
            ->selectRaw('journal_items.chart_of_account_id, COALESCE(SUM(journal_items.debit), 0) as debit_sum, COALESCE(SUM(journal_items.credit), 0) as credit_sum')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row->chart_of_account_id] = [
                'debit' => (float) LedgerAmount::decimal($this->sumUnits($row->debit_sum)),
                'credit' => (float) LedgerAmount::decimal($this->sumUnits($row->credit_sum)),
            ];
        }
        return $totals;
    }

    /** Year-end close entries (and their reversals on reopening) move profit to equity; they are not income or expense. */
    private function withoutClosingEntries(Builder $query): void
    {
        $this->withoutClosingEntriesQuery($query, $query->getModel()->getTable());
    }

    private function withoutClosingEntriesQuery($query, string $table): void
    {
        $query->where(fn ($q) => $q->whereNull("{$table}.reference_type")->orWhere("{$table}.reference_type", '!=', 'year_close'))
            ->where(fn ($q) => $q->whereNull("{$table}.reversal_of_id")->orWhereNotExists(
                fn ($sub) => $sub->selectRaw('1')
                    ->from('journal_entries as closing_je')
                    ->whereColumn('closing_je.id', "{$table}.reversal_of_id")
                    ->where('closing_je.reference_type', 'year_close')
            ));
    }

    // ==========================================
    // FINANCIAL STATEMENTS & REPORT GENERATION
    // ==========================================

    /**
     * Generate Trial Balance.
     * Checks mathematical equality: Sum(Debit) == Sum(Credit).
     */
    public function getTrialBalance(?string $startDate = null, ?string $endDate = null, ?CompanyContext $context = null): array
    {
        $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        [$startDate, $endDate] = $this->range($context, $startDate, $endDate);
        return DB::transaction(function () use ($startDate, $endDate, $context) {
            $accounts = ChartOfAccount::forCompany($context)->orderBy('code')->get();
            $accountIds = $accounts->pluck('id')->all();
            $activity = $this->periodActivitySums($context, $accountIds, $startDate, $endDate);
            $openings = $this->openingBalances($accounts, $context, $startDate);

            $rows = [];
            $totalDebit = 0.0;
            $totalCredit = 0.0;

            foreach ($accounts as $account) {
                $debit = $activity[$account->id]['debit'] ?? 0.0;
                $credit = $activity[$account->id]['credit'] ?? 0.0;

                // Skip zero activity accounts if both debit & credit are zero and opening is zero
                $opening = $openings[$account->id] ?? 0.0;
                if ($debit == 0 && $credit == 0 && $opening == 0) {
                    continue;
                }

                $netDebit = 0.0;
                $netCredit = 0.0;

                if ($account->isDebitNormal()) {
                    $netBalance = $opening + ($debit - $credit);
                    if ($netBalance >= 0) {
                        $netDebit = $netBalance;
                    } else {
                        $netCredit = abs($netBalance);
                    }
                } else {
                    $netBalance = $opening + ($credit - $debit);
                    if ($netBalance >= 0) {
                        $netCredit = $netBalance;
                    } else {
                        $netDebit = abs($netBalance);
                    }
                }

                $totalDebit += $netDebit;
                $totalCredit += $netCredit;

                $rows[] = [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'sub_type' => $account->sub_type,
                    'debit' => $netDebit,
                    'credit' => $netCredit,
                ];
            }

            return [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'accounts' => $rows,
                'total_debit' => round($totalDebit, 4),
                'total_credit' => round($totalCredit, 4),
                'is_balanced' => round($totalDebit - $totalCredit, 4) === 0.0,
                'difference' => round(abs($totalDebit - $totalCredit), 4),
            ];
        });
    }

    /**
     * Generate Profit and Loss (Income Statement).
     * Net Income = Revenue - COGS - Operating Expenses
     */
    public function getProfitAndLoss(?string $startDate = null, ?string $endDate = null, ?CompanyContext $context = null, bool $withClosing = false): array
    {
        $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        [$startDate, $endDate] = $this->range($context, $startDate, $endDate);
        return DB::transaction(function () use ($startDate, $endDate, $context, $withClosing) {
            $accounts = ChartOfAccount::forCompany($context)->whereIn('type', ['revenue', 'expense'])->orderBy('code')->get();
            $activity = $this->periodActivitySums($context, $accounts->pluck('id')->all(), $startDate, $endDate, $withClosing);

            $revenues = [];
            $cogs = [];
            $expenses = [];

            $totalRevenue = 0.0;
            $totalCogs = 0.0;
            $totalOperatingExpense = 0.0;

            foreach ($accounts as $acc) {
                $debits = $activity[$acc->id]['debit'] ?? 0.0;
                $credits = $activity[$acc->id]['credit'] ?? 0.0;

                if ($acc->type === 'revenue') {
                    // Credit normal
                    $amount = ($credits - $debits);
                    if ($amount != 0) {
                        $revenues[] = ['code' => $acc->code, 'name' => $acc->name, 'amount' => round($amount, 4)];
                        $totalRevenue += $amount;
                    }
                } elseif ($acc->sub_type === 'cogs') {
                    // Debit normal
                    $amount = ($debits - $credits);
                    if ($amount != 0) {
                        $cogs[] = ['code' => $acc->code, 'name' => $acc->name, 'amount' => round($amount, 4)];
                        $totalCogs += $amount;
                    }
                } else {
                    // Operating expense
                    $amount = ($debits - $credits);
                    if ($amount != 0) {
                        $expenses[] = ['code' => $acc->code, 'name' => $acc->name, 'amount' => round($amount, 4)];
                        $totalOperatingExpense += $amount;
                    }
                }
            }

            $grossProfit = $totalRevenue - $totalCogs;
            $netIncome = $grossProfit - $totalOperatingExpense;

            return [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'revenues' => $revenues,
                'total_revenue' => round($totalRevenue, 4),
                'cogs' => $cogs,
                'total_cogs' => round($totalCogs, 4),
                'gross_profit' => round($grossProfit, 4),
                'operating_expenses' => $expenses,
                'total_operating_expenses' => round($totalOperatingExpense, 4),
                'net_income' => round($netIncome, 4),
            ];
        });
    }

    /**
     * Generate Balance Sheet.
     * Accounting equation: Assets = Liabilities + Equity (including current period Net Income)
     */
    public function getBalanceSheet(?string $asOfDate = null, ?CompanyContext $context = null): array
    {
        $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        [$startDate, $asOfDate] = $this->range($context, null, $asOfDate);
        return DB::transaction(function () use ($startDate, $asOfDate, $context) {

            // Equity includes the year-end transfer to Retained Earnings, so the earnings below include it too.
            $accounts = ChartOfAccount::forCompany($context)->whereIn('type', ['asset', 'liability', 'equity'])->orderBy('code')->get();
            $activity = $this->periodActivitySums($context, $accounts->pluck('id')->all(), $startDate, $asOfDate, true);
            $openings = $this->openingBalances($accounts, $context, $startDate);

            $assets = [];
            $liabilities = [];
            $equities = [];

            $totalAssets = 0.0;
            $totalLiabilities = 0.0;
            $totalEquity = 0.0;

            foreach ($accounts as $acc) {
                $debits = $activity[$acc->id]['debit'] ?? 0.0;
                $credits = $activity[$acc->id]['credit'] ?? 0.0;
                $opening = $openings[$acc->id] ?? 0.0;

                if ($acc->type === 'asset') {
                    $balance = $opening + ($debits - $credits);
                    if ($balance != 0) {
                        $assets[] = ['code' => $acc->code, 'name' => $acc->name, 'sub_type' => $acc->sub_type, 'balance' => round($balance, 4)];
                        $totalAssets += $balance;
                    }
                } elseif ($acc->type === 'liability') {
                    $balance = $opening + ($credits - $debits);
                    if ($balance != 0) {
                        $liabilities[] = ['code' => $acc->code, 'name' => $acc->name, 'sub_type' => $acc->sub_type, 'balance' => round($balance, 4)];
                        $totalLiabilities += $balance;
                    }
                } elseif ($acc->type === 'equity') {
                    $balance = $opening + ($credits - $debits);
                    if ($balance != 0) {
                        $equities[] = ['code' => $acc->code, 'name' => $acc->name, 'sub_type' => $acc->sub_type, 'balance' => round($balance, 4)];
                        $totalEquity += $balance;
                    }
                }
            }

            // Add current period Net Income to Equity for dynamic balance
            $pnl = $this->getProfitAndLoss($startDate, $asOfDate, $context, true);
            $currentEarnings = $pnl['net_income'];
            $priorEarnings = 0.0;
            $pnlAccounts = ChartOfAccount::forCompany($context)->whereIn('type', ['revenue', 'expense'])->get();
            $priorOpenings = $this->openingBalances($pnlAccounts, $context, $startDate);
            foreach ($pnlAccounts as $account) {
                $balance = $priorOpenings[$account->id] ?? 0.0;
                $priorEarnings += $account->type === 'revenue' ? $balance : -$balance;
            }
            if ($priorEarnings != 0) {
                $equities[] = ['code' => 'PRIOR-EARNINGS', 'name' => 'Prior Period Earnings', 'sub_type' => 'equity', 'balance' => round($priorEarnings, 4)];
                $totalEquity += $priorEarnings;
            }

            $equities[] = [
                'code' => 'CURRENT-EARNINGS',
                'name' => 'Current Year Earnings (Net Income)',
                'sub_type' => 'equity',
                'balance' => $currentEarnings,
            ];
            $totalEquity += $currentEarnings;

            $totalLiabEquity = $totalLiabilities + $totalEquity;
            $isBalanced = abs($totalAssets - $totalLiabEquity) < 0.0001;

            return [
                'as_of_date' => $asOfDate,
                'assets' => $assets,
                'total_assets' => round($totalAssets, 4),
                'liabilities' => $liabilities,
                'total_liabilities' => round($totalLiabilities, 4),
                'equity' => $equities,
                'total_equity' => round($totalEquity, 4),
                'total_liabilities_and_equity' => round($totalLiabEquity, 4),
                'is_balanced' => $isBalanced,
                'difference' => round(abs($totalAssets - $totalLiabEquity), 4),
            ];
        });
    }

    /**
     * General Ledger Statement for a single Account.
     */
    public function getGeneralLedger(int $accountId, ?string $startDate = null, ?string $endDate = null, ?CompanyContext $context = null): array
    {
        $context = app(CompanyWriteGuard::class)->context($context, auth()->id());
        [$startDate, $endDate] = $this->range($context, $startDate, $endDate);
        return DB::transaction(function () use ($accountId, $startDate, $endDate, $context) {
            $account = ChartOfAccount::forCompany($context)->findOrFail($accountId);

            $endNext = $endDate ? $this->nextDate($endDate) : null;
            $query = JournalItem::forCompany($context)->with(['journalEntry' => fn ($q) => $q->forCompany($context)])
                ->where('chart_of_account_id', $accountId)
                ->whereHas('journalEntry', function ($q) use ($context, $startDate, $endNext) {
                    $this->scopeEntries($q, $context);
                    if ($startDate) {
                        $q->where('entry_date', '>=', $startDate);
                    }
                    if ($endNext) {
                        $q->where('entry_date', '<', $endNext);
                    }
                });

            $items = $query->orderBy(
                JournalEntry::forCompany($context)->select('entry_date')->whereColumn('journal_entries.id', 'journal_items.journal_entry_id')
            )->orderBy('journal_entry_id')->orderBy('id')->get();

            $runningBalance = $this->openingBalance($account, $context, $startDate);
            $openingBalance = $runningBalance;
            $rows = [];

            foreach ($items as $item) {
                $debit = (float) $item->debit;
                $credit = (float) $item->credit;

                if ($account->isDebitNormal()) {
                    $runningBalance += ($debit - $credit);
                } else {
                    $runningBalance += ($credit - $debit);
                }

                $rows[] = [
                    'date' => $item->journalEntry->entry_date->format('Y-m-d'),
                    'entry_number' => $item->journalEntry->entry_number,
                    'reference_type' => $item->journalEntry->reference_type,
                    'reference_no' => $item->journalEntry->reference_no,
                    'memo' => $item->memo ?: $item->journalEntry->description,
                    'debit' => round($debit, 4),
                    'credit' => round($credit, 4),
                    'running_balance' => round($runningBalance, 4),
                ];
            }

            return [
                'account' => $account,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'opening_balance' => $openingBalance,
                'closing_balance' => round($runningBalance, 4),
                'total_debit' => round((float)$items->sum('debit'), 4),
                'total_credit' => round((float)$items->sum('credit'), 4),
                'transactions' => $rows,
            ];
        });
    }
}

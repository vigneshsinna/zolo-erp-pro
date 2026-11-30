<?php

namespace Tests\Feature;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalItem;
use App\Services\Accounting\FinancialReportService;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CompanyErpServiceTestCase;

class DashboardPerformanceAndParityTest extends CompanyErpServiceTestCase
{
    private CompanyContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context = $this->resolver->resolve(1);
    }

    public function test_financial_report_aggregations_have_constant_query_count_and_exact_parity(): void
    {
        /** @var FinancialReportService $reports */
        $reports = app(FinancialReportService::class);
        $accounts = ChartOfAccount::forCompany($this->context)->get();
        $cash = $accounts->firstWhere('control_type', 'cash') ?? $accounts->where('type', 'asset')->firstOrFail();
        $revenue = $accounts->where('type', 'revenue')->firstOrFail();
        $expense = $accounts->where('type', 'expense')->firstWhere('sub_type', '!=', 'cogs');
        if (!$expense) {
            $expense = ChartOfAccount::forceCreate([
                'company_id' => $this->context->companyId,
                'code' => '6010',
                'name' => 'Operating Expense',
                'type' => 'expense',
                'sub_type' => 'operating_expense',
            ]);
        }

        $fyStart = \App\Models\Accounting\FiscalYear::findOrFail($this->context->financialYearId)->start_date->toDateString();

        // Seed 30 balanced journal entries inside the active fiscal year (prior date + report window)
        for ($i = 1; $i <= 30; $i++) {
            $entryDate = $i <= 5
                ? $fyStart
                : \Carbon\CarbonImmutable::parse($fyStart)->addDays($i)->toDateString();

            $entry = JournalEntry::forceCreate([
                'company_id' => $this->context->companyId,
                'branch_id' => $this->context->branchId,
                'financial_year_id' => $this->context->financialYearId,
                'entry_number' => 'PERF-'.$i,
                'entry_date' => $entryDate,
                'status' => 'draft',
                'total_debit' => 150.25,
                'total_credit' => 150.25,
                'created_by' => 1,
            ]);

            JournalItem::forceCreate([
                'company_id' => $this->context->companyId,
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $cash->id,
                'debit' => 100.25,
                'credit' => 0,
            ]);
            JournalItem::forceCreate([
                'company_id' => $this->context->companyId,
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $revenue->id,
                'debit' => 0,
                'credit' => 100.25,
            ]);
            JournalItem::forceCreate([
                'company_id' => $this->context->companyId,
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $expense->id,
                'debit' => 50.00,
                'credit' => 0,
            ]);
            JournalItem::forceCreate([
                'company_id' => $this->context->companyId,
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $cash->id,
                'debit' => 0,
                'credit' => 50.00,
            ]);
            $entry->forceFill(['status' => 'posted', 'posted_at' => now()])->save();
        }

        $windowStart = \Carbon\CarbonImmutable::parse($fyStart)->addDays(6)->toDateString();
        $windowEnd = \Carbon\CarbonImmutable::parse($fyStart)->addDays(40)->toDateString();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $pnl = $reports->getProfitAndLoss($windowStart, $windowEnd, $this->context);
        $pnlQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        $tb = $reports->getTrialBalance($windowStart, $windowEnd, $this->context);
        $tbQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        $bs = $reports->getBalanceSheet($windowEnd, $this->context);
        $bsQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Exact accounting parity for 25 entries in the window: revenue = 25 * 100.25 = 2506.25, expense = 25 * 50.00 = 1250.00
        $this->assertEqualsWithDelta(2506.25, $pnl['total_revenue'], 0.0001);
        $this->assertEqualsWithDelta(1250.00, $pnl['total_operating_expenses'], 0.0001);
        $this->assertEqualsWithDelta(1256.25, $pnl['net_income'], 0.0001);
        $this->assertTrue($tb['is_balanced']);
        $this->assertTrue($bs['is_balanced']);

        // Seed another 15 entries and verify query counts stay constant (O(1), zero N+1 growth)
        for ($i = 31; $i <= 45; $i++) {
            $entryDate = \Carbon\CarbonImmutable::parse($fyStart)->addDays(15)->toDateString();
            $entry = JournalEntry::forceCreate([
                'company_id' => $this->context->companyId,
                'branch_id' => $this->context->branchId,
                'financial_year_id' => $this->context->financialYearId,
                'entry_number' => 'PERF-'.$i,
                'entry_date' => $entryDate,
                'status' => 'draft',
                'total_debit' => 10.00,
                'total_credit' => 10.00,
                'created_by' => 1,
            ]);
            JournalItem::forceCreate([
                'company_id' => $this->context->companyId,
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $cash->id,
                'debit' => 10.00,
                'credit' => 0,
            ]);
            JournalItem::forceCreate([
                'company_id' => $this->context->companyId,
                'journal_entry_id' => $entry->id,
                'chart_of_account_id' => $revenue->id,
                'debit' => 0,
                'credit' => 10.00,
            ]);
            $entry->forceFill(['status' => 'posted', 'posted_at' => now()])->save();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reports->getProfitAndLoss($windowStart, $windowEnd, $this->context);
        $pnlQueriesAfter = count(DB::getQueryLog());
        DB::flushQueryLog();
        $reports->getTrialBalance($windowStart, $windowEnd, $this->context);
        $tbQueriesAfter = count(DB::getQueryLog());
        DB::flushQueryLog();
        $reports->getBalanceSheet($windowEnd, $this->context);
        $bsQueriesAfter = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert O(1) bounded query count regardless of account / journal-line volume
        $this->assertLessThanOrEqual($pnlQueries, $pnlQueriesAfter);
        $this->assertLessThanOrEqual($tbQueries, $tbQueriesAfter);
        $this->assertLessThanOrEqual($bsQueries, $bsQueriesAfter);
        $this->assertLessThanOrEqual(12, $pnlQueries);
        $this->assertLessThanOrEqual(16, $tbQueries);
        $this->assertLessThanOrEqual(24, $bsQueries);
    }
}

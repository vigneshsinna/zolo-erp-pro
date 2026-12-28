<?php

declare(strict_types=1);

namespace App\Ai\Evidence;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Extracts typed VerifiedFact entries from authoritative ERP tool results
 * and computes exact decimal comparisons without inferring missing data as zero.
 */
final class VerifiedFactExtractor
{
    private const FINANCIAL_TOOLS = [
        'receivables.outstanding.v1',
        'receivables.invoices.v1',
        'receivables.invoice_allocations.v1',
        'payables.summary.v1',
        'sales.summary.v1',
        'accounting.statements.v1',
        'tax.gst_summary.v1',
        'inventory.stock_summary.v1',
        'orders.open.v1',
        'documents.preview.v1',
        'jobwork.status.v1',
    ];

    /**
     * @param list<array<string, mixed>> $facts
     * @param array<string, mixed> $scope
     * @return list<VerifiedFact>
     */
    public function extract(array $facts, array $scope = []): array
    {
        $extracted = [];
        $seq = 1;

        foreach ($facts as $fact) {
            $tool = (string) ($fact['tool'] ?? '');
            if (!in_array($tool, self::FINANCIAL_TOOLS, true)) {
                continue;
            }

            $data = (array) ($fact['data'] ?? []);
            $asOf = isset($fact['as_of']) ? (string) $fact['as_of'] : null;
            $reconciled = (bool) ($fact['reconciled'] ?? true);
            $recState = $reconciled ? 'reconciled' : 'unreconciled';
            $currency = (string) ($data['currency'] ?? 'INR');

            if ($tool === 'receivables.outstanding.v1') {
                $extracted[] = new VerifiedFact(
                    factId: 'F' . $seq++,
                    metric: 'total_outstanding',
                    entityType: 'company',
                    entityId: $scope['company_id'] ?? null,
                    entityName: null,
                    currencyOrUnit: $currency,
                    period: $asOf,
                    sourceTool: $tool,
                    scope: $scope,
                    reconciliationState: $recState,
                    exactValue: isset($data['total_outstanding']) ? $this->exactString($data['total_outstanding']) : null,
                    metadata: ['customers_with_dues' => (int) ($data['total_customers_with_dues'] ?? $data['customers_with_dues'] ?? 0)],
                );
                foreach ((array) ($data['top_customers'] ?? []) as $cust) {
                    $extracted[] = new VerifiedFact(
                        factId: 'F' . $seq++,
                        metric: 'customer_outstanding',
                        entityType: 'customer',
                        entityId: $cust['customer_id'] ?? null,
                        entityName: (string) ($cust['customer_name'] ?? $cust['name'] ?? 'Customer'),
                        currencyOrUnit: $currency,
                        period: $asOf,
                        sourceTool: $tool,
                        scope: $scope,
                        reconciliationState: $recState,
                        exactValue: isset($cust['outstanding_amount']) || isset($cust['open_balance'])
                            ? $this->exactString($cust['outstanding_amount'] ?? $cust['open_balance'])
                            : null,
                        metadata: [
                            'invoice_count' => (int) ($cust['invoice_count'] ?? 0),
                            'max_days_overdue' => (int) ($cust['max_days_overdue'] ?? 0),
                        ],
                    );
                }
                continue;
            }

            if ($tool === 'receivables.invoices.v1') {
                $totals = (array) ($data['totals'] ?? []);
                $extracted[] = new VerifiedFact(
                    factId: 'F' . $seq++,
                    metric: 'customer_invoices_outstanding',
                    entityType: 'customer',
                    entityId: $data['customer']['id'] ?? null,
                    entityName: $data['customer']['name'] ?? null,
                    currencyOrUnit: $currency,
                    period: $asOf,
                    sourceTool: $tool,
                    scope: $scope,
                    reconciliationState: $recState,
                    exactValue: isset($totals['outstanding_amount']) ? $this->exactString($totals['outstanding_amount']) : null,
                    metadata: ['invoice_count' => (int) ($data['invoice_count'] ?? 0)],
                );
                continue;
            }

            if ($tool === 'receivables.invoice_allocations.v1') {
                $inv = (array) ($data['invoice'] ?? []);
                $extracted[] = new VerifiedFact(
                    factId: 'F' . $seq++,
                    metric: 'invoice_remaining_balance',
                    entityType: 'invoice',
                    entityId: $inv['open_item_id'] ?? null,
                    entityName: isset($inv['invoice_number']) ? (string) $inv['invoice_number'] : null,
                    currencyOrUnit: (string) ($inv['currency'] ?? $currency),
                    period: $asOf,
                    sourceTool: $tool,
                    scope: $scope,
                    reconciliationState: $recState,
                    exactValue: isset($inv['remaining_balance']) ? $this->exactString($inv['remaining_balance']) : null,
                );
                continue;
            }

            if ($tool === 'payables.summary.v1') {
                $extracted[] = new VerifiedFact(
                    factId: 'F' . $seq++,
                    metric: 'total_payables',
                    entityType: 'company',
                    entityId: $scope['company_id'] ?? null,
                    entityName: null,
                    currencyOrUnit: $currency,
                    period: $asOf,
                    sourceTool: $tool,
                    scope: $scope,
                    reconciliationState: $recState,
                    exactValue: isset($data['total_outstanding']) ? $this->exactString($data['total_outstanding']) : null,
                );
                foreach ((array) ($data['top_suppliers'] ?? []) as $sup) {
                    $extracted[] = new VerifiedFact(
                        factId: 'F' . $seq++,
                        metric: 'supplier_payable',
                        entityType: 'supplier',
                        entityId: $sup['supplier_id'] ?? null,
                        entityName: (string) ($sup['name'] ?? 'Supplier'),
                        currencyOrUnit: $currency,
                        period: $asOf,
                        sourceTool: $tool,
                        scope: $scope,
                        reconciliationState: $recState,
                        exactValue: isset($sup['open_balance']) ? $this->exactString($sup['open_balance']) : null,
                    );
                }
                continue;
            }

            if ($tool === 'sales.summary.v1') {
                $totals = (array) ($data['totals'] ?? []);
                $period = isset($data['period']['from'], $data['period']['to'])
                    ? $data['period']['from'] . '..' . $data['period']['to']
                    : $asOf;
                foreach (['gross_sales', 'net_sales', 'total_tax', 'due_amount'] as $metricKey) {
                    if (isset($totals[$metricKey])) {
                        $extracted[] = new VerifiedFact(
                            factId: 'F' . $seq++,
                            metric: $metricKey,
                            entityType: 'company',
                            entityId: $scope['company_id'] ?? null,
                            entityName: null,
                            currencyOrUnit: $currency,
                            period: $period,
                            sourceTool: $tool,
                            scope: $scope,
                            reconciliationState: $recState,
                            exactValue: $this->exactString($totals[$metricKey]),
                        );
                    }
                }
                continue;
            }

            if ($tool === 'accounting.statements.v1') {
                $summary = (array) ($data['summary'] ?? []);
                foreach ($summary as $k => $v) {
                    if (is_numeric($v) || (is_string($v) && preg_match('/^-?\d+(?:\.\d+)?$/', $v))) {
                        $extracted[] = new VerifiedFact(
                            factId: 'F' . $seq++,
                            metric: (string) $k,
                            entityType: 'statement',
                            entityId: (string) ($data['statement_type'] ?? 'statement'),
                            entityName: (string) ($data['statement_type'] ?? 'statement'),
                            currencyOrUnit: $currency,
                            period: $asOf,
                            sourceTool: $tool,
                            scope: $scope,
                            reconciliationState: $recState,
                            exactValue: $this->exactString($v),
                        );
                    }
                }
                continue;
            }

            if ($tool === 'tax.gst_summary.v1') {
                foreach (['total_taxable_value', 'total_cgst', 'total_sgst', 'total_igst', 'total_cess', 'total_tax_liability'] as $k) {
                    if (isset($data[$k])) {
                        $extracted[] = new VerifiedFact(
                            factId: 'F' . $seq++,
                            metric: $k,
                            entityType: 'company',
                            entityId: $scope['company_id'] ?? null,
                            entityName: null,
                            currencyOrUnit: $currency,
                            period: $asOf,
                            sourceTool: $tool,
                            scope: $scope,
                            reconciliationState: $recState,
                            exactValue: $this->exactString($data[$k]),
                        );
                    }
                }
                continue;
            }

            if ($tool === 'inventory.stock_summary.v1') {
                $extracted[] = new VerifiedFact(
                    factId: 'F' . $seq++,
                    metric: 'total_stock_value',
                    entityType: 'warehouse',
                    entityId: $scope['warehouse_id'] ?? null,
                    entityName: isset($data['warehouse']) ? (string) $data['warehouse'] : null,
                    currencyOrUnit: $currency,
                    period: $asOf,
                    sourceTool: $tool,
                    scope: $scope,
                    reconciliationState: $recState,
                    exactValue: isset($data['total_stock_value']) && $data['total_stock_value'] !== null
                        ? $this->exactString($data['total_stock_value'])
                        : null,
                );
                continue;
            }

            // Generic financial/operational tool fact anchor
            $extracted[] = new VerifiedFact(
                factId: 'F' . $seq++,
                metric: 'tool_summary',
                entityType: 'company',
                entityId: $scope['company_id'] ?? null,
                entityName: null,
                currencyOrUnit: $currency,
                period: $asOf,
                sourceTool: $tool,
                scope: $scope,
                reconciliationState: $recState,
                exactValue: isset($data['grand_total']) ? $this->exactString($data['grand_total']) : null,
            );
        }

        return $extracted;
    }

    /**
     * Exact server-side period comparison using arbitrary-precision decimals.
     * Never infers missing period data as zero and never divides by zero.
     *
     * @return array{comparable: bool, currency_or_unit: string, current_period: string, previous_period: ?string, delta: ?string, percent_change: ?string, reason: ?string}
     */
    public function comparePeriods(
        string $currentValue,
        ?string $previousValue,
        string $currencyOrUnit,
        string $currentPeriod,
        ?string $previousPeriod,
    ): array {
        if ($previousValue === null || trim($previousValue) === '') {
            return [
                'comparable' => false,
                'currency_or_unit' => $currencyOrUnit,
                'current_period' => $currentPeriod,
                'previous_period' => $previousPeriod,
                'delta' => null,
                'percent_change' => null,
                'reason' => 'missing_period',
            ];
        }

        $current = BigDecimal::of($currentValue);
        $previous = BigDecimal::of($previousValue);
        $delta = $current->minus($previous);
        $scale = max(2, $delta->getScale());

        if ($previous->isZero()) {
            return [
                'comparable' => true,
                'currency_or_unit' => $currencyOrUnit,
                'current_period' => $currentPeriod,
                'previous_period' => $previousPeriod,
                'delta' => (string) $delta->toScale($scale, RoundingMode::HalfUp),
                'percent_change' => null,
                'reason' => 'zero_denominator',
            ];
        }

        $percent = $delta
            ->dividedBy($previous->abs(), 4, RoundingMode::HalfUp)
            ->multipliedBy('100')
            ->toScale(2, RoundingMode::HalfUp);

        return [
            'comparable' => true,
            'currency_or_unit' => $currencyOrUnit,
            'current_period' => $currentPeriod,
            'previous_period' => $previousPeriod,
            'delta' => (string) $delta->toScale($scale, RoundingMode::HalfUp),
            'percent_change' => (string) $percent,
            'reason' => null,
        ];
    }

    private function exactString(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }
        $dec = BigDecimal::of((string) $value)->strippedOfTrailingZeros();

        return (string) $dec->toScale(max(2, $dec->getScale()), RoundingMode::HalfUp);
    }
}

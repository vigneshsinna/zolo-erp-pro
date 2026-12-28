<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\Evidence\VerifiedFact;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Deterministic builder that formats authoritative ERP facts into human-readable summaries.
 * Uses ONLY verified fields from tool payloads without hallucinating or inferring unverified data.
 */
class VerifiedSummaryBuilder
{
    /**
     * Build a status-aware verified response covering verified, unreconciled,
     * partial, no_data, and tool_error outcomes without inventing figures.
     *
     * @param array<int, array{tool: string, as_of: ?string, data: array, reconciled: bool}> $facts
     * @param string[] $warnings
     * @param list<VerifiedFact> $verifiedFacts
     */
    public function buildForStatus(string $answerStatus, array $facts, array $warnings = [], array $verifiedFacts = []): string
    {
        if ($answerStatus === 'no_data') {
            $lines = ['The ERP found no matching records for this request. No amounts are reported because no records matched the requested criteria.'];
            if (!empty($warnings)) {
                $lines[] = '> **Notice:** ' . implode(' ', array_values(array_unique($warnings)));
            }

            return implode("\n\n", $lines);
        }

        if ($answerStatus === 'tool_error') {
            $lines = ['The ERP could not complete this check, so no financial figures can be confirmed.'];
            if (!empty($warnings)) {
                $lines[] = '> **Notice:** ' . implode(' ', array_values(array_unique($warnings)));
            }

            return implode("\n\n", $lines);
        }

        $body = $this->build($facts, $warnings);
        if ($answerStatus === 'partial') {
            $body .= "\n\n> **Incomplete Result:** One or more ERP checks could not complete, so combined totals and cross-report conclusions are omitted.";
        }

        return $body;
    }

    /**
     * Build a deterministic markdown summary from verified facts and optional warnings.
     *
     * @param array<int, array{tool: string, as_of: ?string, data: array, reconciled: bool}> $facts
     * @param string[] $warnings
     */
    public function build(array $facts, array $warnings = []): string
    {
        if (empty($facts)) {
            return 'No verified ERP records were found for this query.';
        }

        $sections = [];
        foreach ($facts as $fact) {
            $tool = $fact['tool'] ?? '';
            $data = $fact['data'] ?? [];
            $asOf = $fact['as_of'] ?? null;
            $reconciled = (bool) ($fact['reconciled'] ?? true);

            $section = match ($tool) {
                'receivables.outstanding.v1' => $this->summarizeReceivablesOutstanding($data, $asOf, $reconciled),
                'receivables.invoices.v1' => $this->summarizeCustomerInvoices($data),
                'receivables.invoice_allocations.v1' => $this->summarizeInvoiceAllocations($data),
                'inventory.stock_summary.v1' => $this->summarizeInventoryStock($data, $reconciled),
                'erp_checks.duplicate_purchase.v1' => $this->summarizeDuplicatePurchase($data),
                'sales.summary.v1' => $this->summarizeSales($data),
                'payables.summary.v1' => $this->summarizePayables($data, $asOf, $reconciled),
                'accounting.statements.v1' => $this->summarizeFinancialStatements($data),
                'tax.gst_summary.v1' => $this->summarizeGst($data),
                'orders.open.v1' => $this->summarizeOpenOrders($data),
                'manufacturing.boms.v1' => $this->summarizeManufacturingBoms($data),
                'jobwork.status.v1' => $this->summarizeJobWork($data),
                'documents.preview.v1' => $this->summarizeDocumentPreview($data),
                'knowledge.query.v1' => $this->summarizeKnowledge($data),
                'copilot.help.v1' => $this->summarizeHelp($data),
                'purchase_order.create.v1' => $this->summarizePurchaseOrderProposal($data),
                'sales_order.create.v1' => $this->summarizeSalesOrderProposal($data),
                'grn.create.v1' => $this->summarizeGoodsReceivedNoteProposal($data),
                'purchase_bill.create.v1' => $this->summarizePurchaseBillProposal($data),
                'workflow.clarification.v1' => $this->summarizeClarification($data),
                default => $this->summarizeGeneric($tool, $data),
            };

            if ($section !== '') {
                $sections[] = $section;
            }
        }

        $result = implode("\n\n---\n\n", $sections);

        if (!empty($warnings)) {
            $uniqueWarnings = array_values(array_unique($warnings));
            $result .= "\n\n> **Notice:** " . implode(' ', $uniqueWarnings);
        }

        return $result;
    }

    protected function formatCurrency(string $code): string
    {
        return $code === 'INR' ? '₹' : ($code . ' ');
    }

    /**
     * Format decimal amounts without floating-point precision loss.
     * Preserves significant decimals beyond 2 places and places negative signs before currency symbols.
     */
    protected function formatAmount(string|int|float|null $value, string $currencySymbol, int $minScale = 2): string
    {
        if ($value === null || $value === '') {
            return 'unavailable';
        }

        $dec = BigDecimal::of((string) $value)->strippedOfTrailingZeros();
        $scale = max($minScale, $dec->getScale());
        $rounded = $dec->toScale($scale, RoundingMode::HalfUp);
        $isNegative = $rounded->isNegative();
        $absStr = (string) $rounded->abs();

        $parts = explode('.', $absStr, 2);
        $intPart = $parts[0];
        $fracPart = $parts[1] ?? '';

        $formattedInt = '';
        $len = strlen($intPart);
        for ($i = 0; $i < $len; $i++) {
            if ($i > 0 && ($len - $i) % 3 === 0) {
                $formattedInt .= ',';
            }
            $formattedInt .= $intPart[$i];
        }

        $num = $fracPart !== '' ? $formattedInt . '.' . $fracPart : $formattedInt;

        return ($isNegative ? '-' : '') . $currencySymbol . $num;
    }

    protected function formatDate(?string $asOf): string
    {
        if (empty($asOf)) {
            return date('j F Y');
        }
        $timestamp = strtotime($asOf);
        return $timestamp ? date('j F Y', $timestamp) : $asOf;
    }

    protected function summarizeDuplicatePurchase(array $data): string
    {
        $number = (string) ($data['supplier_invoice_no'] ?? '');
        $matches = $data['matches'] ?? [];
        $count = (string) ($data['potential_match_count'] ?? count($matches));
        $lines = ['### Possible Duplicate Supplier Invoice',
            'Invoice number: **'.str_replace(['*', "\n", "\r"], '', $number).'**',
            'Matching purchases in your authorized branch and financial year: **'.$count.'**'];
        foreach ($matches as $item) {
            $lines[] = '- '.($item['reference_no'] ?? 'Purchase #'.$item['id'])
                .' — Supplier: '.($item['supplier'] ?? 'Unspecified')
                .' — '.(!empty($item['is_reversed']) ? 'Reversed' :
                    (!empty($item['is_posted']) ? 'Posted' : 'Not posted'));
        }
        $lines[] = 'A matching invoice number is a warning, not proof of a duplicate. Confirm supplier identity, original invoice and status before posting.';
        return implode("\n", $lines);
    }

    protected function summarizeReceivablesOutstanding(array $data, ?string $asOf, bool $reconciled): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $dateFormatted = $this->formatDate($asOf);
        $totalDec = BigDecimal::of((string) ($data['total_outstanding'] ?? '0'));
        $totalFormatted = $this->formatAmount($data['total_outstanding'] ?? '0', $currency);
        $top = $data['top_customers'] ?? [];
        $count = (int) ($data['total_customers_with_dues'] ?? $data['customers_with_dues'] ?? count($top));

        $lines = [];
        $lines[] = "### Customer Outstanding Summary";
        $lines[] = "**As of {$dateFormatted}**";
        $lines[] = "- **Total Outstanding:** {$totalFormatted}";
        $lines[] = "- **Customers with Dues:** {$count}";

        if ($count === 1 && !empty($top)) {
            $cust = $top[0];
            $name = $cust['customer_name'] ?? $cust['name'] ?? 'Customer';
            $invCount = (int) ($cust['invoice_count'] ?? 1);
            $invWord = $invCount === 1 ? 'one invoice' : ($invCount === 2 ? 'two invoices' : "{$invCount} invoices");
            $maxOverdue = (int) ($cust['max_days_overdue'] ?? 0);
            $overdueSentence = $maxOverdue > 0
                ? "The oldest invoice is {$maxOverdue} days overdue."
                : "No invoices are currently overdue.";
            $lines[] = "The entire outstanding balance belongs to {$name}, across {$invWord}. {$overdueSentence}";
        } elseif ($count > 1 && !empty($top)) {
            $cust = $top[0];
            $name = $cust['customer_name'] ?? $cust['name'] ?? 'Top Customer';
            $balFormatted = $this->formatAmount($cust['outstanding_amount'] ?? $cust['open_balance'] ?? '0', $currency);
            $invCount = (int) ($cust['invoice_count'] ?? 1);
            $maxOverdue = (int) ($cust['max_days_overdue'] ?? 0);
            $overdueSentence = $maxOverdue > 0 ? " (oldest {$maxOverdue} days overdue)" : "";
            $lines[] = "Receivables are distributed across {$count} customers. The largest balance is {$name} with {$balFormatted} across {$invCount} invoice(s){$overdueSentence}.";

            $partyLines = [];
            foreach (array_slice($top, 0, 10) as $party) {
                $pName = $party['customer_name'] ?? $party['name'] ?? 'Customer';
                $pAmt = $this->formatAmount($party['outstanding_amount'] ?? $party['open_balance'] ?? '0', $currency);
                $pInv = (int) ($party['invoice_count'] ?? 0);
                $partyLines[] = "- **{$pName}**: {$pAmt} ({$pInv} invoice(s))";
            }
            $lines[] = "**Party Breakdown:**\n" . implode("\n", $partyLines);
        } elseif ($count === 0) {
            $lines[] = "There are currently no customer dues outstanding.";
        }

        if ($reconciled) {
            $lines[] = "Reconciled: No control-account variance.";
        } else {
            $lines[] = "Variance Reported: Control-account reconciliation difference detected.";
        }

        if ($count === 1 && $totalDec->isPositive()) {
            $lines[] = "Key takeaway: The receivables are concentrated in a single customer. Prioritising follow-up on the overdue invoices could improve collections.";
        } elseif ($count > 1 && $totalDec->isPositive()) {
            $lines[] = "Key takeaway: Prioritising collection on top overdue accounts will reduce aging risk and accelerate cash flow.";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeCustomerInvoices(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $customer = $data['customer']['name'] ?? 'Customer';
        $count = (int) ($data['invoice_count'] ?? 0);
        $totals = $data['totals'] ?? [];
        $totalOutstanding = $this->formatAmount($totals['outstanding_amount'] ?? '0', $currency);
        $overdue = $this->formatAmount($totals['overdue_amount'] ?? '0', $currency);
        $notYetDue = $this->formatAmount($totals['not_yet_due_amount'] ?? '0', $currency);

        $lines = [];
        $lines[] = "### Customer Invoice Breakdown";
        $lines[] = "For **{$customer}**, found **{$count} open invoice(s)** totaling **{$totalOutstanding}**.";
        $lines[] = "- **Overdue Amount:** {$overdue}\n- **Not Yet Due:** {$notYetDue}";

        $invoices = $data['invoices'] ?? [];
        if (!empty($invoices)) {
            $invLines = [];
            foreach (array_slice($invoices, 0, 5) as $inv) {
                $num = $inv['invoice_number'] ?? '-';
                $amt = $this->formatAmount($inv['open_amount'] ?? $inv['outstanding_amount'] ?? '0', $currency);
                $due = $inv['due_date'] ?? '-';
                $status = ($inv['is_overdue'] ?? false) ? 'Overdue' : 'Current';
                $invLines[] = "- **{$num}**: {$amt} (Due: {$due}, Status: {$status})";
            }
            $lines[] = "**Invoices:**\n" . implode("\n", $invLines);
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeInvoiceAllocations(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $inv = $data['invoice'] ?? [];
        $invNum = $inv['invoice_number'] ?? '-';
        $orig = $this->formatAmount($inv['original_amount'] ?? '0', $currency);
        $alloc = $this->formatAmount($inv['total_allocated'] ?? '0', $currency);
        $rem = $this->formatAmount($inv['remaining_balance'] ?? '0', $currency);
        $status = ucfirst(str_replace('_', ' ', (string) ($inv['status'] ?? 'open')));
        $allocCount = count($data['allocations'] ?? []);

        $lines = [];
        $lines[] = "### Invoice Payment Allocations";
        $lines[] = "Invoice **{$invNum}**: Original amount **{$orig}**, total allocated **{$alloc}**, remaining open balance **{$rem}** ({$status}).";

        if ($allocCount > 0) {
            $allocLines = [];
            foreach (array_slice($data['allocations'], 0, 5) as $a) {
                $doc = $a['contra_document_no'] ?? 'Receipt';
                $amt = $this->formatAmount($a['allocated_amount'] ?? '0', $currency);
                $dt = $a['allocation_date'] ?? '';
                $allocLines[] = "- Applied {$amt} via {$doc}" . ($dt ? " on {$dt}" : '');
            }
            $lines[] = "**Allocation History ({$allocCount} applied):**\n" . implode("\n", $allocLines);
        } else {
            $lines[] = "No payment or credit allocations have been applied to this invoice yet.";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeInventoryStock(array $data, bool $reconciled): string
    {
        if (($data['below_reorder_only'] ?? false) === true) {
            $count = (int) ($data['below_reorder_count'] ?? 0);
            $lines = ['### Products Below Reorder Level', '**Total matching products:** '.$count];
            foreach (($data['below_reorder_products'] ?? []) as $product) {
                $lines[] = '- '.($product['name'] ?? 'Product').' ('.($product['code'] ?? 'No code').')'
                    .': available '.($product['available'] ?? 'unknown').' '
                    .($product['unit'] ?? 'units').', reorder level '.($product['reorder_level'] ?? 'unknown')
                    .', shortage '.($product['shortage'] ?? 'unknown');
            }
            if ($count === 0) {
                $lines[] = 'No items with a configured positive alert quantity are currently below their reorder level.';
            } elseif ($count > count($data['below_reorder_products'] ?? [])) {
                $lines[] = 'Showing the first '.count($data['below_reorder_products']).' alerts. Open the stock report for more.';
            }
            if (!$reconciled) {
                $lines[] = 'Warning: stock projections did not reconcile with the inventory movement ledger.';
            }
            return implode("\n", $lines);
        }
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $wh = $data['warehouse'] ?? 'Active Warehouses';
        $tracked = (int) ($data['total_products_tracked'] ?? 0);
        $inStock = (int) ($data['in_stock_count'] ?? 0);
        $outOfStock = (int) ($data['out_of_stock_count'] ?? 0);
        $stockVal = $data['total_stock_value'] !== null ? $this->formatAmount($data['total_stock_value'], $currency) : null;

        $lines = [];
        $lines[] = "### Warehouse Stock Summary";
        $lines[] = "**Scope:** {$wh}";
        $lines[] = "- **Tracked Products:** {$tracked}\n- **In Stock:** {$inStock} | **Out of Stock:** {$outOfStock}";

        if ($stockVal !== null) {
            $lines[] = "- **Total Stock Valuation:** {$stockVal}";
        }

        $units = $data['units_summary'] ?? [];
        if (!empty($units)) {
            $uLines = [];
            foreach (array_slice($units, 0, 4) as $u) {
                $code = $u['unit'] ?? 'Units';
                $onHand = number_format((float) ($u['on_hand'] ?? 0), 2);
                $avail = number_format((float) ($u['available'] ?? 0), 2);
                $uLines[] = "- **{$code}**: {$onHand} on hand ({$avail} available)";
            }
            $lines[] = "**Unit Stock:**\n" . implode("\n", $uLines);
        }

        $lines[] = $reconciled
            ? "Reconciled: Physical projections match movement ledger."
            : "Variance Reported: Stock projections differ from the movement ledger.";

        return implode("\n\n", $lines);
    }

    protected function summarizeSales(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $totals = $data['totals'] ?? [];
        $salesCount = (int) ($totals['sales_count'] ?? 0);
        $gross = $this->formatAmount($totals['gross_sales'] ?? '0', $currency);
        $net = $this->formatAmount($totals['net_sales'] ?? '0', $currency);
        $tax = $this->formatAmount($totals['total_tax'] ?? '0', $currency);
        $dues = $this->formatAmount($totals['due_amount'] ?? '0', $currency);

        $lines = [];
        $lines[] = "### Sales Analytics Summary";
        $lines[] = "- **Completed Sales Count:** {$salesCount}\n- **Gross Sales:** {$gross}\n- **Net Sales:** {$net}\n- **Total Tax:** {$tax}\n- **Outstanding Balance:** {$dues}";

        $top = $data['top_products'] ?? [];
        if (!empty($top)) {
            $p = $top[0];
            $pName = $p['name'] ?? $p['code'] ?? 'Top Product';
            $pQty = $this->formatAmount($p['total_qty'] ?? '0', '');
            $pRev = $this->formatAmount($p['total_revenue'] ?? '0', $currency);
            $lines[] = "Top selling product: **{$pName}** with {$pQty} units sold ({$pRev}).";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizePayables(array $data, ?string $asOf, bool $reconciled): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $dateFormatted = $this->formatDate($asOf);
        $total = $this->formatAmount($data['total_outstanding'] ?? '0', $currency);
        $count = (int) ($data['supplier_count_with_dues'] ?? 0);
        $top = $data['top_suppliers'] ?? [];

        $lines = [];
        $lines[] = "### Accounts Payable Summary";
        $lines[] = "**As of {$dateFormatted}**";
        $lines[] = "- **Total Accounts Payable:** {$total}\n- **Suppliers with Dues:** {$count}";

        if ($count > 0 && !empty($top)) {
            $sup = $top[0];
            $name = $sup['name'] ?? 'Supplier';
            $bal = $this->formatAmount($sup['open_balance'] ?? '0', $currency);
            $invCount = (int) ($sup['invoice_count'] ?? 0);
            $overdue = (int) ($sup['max_days_overdue'] ?? 0);
            $lines[] = "Largest balance owed to **{$name}**: {$bal} across {$invCount} bill(s) (oldest {$overdue} days overdue).";
        }

        $lines[] = $reconciled ? "Reconciled: Control account verified." : "Variance reported in payables ledger.";

        return implode("\n\n", $lines);
    }

    protected function summarizeFinancialStatements(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $type = $data['statement_type'] ?? 'profit_and_loss';
        $summary = $data['summary'] ?? [];

        $lines = [];
        if ($type === 'profit_and_loss') {
            $lines[] = "### Profit & Loss Statement";
            $rev = $this->formatAmount($summary['total_revenue'] ?? '0', $currency);
            $gp = $this->formatAmount($summary['gross_profit'] ?? '0', $currency);
            $net = $this->formatAmount($summary['net_income'] ?? '0', $currency);
            $lines[] = "- **Total Revenue:** {$rev}\n- **Gross Profit:** {$gp}\n- **Net Income:** {$net}";
        } elseif ($type === 'balance_sheet') {
            $lines[] = "### Balance Sheet";
            $assets = $this->formatAmount($summary['total_assets'] ?? '0', $currency);
            $liab = $this->formatAmount($summary['total_liabilities'] ?? '0', $currency);
            $eq = $this->formatAmount($summary['total_equity'] ?? '0', $currency);
            $lines[] = "- **Total Assets:** {$assets}\n- **Total Liabilities:** {$liab}\n- **Total Equity:** {$eq}";
        } else {
            $lines[] = "### Trial Balance";
            $dr = $this->formatAmount($summary['total_debit'] ?? '0', $currency);
            $cr = $this->formatAmount($summary['total_credit'] ?? '0', $currency);
            $lines[] = "- **Total Debit:** {$dr}\n- **Total Credit:** {$cr}";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeGst(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $taxable = $this->formatAmount($data['total_taxable_value'] ?? '0', $currency);
        $cgst = $this->formatAmount($data['total_cgst'] ?? '0', $currency);
        $sgst = $this->formatAmount($data['total_sgst'] ?? '0', $currency);
        $liability = $this->formatAmount($data['total_tax_liability'] ?? '0', $currency);

        $lines = [];
        $lines[] = "### Statutory GST Breakdown";
        $lines[] = "- **Total Taxable Value:** {$taxable}\n- **CGST:** {$cgst}\n- **SGST:** {$sgst}";
        foreach (['total_igst' => 'IGST', 'total_cess' => 'Cess'] as $field => $label) {
            if (isset($data[$field])) {
                $lines[1] .= "\n- **{$label}:** " . $this->formatAmount($data[$field], $currency);
            }
        }
        $lines[1] .= "\n- **Total Tax Liability:** {$liability}";

        return implode("\n\n", $lines);
    }

    protected function summarizeOpenOrders(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $summary = $data['summary'] ?? [];
        $openCount = (int) ($summary['total_open_orders'] ?? 0);
        $salesVal = $summary['total_sales_value'] !== null ? $this->formatAmount($summary['total_sales_value'], $currency) : null;
        $purchVal = $summary['total_purchase_value'] !== null ? $this->formatAmount($summary['total_purchase_value'], $currency) : null;

        $lines = [];
        $lines[] = "### Open Orders & Fulfilment";
        $lines[] = "- **Total Open Orders:** {$openCount}";
        if ($salesVal !== null) {
            $lines[] = "- **Open Sales Order Value:** {$salesVal}";
        }
        if ($purchVal !== null) {
            $lines[] = "- **Open Purchase Order Value:** {$purchVal}";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeManufacturingBoms(array $data): string
    {
        $count = (int) ($data['total_boms_found'] ?? 0);
        $boms = $data['boms'] ?? [];

        $lines = [];
        $lines[] = "### Manufacturing Bill of Materials (BOM)";
        $lines[] = "Found **{$count} active BOM recipe(s)**.";

        if (!empty($boms)) {
            $b = $boms[0];
            $fg = $b['output_product']['name'] ?? 'Finished Good';
            $qty = $b['output_product']['output_qty'] ?? 1;
            $uom = $b['output_product']['uom'] ?? 'Unit';
            $compCount = $b['component_count'] ?? count($b['components'] ?? []);
            $lines[] = "Primary output: **{$fg}** (Yield: {$qty} {$uom}) with {$compCount} component item(s).";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeJobWork(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $summary = $data['summary'] ?? [];
        $pending = (int) ($summary['total_orders_pending'] ?? 0);
        $overdue = (int) ($summary['overdue_count'] ?? 0);
        $val = $this->formatAmount($summary['total_pending_value'] ?? '0', $currency);

        $lines = [];
        $lines[] = "### Job Work Processing Status";
        $lines[] = "- **Orders Pending:** {$pending}\n- **Overdue Orders:** {$overdue}\n- **Estimated Pending Value:** {$val}";

        return implode("\n\n", $lines);
    }

    protected function summarizeDocumentPreview(array $data): string
    {
        $currency = $this->formatCurrency($data['currency'] ?? 'INR');
        $ref = $data['reference_no'] ?? '-';
        $party = $data['party']['name'] ?? 'Party';
        $date = $data['date'] ?? '-';
        $total = $this->formatAmount($data['grand_total'] ?? '0', $currency);
        $status = ucfirst($data['status'] ?? 'Active');
        $docType = ucwords(str_replace('_', ' ', $data['document_type'] ?? 'Document'));

        $lines = [];
        $lines[] = "### {$docType} Receipt: {$ref}";
        $lines[] = "- **Status:** {$status}\n- **Party:** {$party}\n- **Document Date:** {$date}\n- **Grand Total:** {$total}";
        if (!empty($data['pdf_url'])) {
            $lines[] = "*Official printable PDF is ready. Use the View PDF or Download buttons below to review directly in chat.*";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizeKnowledge(array $data): string
    {
        $kw = $data['knowledge'] ?? [];
        $companyName = $kw['company']['name'] ?? 'Company';
        $branchCount = count($kw['company']['branches'] ?? []);

        $lines = [];
        $lines[] = "### Company Knowledge Profile";
        if (isset($kw['company'])) {
            $lines[] = "**Company:** {$companyName} ({$branchCount} active branch(es) in scope).";
        }
        if (isset($kw['return_policy']['approval_window_days'])) {
            $lines[] = "The return approval threshold is {$kw['return_policy']['approval_window_days']} days. Later returns require approval. The amount limit can also require approval within that period.";
        }

        return implode("\n\n", $lines);
    }

    protected function summarizePurchaseOrderProposal(array $data): string
    {
        $supplier = $data['supplier']['name'] ?? 'Supplier';
        $warehouse = $data['warehouse']['name'] ?? 'Warehouse';
        $date = $data['date'] ?? now()->toDateString();
        $totals = $data['totals'] ?? [];
        $grandTotal = $totals['grand_total'] ?? '0.00';
        $itemCount = count($data['items'] ?? []);

        $lines = [];
        $lines[] = "### Purchase Order Proposal (Status: Ordered)";
        $lines[] = "- **Supplier:** {$supplier}";
        $lines[] = "- **Warehouse:** {$warehouse}";
        $lines[] = "- **Order Date:** {$date}";
        $lines[] = "- **Total Items:** {$itemCount} lines (Qty: " . ($totals['total_qty'] ?? '0.00') . ")";
        $lines[] = "- **Subtotal:** ₹" . ($totals['subtotal'] ?? '0.00');
        $lines[] = "- **Tax Total:** ₹" . ($totals['tax_total'] ?? '0.00');
        $lines[] = "- **Grand Total:** ₹{$grandTotal}";
        $lines[] = "\n*This draft proposal requires explicit approval before placing the order in the purchase order register.*";

        return implode("\n", $lines);
    }

    protected function summarizeGoodsReceivedNoteProposal(array $data): string
    {
        $supplier = $data['supplier']['name'] ?? 'Supplier';
        $warehouse = $data['warehouse']['name'] ?? 'Warehouse';
        $date = $data['grn_date'] ?? now()->toDateString();
        $totals = $data['totals'] ?? [];
        $totalCost = $totals['total_cost'] ?? '0.00';
        $itemCount = count($data['items'] ?? []);

        $lines = [];
        $lines[] = "### Goods Received Note (GRN) Proposal";
        $lines[] = "- **Supplier:** {$supplier}";
        $lines[] = "- **Receiving Warehouse:** {$warehouse}";
        $lines[] = "- **Receipt Date:** {$date}";
        $lines[] = "- **Received Items:** {$itemCount} lines (Total Qty: " . ($totals['total_qty'] ?? '0.00') . ")";
        $lines[] = "- **Valuation Cost:** ₹{$totalCost}";
        if (!empty($data['purchase_order']['reference_no'])) {
            $lines[] = "- **Purchase Order:** #{$data['purchase_order']['reference_no']}";
        }
        $lines[] = "\n*This draft proposal will receive stock and post the inventory accrual journal upon approval.*";

        return implode("\n", $lines);
    }

    protected function summarizePurchaseBillProposal(array $data): string
    {
        $supplier = $data['supplier']['name'] ?? 'Supplier';
        $warehouse = $data['warehouse']['name'] ?? 'Warehouse';
        $date = $data['date'] ?? now()->toDateString();
        $totals = $data['totals'] ?? [];
        $grandTotal = $totals['grand_total'] ?? '0.00';
        $itemCount = count($data['items'] ?? []);

        $lines = [];
        $lines[] = "### Purchase Bill Proposal (Supplier Invoice)";
        $lines[] = "- **Supplier:** {$supplier}";
        $lines[] = "- **Warehouse:** {$warehouse}";
        $lines[] = "- **Bill Date:** {$date}";
        if (!empty($data['supplier_invoice_no'])) {
            $lines[] = "- **Vendor Invoice #:** {$data['supplier_invoice_no']}";
        }
        $lines[] = "- **Total Items:** {$itemCount} lines (Qty: " . ($totals['total_qty'] ?? '0.00') . ")";
        $lines[] = "- **Subtotal:** ₹" . ($totals['subtotal'] ?? '0.00');
        $lines[] = "- **Tax Total:** ₹" . ($totals['tax_total'] ?? '0.00');
        $lines[] = "- **Grand Total:** ₹{$grandTotal}";
        if (!empty($data['grn']['grn_no'])) {
            $lines[] = "- **Linked GRN:** #{$data['grn']['grn_no']} (Settles accrual, zero duplicate stock)";
        }
        $lines[] = "\n*This draft proposal will post Accounts Payable and Input Tax Credit upon approval.*";

        return implode("\n", $lines);
    }

    protected function summarizeSalesOrderProposal(array $data): string
    {
        $customer = $data['customer']['name'] ?? 'Customer';
        $warehouse = $data['warehouse']['name'] ?? 'Warehouse';
        $date = $data['date'] ?? now()->toDateString();
        $totals = $data['totals'] ?? [];
        $grandTotal = $totals['grand_total'] ?? '0.00';
        $itemCount = count($data['items'] ?? []);

        $lines = [];
        $lines[] = "### Sales Order Proposal (Commercial Booking)";
        $lines[] = "- **Customer:** {$customer}";
        $lines[] = "- **Dispatch Warehouse:** {$warehouse}";
        $lines[] = "- **Order Date:** {$date}";
        $lines[] = "- **Total Items:** {$itemCount} lines (Qty: " . ($totals['total_qty'] ?? '0.00') . ")";
        $lines[] = "- **Subtotal:** ₹" . ($totals['subtotal'] ?? '0.00');
        $lines[] = "- **Tax Total:** ₹" . ($totals['tax_total'] ?? '0.00');
        $lines[] = "- **Grand Total:** ₹{$grandTotal}";
        $lines[] = "\n*This commercial order proposal reserves stock upon approval without mutating financial ledgers.*";

        return implode("\n", $lines);
    }

    protected function summarizeClarification(array $data): string
    {
        $message = $data['message'] ?? 'Additional details are required to proceed with this proposal.';
        $requiredInputs = (array) ($data['required_inputs'] ?? []);
        $confirmedFields = (array) ($data['confirmed_fields'] ?? []);

        $lines = ['### Purchase Order — Missing Information Required'];
        $lines[] = $message;

        if (!empty($confirmedFields)) {
            $confirmedNames = array_map(fn(array $f): string => $f['label'] ?? $f['field'], $confirmedFields);
            $lines[] = "\n**Identified & Confirmed:** " . implode(', ', $confirmedNames) . '.';
        }

        if (!empty($requiredInputs)) {
            $lines[] = "\nPlease provide the required inputs in the form below to continue.";
        }

        return implode("\n", $lines);
    }

    protected function summarizeHelp(array $data): string
    {
        $count = (int) ($data['total_authorized_tools'] ?? 0);
        return "### Copilot Capabilities\nYou have **{$count} authorized ERP tools** available in this company context. Ask about customer receivables, stock balances, sales performance, or financial statements.";
    }

    protected function summarizeGeneric(string $tool, array $data): string
    {
        return "### Authoritative ERP Report ({$tool})\nVerified figures returned successfully.";
    }
}

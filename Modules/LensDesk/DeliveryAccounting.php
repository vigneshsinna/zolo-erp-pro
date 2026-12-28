<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Accounting\JournalEntry;
use App\Models\Sale;
use App\Services\Accounting\AccountingService;
use App\Services\Commercial\PostingAccounts;
use App\Services\Platform\CompanyContext;
use App\Support\LedgerAmount;
use Illuminate\Validation\ValidationException;

final class DeliveryAccounting extends AccountingService
{
    public function postJournalEntry(array $header, array $items, ?CompanyContext $context = null): JournalEntry
    {
        $fee = request()->attributes->get(Delivery::class);
        if (!$fee || $context?->companyId !== $fee[0] || ($header['reference_type'] ?? '') !== 'sale') {
            return parent::postJournalEntry($header, $items, $context);
        }

        // Split only the validated net service amount before the ERP posts
        // the original voucher. GST, rounding and receivable remain intact.
        $sale = Sale::visibleIn($context)->lockForUpdate()->findOrFail($header['reference_id']);
        $line = $sale->productSales()->forCompany($context)->where('product_id', $fee[1])->lockForUpdate()->sole();
        $accounts = app(PostingAccounts::class);
        $sales = $accounts->account('sales_revenue', $context, (int) auth()->id());
        $income = $accounts->account('shipping_income', $context, (int) auth()->id());
        foreach ($items as $i => $item) {
            if ($item['chart_of_account_id'] !== $sales) continue;
            $net = LedgerAmount::units($item['credit']);
            if ($net < $fee[2] || (float) $line->qty !== 1.0 || LedgerAmount::units($line->net_unit_price) !== $fee[2]) break;
            $items[$i]['credit'] = LedgerAmount::decimal($net - $fee[2]);
            $items[] = ['chart_of_account_id' => $income, 'credit' => LedgerAmount::decimal($fee[2])];
            return parent::postJournalEntry($header, $items, $context);
        }
        throw ValidationException::withMessages(['shipping_cost' => 'Review the delivery service amount and Shipping Income account.']);
    }
}

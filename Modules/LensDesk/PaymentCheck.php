<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Accounting\AccountOpenItem;
use App\Models\Sale;
use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\CompanyContext;
use App\Support\LedgerAmount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class PaymentCheck
{
    public function handle(Request $request, Closure $next)
    {
        $ctx = $request->attributes->get(CompanyContext::class);
        if (!$ctx || $request->input('kind') !== 'sale' || !Schema::hasTable('lens_desk_settings')
            || !Access::table('settings', $ctx)->where('enabled', true)->exists() || !IndustryProfileService::isOptical($ctx)) {
            return $next($request);
        }

        $ctx = Access::context($request, 'sale-payment-add');
        $batch = $request->routeIs('dues.batchSettle');
        $request->validate($batch ? [
            'bill_ids'=>'required|array|min:1', 'bill_ids.*'=>'integer|min:1|distinct',
            'party_id'=>'required|integer|min:1', 'total_amount'=>'required|numeric|gt:0|max:1000000000',
        ] : ['bill_id'=>'required|integer|min:1']);
        $ids = $batch ? $request->input('bill_ids') : [$request->integer('bill_id')];
        $bills = Sale::visibleIn($ctx)->where('company_id', $ctx->companyId)->where('branch_id', $ctx->branchId)
            ->when($batch, fn ($q) => $q->where('customer_id', $request->integer('party_id')))
            ->whereIn('id', $ids)->whereNotNull('posted_at')->whereNull('reversed_at')
            ->orderBy('created_at')->orderBy('id')->get();
        if ($bills->count() !== count($ids)) {
            return response()->json(['message'=>'Check the selected customer, branch and active bills. No payment was submitted.'], 422);
        }
        $items = AccountOpenItem::forCompany($ctx)->where('branch_id', $ctx->branchId)
            ->where('source_type', 'sale')->whereIn('source_id', $ids)->where('original_amount', '>', 0)
            ->get()->groupBy('source_id');
        $remaining = $batch ? LedgerAmount::units($request->input('total_amount')) : PHP_INT_MAX;
        $blocked = [];
        foreach ($bills as $bill) {
            if ($remaining <= 0) break;
            $due = LedgerAmount::units($bill->grand_total) - LedgerAmount::units($bill->paid_amount ?? 0);
            if ($due <= 90 && $batch) continue;
            $matches = $items->get($bill->id, collect());
            if ($matches->count() !== 1 || LedgerAmount::units($matches->first()->open_amount) !== $due) {
                $blocked[] = $bill->reference_no ?: '#'.$bill->id;
            }
            $remaining -= $due;
        }
        if ($blocked) {
            return response()->json([
                'message'=>'Payment paused. The invoice balance is missing or differs from the receivables ledger. No payment was posted. Ask accounting to reconcile these bills before retrying.',
                'review_bills'=>$blocked,
            ], 422);
        }
        return $next($request);
    }
}

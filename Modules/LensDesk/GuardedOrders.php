<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Ai\Schemas\OpticalSchemaFragment;
use App\Models\Purchase;
use App\Services\Commercial\OrderLifecycleService;
use App\Services\Platform\CompanyContext;
use App\Support\LedgerAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class GuardedOrders extends OrderLifecycleService
{
    private function enabled(CompanyContext $ctx): bool
    {
        return Schema::hasTable('lens_desk_settings')
            && Access::table('settings', $ctx)->where('enabled', true)->where('receiving', true)->exists();
    }

    private function stop(string $message): never
    {
        throw ValidationException::withMessages(['lens_receipt' => $message]);
    }

    // Resolve an unlinked bill before the ERP freezes its order reference. The ERP
    // still performs all UOM, remaining quantity, permission and allocation checks.
    public function resolveMaterialReferences(string $consumer, array $data, CompanyContext $context, ?Model $document = null): array
    {
        $data = parent::resolveMaterialReferences($consumer, $data, $context, $document);
        if (!in_array($consumer, ['sale','dc'], true) || !empty($data['sales_order_id'])
            || empty($data['items']) || !$this->enabled($context)) {
            return $data;
        }

        $rows = DB::table('lens_desk_order_lines as l')
            ->join('commercial_order_items as i', 'i.id', '=', 'l.item_id')
            ->join('sales_orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.company_id', $context->companyId)->where('i.company_id', $context->companyId)
            ->where('o.company_id', $context->companyId)->where('o.branch_id', $context->branchId)
            ->where('l.branch_id', $context->branchId)->where('l.source', 'third-party')
            ->whereColumn('i.order_id','o.id')->where('i.order_kind','sale')
            ->where('o.customer_id', $data['customer_id'] ?? 0)->whereIn('o.status',['open','partial'])
            ->whereColumn('i.qty_base','>','i.cancelled_qty_base')
            ->whereIn('i.product_id', array_column($data['items'], 'product_id'))
            ->orderBy('i.id')->lockForUpdate()
            ->get(['i.product_id','i.optical_spec_json','l.item_id','l.order_id','o.warehouse_id'])
            ->groupBy('product_id');
        if ($rows->isEmpty()) {
            return $data;
        }
        $orderId = null;
        foreach ($data['items'] as $index => $line) {
            $spec = OpticalSchemaFragment::normalizeLineOpticalFields($line);
            $matches = $rows->get($line['product_id'] ?? 0, collect())->filter(function ($row) use ($spec, $data) {
                if ((int) $row->warehouse_id !== (int) ($data['warehouse_id'] ?? 0)) {
                    return false;
                }
                $expected = json_decode($row->optical_spec_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                foreach (['lr','sph','cyl','axis','addition','base','dia'] as $field) {
                    if (($expected[$field] ?? null) !== ($spec[$field] ?? null)) {
                        return false;
                    }
                }
                return isset($spec['lr'], $spec['sph']);
            });
            $match = $matches->first();
            if ($matches->count() !== 1 || ($orderId && $orderId !== $match->order_id)
                || (!empty($line['order_item_id']) && (int) $line['order_item_id'] !== (int) $match->item_id)) {
                $this->stop('An outsourced lens order is open. Select the exact sales order and eye, or separate unrelated lines.');
            }
            $orderId = $match->order_id;
            $data['items'][$index]['order_item_id'] = $match->item_id;
        }
        $data['sales_order_id'] = $orderId;
        return $data;
    }

    public function prepareConsumer(string $consumer, array $data, CompanyContext $context, int $actor, ?Model $document = null): array
    {
        $fee = app()->bound('request') ? request()->attributes->get(Delivery::class) : null;
        if ($consumer === 'sale' && $fee && $fee[0] === $context->companyId && !empty($data['sales_order_id'])) {
            // Only the server-appended non-stock service has no order quantity.
            $line = array_pop($data['items']);
            if (!$data['items'] || (int) $line['product_id'] !== $fee[1] || !empty($line['order_item_id'])) {
                $this->stop('Check the linked order and delivery charge.');
            }
        }
        $plan = parent::prepareConsumer($consumer, $data, $context, $actor, $document);
        if (!$plan || $plan['order_kind'] !== 'sale' || !$this->enabled($context)) {
            return $plan;
        }
        $links = Access::table('order_lines', $context)->where('order_id', $plan['order_id'])
            ->where('source','third-party')->whereIn('item_id',array_column($plan['lines'],'order_item_id'))
            ->orderBy('item_id')->lockForUpdate()->get()->keyBy('item_id');
        foreach ($plan['lines'] as $line) {
            $link = $links->get($line['order_item_id']);
            if (!$link) {
                continue;
            }
            $receipt = Access::table('receipt_links', $context)->where('branch_id',$context->branchId)
                ->where('item_id',$link->item_id)->lockForUpdate()->first();
            $message = "Receive the outsourced {$link->eye} lens for order #{$link->order_id} before billing or dispatch.";
            if (!$receipt || $link->branch_id != $context->branchId || LedgerAmount::units($receipt->quantity) !== 10000) {
                $this->stop($message);
            }
            foreach ($line['stages'] as $qty) {
                if ($qty > 0 && LedgerAmount::units($qty) !== 10000) {
                    $this->stop('Use exactly one received piece per outsourced eye.');
                }
            }
            $warehouse = (int) $data['warehouse_id'];
            $bill = Purchase::visibleIn($context)->where('warehouse_id',$warehouse)
                ->where('supplier_id',$link->supplier_id)->whereNotNull('posted_at')->whereNull('reversed_at')
                ->lockForUpdate()->find($receipt->purchase_id);
            $billLine = $bill?->productPurchases()->forCompany($context)->lockForUpdate()->find($receipt->purchase_line_id);
            if (!$billLine || $billLine->product_id != $data['items'][$line['index']]['product_id']
                || (float) $billLine->recieved < 1 || (float) $billLine->return_qty > 0) {
                $this->stop($message.' Review the supplier bill and returns.');
            }

            // ImportPlan sends ordered portions of 500 lines using distinct receipt keys.
            $offset = Access::table('receipt_links',$context)->where('import_id',$receipt->import_id)
                ->where('id','<',$receipt->id)->count();
            $key = 'receipt:'.hash('sha256','lensdesk:'.$receipt->import_id.':'.intdiv($offset,500));
            $movement = DB::table('stock_movements')->where('company_id',$context->companyId)
                ->where('branch_id',$context->branchId)->where('warehouse_to_id',$warehouse)
                ->where('source_type','purchase')->where('source_id',$bill->id)
                ->where('idempotency_key',$key)->where('status','posted')->whereNotNull('posted_at')
                ->where('movement_date','<=',$data['business_date'] ?? today()->toDateString())
                ->lockForUpdate()->first();
            if (!$movement || DB::table('stock_movements')->where('company_id',$context->companyId)
                ->where('reversal_of_id',$movement->id)->lockForUpdate()->exists()
                || !DB::table('stock_movement_lines')->where('company_id',$context->companyId)
                    ->where('stock_movement_id',$movement->id)->where('warehouse_id',$warehouse)
                    ->where('product_id',$billLine->product_id)->where('qty_base',1)
                    ->where('attributes_json->commercial_line_id',(int)$billLine->id)->exists()) {
                $this->stop($message.' Check the receipt date and stock movement.');
            }
        }
        return $plan;
    }
}

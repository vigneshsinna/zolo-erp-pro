<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Support\Facades\DB;

/** A posted GRN must actually deliver the outstanding PO lines to this warehouse. */
final class ProcurementReceipt
{
    public function verify(AiPrincipal $actor, array $draft): array
    {
        $link = $draft['link'];
        $snapshot = $draft['snapshot'];
        $company = $actor->companyId;
        $id = DB::table('ai_action_executions')->where(['company_id' => $company, 'proposal_id' => $link['id'],
            'version' => $link['version'], 'status' => 'completed', 'erp_resource_type' => 'purchase_order'])->value('erp_resource_id');
        $unknown = ['status' => 'requires_reconciliation', 'message' => 'Check the original purchase order execution before retrying.'];
        if (!$id || !DB::table('idempotency_keys')->where(['company_id' => $company, 'response_type' => 'purchase',
            'key' => 'ai-action:'.$link['id'].':v'.$link['version'], 'response_ref' => $id])->exists()) return $unknown;
        $scope = ['company_id' => $company, 'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId,
            'supplier_id' => $draft['supplier_id'], 'warehouse_id' => $snapshot['warehouse']];
        if (!DB::table('purchases')->where($scope + ['id' => $id, 'status' => 4])->whereNull('deleted_at')->exists()) return $unknown;

        $query = DB::table('commercial_order_allocations as a')
            ->join('commercial_order_items as i', 'i.id', '=', 'a.order_item_id')
            ->join('goods_received_notes as g', 'g.id', '=', 'a.consumer_id')
            ->join('goods_received_note_items as line', 'line.id', '=', 'a.consumer_item_id')
            ->whereColumn('line.goods_received_note_id', 'g.id')->whereColumn('line.product_id', 'i.product_id')
            ->join('stock_movements as m', 'm.id', '=', 'g.stock_movement_id')
            ->whereColumn('m.source_id', 'g.id')->whereNull('m.reversal_of_id')
            ->where(['i.company_id' => $company, 'i.order_kind' => 'purchase', 'i.order_id' => $id,
                'a.company_id' => $company, 'a.consumer_type' => 'grn', 'a.stage' => 'delivery',
                'line.company_id' => $company, 'm.source_type' => 'goods_received_note',
                'm.branch_id' => $actor->branchId, 'm.financial_year_id' => $actor->financialYearId,
                'm.company_id' => $company, 'm.status' => 'posted', 'm.projection_mode' => 'applied'])
            ->whereNotNull('g.posted_at')->whereNull('a.released_at');
        foreach ($scope as $field => $value) $query->where('g.'.$field, $value);
        $received = $query->groupBy('i.product_id')->selectRaw('i.product_id, SUM(a.qty_base - a.returned_qty_base) AS delivered')
            ->pluck('delivered', 'product_id');
        foreach ($snapshot['lines'] as $line) {
            if (bccomp((string) ($received[$line['product_id']] ?? 0), $line['qty'], 4) < 0) {
                return ['order_id' => $id, 'status' => 'awaiting_receipt',
                    'message' => "Purchase order #{$id} saved. Waiting for a posted goods receipt against its outstanding lines."];
            }
        }
        return ['order_id' => $id, 'status' => 'received',
            'message' => "Purchase order #{$id} received. Sales rows still require current stock and pricing checks."];
    }
}

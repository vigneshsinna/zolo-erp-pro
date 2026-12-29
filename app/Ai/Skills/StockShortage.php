<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\CanonicalActionPayload;
use App\Models\Product;
use App\Services\Inventory\InventoryAvailabilityService;
use Illuminate\Support\Facades\DB;

/** Reviewed base-unit demand from a batch skill. Neither OCR nor a proposal is a stock receipt. */
final class StockShortage
{
    public function __construct(private readonly InventoryAvailabilityService $inventory) {}

    public function observe(AiPrincipal $actor, array $state, array $checks, array $transactions): array
    {
        $demand = $waiting = $warehouses = [];
        foreach ($state['rows'] as $key => $row) {
            $stock = isset($transactions[$key]) ? ($state['order_claims'][$key] ?? null) : ($checks[$key]['stock'] ?? null);
            if (!$stock || !empty($row['deferred'])) continue;
            if (!isset($transactions[$key]) && !isset($checks[$key]['check'])) {
                $waiting[] = $key;
            }
            foreach ($stock['demand'] as $product => $qty) {
                $demand[$key][$product] = (int) round($qty * 10000);
            }
            $warehouses[$stock['warehouse']] = true;
        }
        if (!$waiting) return [];
        abort_unless(count($warehouses) === 1, 409, 'Review each destination warehouse separately.');
        $warehouse = (int) array_key_first($warehouses);
        $lines = $this->lines($actor, $warehouse, $demand);
        if (!$lines) return [];
        $source = self::source($state, $demand);
        sort($waiting);
        return compact('warehouse', 'lines', 'source', 'demand', 'waiting');
    }

    /** An unchanged row may have advanced to a linked sales proposal since PO preparation. */
    private static function source(array $state, array $demand): string
    {
        $rows = [];
        foreach ($demand as $key => $_) {
            $row = $state['rows'][$key];
            unset($row['state']);
            if (isset($state['order_claims'][$key]) && $row['revision'] === $state['order_claims'][$key]['revision']) {
                $row['revision']--;
            }
            $rows[$key] = $row;
        }
        return CanonicalActionPayload::hash([$state['source'], $state['date'], $state['warehouse_id'] ?? null,
            $state['route'] ?? null, $rows, $demand]);
    }

    public function current(AiPrincipal $actor, array $state, array $snapshot): bool
    {
        return self::source($state, $snapshot['demand']) === $snapshot['source']
            && $this->lines($actor, $snapshot['warehouse'], $snapshot['demand']) == $snapshot['lines'];
    }

    private function lines(AiPrincipal $actor, int $warehouse, array $demand): array
    {
        $total = $lines = [];
        foreach ($demand as $row) {
            foreach ($row as $product => $qty) $total[$product] = ($total[$product] ?? 0) + $qty;
        }
        ksort($total);
        abort_unless(DB::table('warehouses')->where(['company_id' => $actor->companyId, 'branch_id' => $actor->branchId,
            'is_active' => true, 'id' => $warehouse])->exists(), 409);
        $products = Product::where('company_id', $actor->companyId)->where('is_active', true)
            ->whereIn('id', array_keys($total))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($products->count() === count($total), 409);
        DB::table('product_warehouse')->where(['company_id' => $actor->companyId, 'warehouse_id' => $warehouse])
            ->whereIn('product_id', array_keys($total))->orderBy('product_id')->lockForUpdate()->get();
        foreach ($total as $id => $qty) {
            $stock = $this->inventory->forProduct($id, $warehouse);
            abort_unless($stock['on_hand'] === $stock['ledger_on_hand'], 409, 'Reconcile stock before procurement.');
            $short = $qty - max(0, (int) round($stock['available'] * 10000));
            if ($short <= 0) continue;
            $lines[] = ['product_id' => $id, 'purchase_unit_id' => (int) $products[$id]->unit_id,
                'name' => $products[$id]->name, 'qty' => sprintf('%d.%04d', intdiv($short, 10000), $short % 10000)];
        }
        return $lines;
    }
}

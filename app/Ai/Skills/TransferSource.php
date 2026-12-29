<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Platform\CompanyContext;
use App\Support\LedgerAmount;

final class TransferSource implements RecoveryCondition
{
    public function inspect(CompanyContext $context, array $industry, array $snapshot): ?array
    {
        $sources = Warehouse::where(['company_id' => $context->companyId, 'branch_id' => $context->branchId,
            'is_active' => true, 'is_quarantine' => false])->whereNull('external_job_order_id')
            ->where('id', '<>', $snapshot['warehouse'])->orderBy('id')->limit(25)->pluck('name', 'id');
        if ($sources->isEmpty()) return null;
        $products = Product::where('company_id', $context->companyId)->where('is_active', true)
            ->whereIn('id', array_column($snapshot['lines'], 'product_id'))->get();
        if ($products->count() !== count($snapshot['lines'])) return null;
        $inventory = app(InventoryAvailabilityService::class);
        $eligible = [];
        foreach ($sources as $id => $name) {
            $balances = $inventory->forCatalogBatch($context, $products, [$id]);
            foreach ($snapshot['lines'] as $line) {
                $balance = $balances[$line['product_id']] ?? null;
                if (!$balance || !empty($balance['unreconciled'])
                    || ($balance['on_hand'] ?? 0) - ($balance['reserved'] ?? 0) < LedgerAmount::units($line['qty'])) continue 2;
            }
            $eligible[$id] = $name;
        }
        return $eligible ? ['sources' => $eligible] : null;
    }
}

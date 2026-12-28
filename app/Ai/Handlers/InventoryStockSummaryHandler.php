<?php

declare(strict_types=1);

namespace App\Ai\Handlers;

use App\Ai\Contracts\ErpToolHandlerInterface;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\ErpToolResult;
use App\Ai\Services\ReadInventoryStockSummary;

/**
 * Authoritative handler for 'inventory.stock_summary.v1'.
 */
class InventoryStockSummaryHandler implements ErpToolHandlerInterface
{
    public function __construct(
        protected ReadInventoryStockSummary $readFacade
    ) {}

    public function key(): string
    {
        return 'inventory.stock_summary.v1';
    }

    public function description(): string
    {
        return 'Get on-hand, reserved and available stock by unit. For a branch total or all warehouses, use only {"limit":10} without product or warehouse filters. Never invent IDs, pass nulls or use a branch ID as warehouse_id.';
    }

    public function risk(): string
    {
        return 'read_only';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'product_query' => [
                    'type' => 'string',
                    'description' => 'Optional product name or code to check stock availability for a specific item.',
                ],
                'product_lookup' => [
                    'type' => 'string',
                    'enum' => ['code', 'name_or_code'],
                    'description' => 'Resolve one product by exact SKU or by SKU/name. Ambiguous names require selection.',
                ],
                'warehouse_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Only for an explicitly identified single warehouse. Omit for totals across warehouses.',
                ],
                'below_reorder_only' => [
                    'type' => 'boolean',
                    'description' => 'Use the product alert_quantity threshold for branch-scoped low-stock alerts. No model estimates.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 50,
                    'default' => 10,
                    'description' => 'Number of top stock products to return (default 10, maximum 50).',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai.use'];
    }

    public function authorize(AiPrincipal $principal, array $input): bool
    {
        return $principal->isActive && $principal->hasTool($this->key());
    }

    public function execute(AiPrincipal $principal, array $validatedInput): ErpToolResult
    {
        return $this->readFacade->execute(
            principal: $principal,
            productQuery: $validatedInput['product_query'] ?? null,
            warehouseId: isset($validatedInput['warehouse_id']) ? (int) $validatedInput['warehouse_id'] : null,
            limit: (int) ($validatedInput['limit'] ?? 10),
            belowReorderOnly: (bool) ($validatedInput['below_reorder_only'] ?? false),
            productLookup: $validatedInput['product_lookup'] ?? null,
        );
    }
}


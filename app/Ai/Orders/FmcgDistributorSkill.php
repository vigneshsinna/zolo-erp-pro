<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Ai\DTOs\AiPrincipal;
use App\Models\Product;
use App\Models\Unit;
use App\Services\Commercial\ProductAliasService;
use App\Services\Industry\FmcgInventoryService;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\UomConversionService;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FmcgDistributorSkill implements IndustryOrderSkill
{
    public function instructions(): string
    {
        return 'Use singular units pc, bar, bottle, case, box, carton or pack. Preserve the ordered count. '
            .'Keep the explicit count per container in pack_size, otherwise null. Weight and volume belong in the product name.';
    }

    public function resolve(array $lines, CompanyContext $context, AiPrincipal $actor, int $customer, int $warehouse, string $date): array
    {
        $aliases = app(ProductAliasService::class)->visible($context, 'customer', $customer);
        $items = $stock = [];
        foreach ($lines as $index => $line) {
            $name = trim($line['product']);
            $matches = (clone $aliases)->where('normalized_name', ProductAliasService::normalize($name))->select('product_id');
            $products = Product::forCompany($context)->where('is_active', true)
                ->where(fn ($q) => $q->where('code', $name)->orWhere('name', $name)->orWhereIn('id', $matches))
                ->limit(2)->get();
            if ($products->count() !== 1) {
                $this->invalid('Line '.($index + 1).' needs one exact active product name or SKU.');
            }
            $p = $products->first();
            if ($p->type !== 'standard' || $p->is_variant || $p->is_imei || !$p->unit_id
                || (int) ($p->sale_unit_id ?: $p->unit_id) !== (int) $p->unit_id
                || (int) $p->tax_method === 2 || $p->is_diffPrice || $p->promotion || (float) $p->price <= 0 || !$p->tax_category_id) {
                $this->invalid("{$p->name} requires manual billing. Check product type, base selling unit, price and GST setup.");
            }
            $unit = strtolower(trim($line['unit']));
            $factor = $this->factor($p, $unit, $context);
            if (isset($line['pack_size']) && (int) $line['pack_size'] !== $factor) {
                $this->invalid("Pack size for {$p->name} differs from the ERP conversion of {$factor}.");
            }
            $qty = ($items[$p->id]['qty'] ?? 0) + (int) $line['quantity'] * $factor;
            if ($qty > 1000000) $this->invalid('Check the requested quantity and pack size.');
            $items[$p->id] = [
                'product_id' => (int) $p->id, 'qty' => (string) $qty,
                'sale_unit_id' => (int) $p->unit_id, 'net_unit_price' => (string) $p->price,
            ];
        }
        // A list price must not silently replace negotiated terms or free stock.
        if (DB::table('discount_plan_customers as c')->join('discount_plans as p', 'c.discount_plan_id', '=', 'p.id')
            ->where('c.company_id', $context->companyId)->where('p.company_id', $context->companyId)
            ->where('c.customer_id', $customer)->where('p.is_active', true)->exists()
            || DB::table('sales_quantity_schemes')->where('company_id', $context->companyId)
                ->whereIn('product_id', array_keys($items))->where('is_active', true)
                ->where('valid_from', '<=', $date)->where('valid_to', '>=', $date)->exists()) {
            $this->invalid('This order has a discount plan or quantity scheme. Use manual billing to confirm the terms.');
        }
        foreach ($items as $id => $item) {
            $available = app(InventoryAvailabilityService::class)->forProduct($id, $warehouse);
            $product = Product::forCompany($context)->findOrFail($id);
            if ($available['on_hand'] !== $available['ledger_on_hand']) {
                $this->invalid("Reconcile warehouse stock for {$product->name} before billing.");
            }
            if ($available['available'] < $item['qty']) {
                $this->invalid("{$product->name} needs {$item['qty']} base units. Only {$available['available']} available.");
            }
            $picks = $product->is_batch ? app(FmcgInventoryService::class)->suggest(
                $id, $warehouse, (float) $item['qty'], $date, $context, $actor->actorId
            ) : [];
            foreach ($picks as $pick) {
                $batch = app(InventoryAvailabilityService::class)->forProduct($id, $warehouse, null, $pick['product_batch_id']);
                if ($batch['on_hand'] !== $batch['ledger_on_hand'] || $batch['available'] < $pick['qty_base']) {
                    $this->invalid("Check reservations and stock for {$product->name}, batch {$pick['batch_no']}.");
                }
            }
            $stock[] = ['available' => $available['available'], 'reserved' => $available['reserved'], 'batches' => $picks];
        }

        return [array_values($items), $stock];
    }

    private function factor(Product $product, string $requested, CompanyContext $context): int
    {
        $base = Unit::where('company_id', $context->companyId)->where('is_active', true)->find($product->unit_id);
        if (!$base) $this->invalid("Missing active base unit for {$product->name}.");
        $code = strtolower($base->unit_code);
        if ($requested === $code || $requested === strtolower($base->unit_name)) return 1;
        if (in_array($requested, ['pc', 'pcs', 'piece', 'bottle', 'bar'], true)
            && in_array($code, ['pc', 'pcs', 'nos', 'each', 'ea'], true)) return 1;

        $aliases = match ($requested) {
            'case' => ['CASE', 'CS'], 'box' => ['BOX', 'BX'], 'carton' => ['CARTON', 'CTN'],
            'pack' => ['PACK', 'PK'], default => [],
        };
        $units = Unit::where('company_id', $context->companyId)->where('is_active', true)->whereIn('unit_code', $aliases)->get();
        if ($units->count() !== 1) $this->invalid("Check the selling unit for {$product->name}.");
        try {
            $factor = app(UomConversionService::class)->toBase($product, 1, $units->first()->id);
        } catch (\InvalidArgumentException) {
            $this->invalid("Configure the {$requested} conversion for {$product->name}.");
        }
        if ($factor < 1 || $factor > 10000 || floor($factor) !== $factor) $this->invalid('Invalid package conversion.');

        return (int) $factor;
    }

    public function findMissingProducts(array $lines, CompanyContext $context, int $customer): array
    {
        $aliases = app(ProductAliasService::class)->visible($context, 'customer', $customer);
        $missing = [];
        foreach ($lines as $index => $line) {
            $name = trim((string) ($line['product'] ?? ''));
            if ($name === '') {
                continue;
            }
            $matches = (clone $aliases)->where('normalized_name', ProductAliasService::normalize($name))->select('product_id');
            $count = Product::forCompany($context)->where('is_active', true)
                ->where(fn ($q) => $q->where('code', $name)->orWhere('name', $name)->orWhereIn('id', $matches))
                ->limit(2)->count();
            if ($count === 0) {
                $missing[] = [
                    'line_index' => $index,
                    'product' => $name,
                    'quantity' => (int) ($line['quantity'] ?? 1),
                    'unit' => (string) ($line['unit'] ?? 'pc'),
                    'pack_size' => isset($line['pack_size']) ? (int) $line['pack_size'] : null,
                ];
            }
        }

        return $missing;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['items' => $message]);
    }
}

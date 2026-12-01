<?php

namespace App\Services\Warranty;

use App\Models\Category;
use App\Models\CompanyWarrantySetting;
use App\Models\Product;
use App\Services\Platform\CompanyContext;
use App\Support\Database\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates 3-tier warranty eligibility and duration inheritance:
 * 1. Product override (`products.warranty_enabled`: null=inherit, 1=enable, 0=exclude)
 * 2. Category default (`categories.has_warranty`: null=inherit company policy, 1=enable, 0=exclude)
 * 3. Company policy (`company_warranty_settings.default_category_policy`: opt_in | all_unless_excluded)
 */
class WarrantyEligibilityService
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
    ) {
    }

    /**
     * @return array{eligible: bool, duration_months: int, source: string}
     */
    public function resolveForProduct(Product $product, CompanyContext|int $company): array
    {
        $cfg = $this->settings->forCompany($company);
        if (!(bool) $cfg->warranty_enabled) {
            return ['eligible' => false, 'duration_months' => 0, 'source' => 'disabled'];
        }

        $schema = app(SchemaCache::class);
        $conn = DB::connection();

        $productOverride = $schema->hasColumn($conn, 'products', 'warranty_enabled')
            ? $product->getAttribute('warranty_enabled')
            : null;

        if ($productOverride === false || $productOverride === 0 || $productOverride === '0') {
            return ['eligible' => false, 'duration_months' => 0, 'source' => 'product_override'];
        }

        $category = $this->resolveCategory($product);
        $durationMonths = $this->resolveDurationMonths($product, $category, $cfg);

        if ($productOverride === true || $productOverride === 1 || $productOverride === '1') {
            return ['eligible' => true, 'duration_months' => $durationMonths, 'source' => 'product_override'];
        }

        // Check category explicit rule when column exists
        $categoryFlag = ($category && $schema->hasColumn($conn, 'categories', 'has_warranty'))
            ? $category->getAttribute('has_warranty')
            : null;

        if ($categoryFlag === false || $categoryFlag === 0 || $categoryFlag === '0') {
            return ['eligible' => false, 'duration_months' => 0, 'source' => 'category'];
        }

        if ($categoryFlag === true || $categoryFlag === 1 || $categoryFlag === '1') {
            return ['eligible' => true, 'duration_months' => $durationMonths, 'source' => 'category'];
        }

        // Inherit company default policy when product=null and category=null
        if ($cfg->default_category_policy === 'all_unless_excluded') {
            return ['eligible' => true, 'duration_months' => $durationMonths, 'source' => 'company_default'];
        }

        // Fallback: if company uses opt_in AND legacy product has explicit >0 warranty duration saved before this module, treat opt_in strictly via category/override
        return ['eligible' => false, 'duration_months' => 0, 'source' => 'company_default'];
    }

    public function resolveDurationMonths(Product $product, ?Category $category, CompanyWarrantySetting $cfg): int
    {
        $rawDuration = $product->getAttribute('warranty');
        if (is_numeric($rawDuration) && (int) $rawDuration > 0) {
            $value = (int) $rawDuration;
            $type = strtolower((string) ($product->getAttribute('warranty_type') ?? 'months'));

            return match ($type) {
                'years', 'year' => max(1, $value * 12),
                'days', 'day' => max(1, (int) ceil($value / 30)),
                default => max(1, $value),
            };
        }

        $schema = app(SchemaCache::class);
        $conn = DB::connection();
        if ($category && $schema->hasColumn($conn, 'categories', 'default_warranty_months')) {
            $catMonths = $category->getAttribute('default_warranty_months');
            if (is_numeric($catMonths) && (int) $catMonths > 0) {
                return (int) $catMonths;
            }
        }

        return max(1, (int) ($cfg->default_warranty_months ?: 12));
    }

    private function resolveCategory(Product $product): ?Category
    {
        if ($product->relationLoaded('category')) {
            return $product->getRelation('category');
        }
        $categoryId = $product->getAttribute('category_id');
        if (!$categoryId) {
            return null;
        }

        return Category::withoutGlobalScopes()->find($categoryId);
    }
}

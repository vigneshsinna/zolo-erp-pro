<?php

namespace Tests\Feature;

use App\Http\Controllers\SaleController;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Fulfillment\LabNumberService;
use App\Services\Platform\CompanyContext;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CommercialTestCase;

class ProductUpdateFlowTest extends CommercialTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasTable('general_settings')) {
            Schema::create('general_settings', function (Blueprint $table) {
                $table->increments('id');
                $table->string('site_title')->nullable();
                $table->string('currency')->nullable();
                $table->string('date_format')->nullable()->default('d-m-Y');
                $table->string('modules')->nullable();
                $table->timestamps();
            });
            DB::table('general_settings')->insert(['id' => 1, 'site_title' => 'TestERP', 'date_format' => 'd-m-Y']);
        }

        foreach (['brands', 'custom_fields', 'product_variants'] as $tbl) {
            if (!Schema::hasTable($tbl)) {
                Schema::create($tbl, function (Blueprint $table) use ($tbl) {
                    $table->increments('id');
                    if ($tbl === 'brands') {
                        $table->unsignedBigInteger('company_id')->nullable();
                        $table->string('title')->nullable();
                        $table->boolean('is_active')->default(true);
                    } elseif ($tbl === 'custom_fields') {
                        $table->string('belongs_to')->nullable();
                        $table->string('name')->nullable();
                    } elseif ($tbl === 'product_variants') {
                        $table->unsignedBigInteger('product_id')->nullable();
                        $table->unsignedBigInteger('variant_id')->nullable();
                        $table->integer('position')->default(1);
                        $table->string('item_code')->nullable();
                        $table->double('additional_cost')->nullable();
                        $table->double('additional_price')->nullable();
                        $table->double('qty')->default(0);
                    }
                    $table->timestamps();
                });
            }
        }

        Schema::table('products', function (Blueprint $table) {
            foreach (['is_batch', 'is_imei', 'is_variant'] as $boolCol) {
                $table->boolean($boolCol)->nullable()->default(false)->change();
            }
            foreach ([
                'slug', 'brand_id', 'purchase_unit_id', 'profit_margin_type', 'profit_margin',
                'wholesale_price', 'daily_sale_objective', 'promotion_price', 'starting_date', 'last_date',
                'image', 'file', 'is_embeded', 'is_diffPrice', 'is_initial_stock', 'featured', 'promotion',
                'warranty', 'warranty_type', 'guarantee', 'guarantee_type', 'product_details', 'extras',
                'related_products', 'tax_id', 'tax_method', 'product_usage',
                'variant_option', 'variant_value', 'product_list', 'variant_list', 'qty_list', 'price_list',
                'short_description', 'specification', 'wastage_percent', 'combo_unit_id', 'production_cost', 'is_recipe',
            ] as $col) {
                if (!Schema::hasColumn('products', $col)) {
                    $table->string($col)->nullable();
                }
            }
        });

        (require database_path('migrations/2026_11_27_000001_create_company_warranty_settings_table.php'))->up();
        (require database_path('migrations/2026_11_27_000002_create_warranties_table.php'))->up();
        (require database_path('migrations/2026_11_27_000003_create_warranty_claim_events_table.php'))->up();
        (require database_path('migrations/2026_11_27_000004_add_warranty_and_lab_columns_to_erp_tables.php'))->up();
        (require database_path('migrations/2026_11_27_000005_add_lab_print_on_create_to_warranty_settings.php'))->up();

        app(SchemaCache::class)->flush();
        config(['app.user_verified' => true]);
    }

    public function test_product_edit_blade_javascript_compiles_with_zero_syntax_errors(): void
    {
        foreach ([
            resource_path('views/backend/product/edit.blade.php'),
            resource_path('views/backend/warranty/settings.blade.php'),
            resource_path('views/backend/fulfillment/lab_settings.blade.php'),
            resource_path('views/backend/fulfillment/shipping_settings.blade.php'),
            resource_path('views/backend/sale/lab_receipt.blade.php'),
            resource_path('views/backend/packing_slip/invoice.blade.php'),
        ] as $path) {
            $raw = file_get_contents($path);
            preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $raw, $matches);
            $this->assertNotEmpty($matches[1], basename($path) . ' should contain script block.');
            $lastScript = preg_replace('/var\s+lims_product_code\s*=\s*\[.*?\];/s', 'var lims_product_code = [];', end($matches[1]));
            // Strip Blade control directives and inline PHP echo statements cleanly for JS structural syntax verification
            $js = preg_replace('/@if\b[^\r\n]*/', 'if (true) {', $lastScript);
            $js = preg_replace('/@elseif\b[^\r\n]*/', '} else if (true) {', $js);
            $js = preg_replace('/@else\b/', '} else {', $js);
            $js = preg_replace('/@endif\b/', '}', $js);
            $js = preg_replace('/@foreach\b[^\r\n]*/', '', $js);
            $js = preg_replace('/@endforeach\b/', '', $js);
            $js = preg_replace('/<\?php.*?\?>/s', '0', $js);
            $js = preg_replace('/@json\([^\r\n]*/', '{}', $js);
            $js = preg_replace('/"\{\{.*?\}\}"|\'\{\{.*?\}\}\'|\{\{.*?\}\}|\{\!\!.*?\!\!\}/', '1', $js);
            $tmp = tempnam(sys_get_temp_dir(), 'bladejs_') . '.js';
            file_put_contents($tmp, $js);
            $output = [];
            $exit = 0;
            exec('node --check ' . escapeshellarg($tmp) . ' 2>&1', $output, $exit);
            @unlink($tmp);
            $this->assertSame(0, $exit, basename($path) . ' JS syntax error: ' . implode("\n", $output));
        }
    }

    public function test_update_product_endpoint_updates_product_and_warranty_override(): void
    {
        $product = Product::forceCreate([
            'company_id' => $this->company->id,
            'name' => ',',
            'code' => 'ITM-245453',
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'category_id' => 1,
            'unit_id' => 1,
            'sale_unit_id' => 1,
            'purchase_unit_id' => 1,
            'cost' => 0,
            'price' => 0,
            'is_active' => true,
        ]);

        $this->actingAs(User::findOrFail(1));
        $this->withoutMiddleware();

        $res = $this->postJson(route('products.updateProduct'), [
            'id' => $product->id,
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'name' => 'Updated Lens Product',
            'code' => 'ITM-245453',
            'category_id' => 1,
            'unit_id' => 1,
            'sale_unit_id' => 1,
            'purchase_unit_id' => 1,
            'cost' => '0',
            'profit_margin_type' => 'percentage',
            'profit_margin' => '25.00',
            'price' => '0',
            'warranty' => '1',
            'warranty_type' => 'Months',
            'guarantee' => '1',
            'guarantee_type' => 'Months',
            'warranty_enabled' => '1',
        ]);

        $res->assertOk()->assertJson(['success' => true]);

        $fresh = Product::withoutGlobalScopes()->findOrFail($product->id);
        $this->assertSame('Updated Lens Product', $fresh->name);
        $this->assertTrue((bool) $fresh->warranty_enabled);

        // Purchase-only usage stays out of sales search until changed to composite or sale
        $resUsage = $this->postJson(route('products.updateProduct'), [
            'id' => $product->id,
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'name' => 'Updated Lens Product',
            'code' => 'ITM-245453',
            'product_usage' => 'purchase',
            'category_id' => 1,
            'unit_id' => 1,
            'sale_unit_id' => 1,
            'purchase_unit_id' => 1,
            'cost' => '0',
            'profit_margin_type' => 'percentage',
            'profit_margin' => '25.00',
            'price' => '0',
        ]);
        $resUsage->assertOk();
        $this->assertSame([], app(\App\Services\Commercial\ProductQueryService::class)->search('Updated', $this->context(), 'customer', 1));

        $resComposite = $this->postJson(route('products.updateProduct'), [
            'id' => $product->id,
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'name' => 'Updated Lens Product',
            'code' => 'ITM-245453',
            'product_usage' => 'composite',
            'category_id' => 1,
            'unit_id' => 1,
            'sale_unit_id' => 1,
            'purchase_unit_id' => 1,
            'cost' => '0',
            'profit_margin_type' => 'percentage',
            'profit_margin' => '25.00',
            'price' => '0',
        ]);
        $resComposite->assertOk();
        $this->assertCount(1, app(\App\Services\Commercial\ProductQueryService::class)->search('Updated', $this->context(), 'customer', 1));
    }

    public function test_sales_order_assigns_lab_no_and_renders_lab_receipt_with_autoprint(): void
    {
        $ctx = $this->context();
        app(WarrantySettingsService::class)->saveForCompany($ctx, [
            'lab_no_enabled' => true,
            'lab_no_auto_on_create' => true,
            'lab_no_print_on_create' => true,
            'lab_no_prefix' => 'JOB-',
            'lab_no_next' => 10,
            'lab_no_padding' => 3,
        ]);

        $stockProduct = $this->stock(100);
        $stockProduct->name = 'Progressive Lens';
        $stockProduct->code = 'PRG-1';
        $stockProduct->product_usage = 'composite';
        $stockProduct->save();
        $this->actingAs(User::findOrFail(1));

        // Ensure ProductQueryService::search works cleanly for both sales and warranty metadata
        $searchHits = app(\App\Services\Commercial\ProductQueryService::class)->search('Progressive', $ctx, 'customer', 1);
        $this->assertCount(1, $searchHits);
        $this->assertSame('Progressive Lens', $searchHits[0]['name']);

        $order = app(\App\Services\Commercial\OrderLifecycleService::class)->createSale([
            'customer_id' => 1,
            'warehouse_id' => 1,
            'business_date' => '2026-10-03',
            'items' => [[
                'product_id' => $stockProduct->id,
                'sale_unit_id' => 1,
                'qty' => 1,
                'net_unit_price' => 250,
            ]],
        ], 'key-lab-order-1', $ctx, 1);

        $this->assertSame('JOB-010', $order->lab_no);

        $req = Request::create('/sales/lab_receipt/' . $order->id, 'GET', ['order' => '1', 'autoprint' => '1']);
        $req->attributes->set(CompanyContext::class, $ctx);
        $req->setUserResolver(fn () => User::findOrFail(1));

        $view = app(SaleController::class)->genLabReceipt($req, $order->id);
        $html = $view->render();
        $this->assertStringContainsString('JOB-010', $html);
        $this->assertStringContainsString('Progressive Lens', $html);
        $this->assertStringContainsString('autoPrintOnLoad = true', $html);
    }

    public function test_product_query_service_resolves_warranty_eligibility_with_context(): void
    {
        $ctx = $this->context();
        app(WarrantySettingsService::class)->saveForCompany($ctx, [
            'warranty_enabled' => true,
            'default_warranty_months' => 18,
            'category_policy' => 'opt_in',
        ]);

        $product = $this->stock(25);
        $product->forceFill([
            'name' => 'Warranty Enabled Lens',
            'code' => 'WRN-LENS-1',
            'product_usage' => 'composite',
            'warranty_enabled' => true,
        ])->save();

        $hits = app(\App\Services\Commercial\ProductQueryService::class)->search('Warranty', $ctx, 'customer', 1);
        $this->assertCount(1, $hits);
        $this->assertTrue($hits[0]['warranty_eligible']);
        $this->assertSame(18, $hits[0]['warranty_months']);
    }

    public function test_voucher_preview_modal_and_product_details_use_design_tokens_and_dripicons(): void
    {
        $voucherCss = file_get_contents(public_path('css/pages/voucher-preview-modal.css'));
        $historyCss = file_get_contents(public_path('css/pages/product-history.css'));
        $forbiddenAccents = ['/#7c3aed/i', '/#6d28d9/i', '/#5b21b6/i', '/#ede9fe/i', '/#ddd6fe/i', '/#fdf4ff/i', '/#f0abfc/i'];

        foreach (['voucher-preview-modal.css' => $voucherCss, 'product-history.css' => $historyCss] as $name => $css) {
            foreach ($forbiddenAccents as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $css, "$name must use semantic tokens instead of $pattern");
            }
        }
        $this->assertStringContainsString('.voucher-close-btn', $voucherCss);

        $indexBlade = file_get_contents(resource_path('views/backend/product/index.blade.php'));
        $start = strpos($indexBlade, '<div id="product-details"');
        $end = strpos($indexBlade, '@endsection', $start ?: 0);
        $this->assertNotFalse($start);
        $modalSlice = substr($indexBlade, $start, $end - $start);
        $this->assertDoesNotMatchRegularExpression('/\bfa\s+fa-/i', $modalSlice);
        $this->assertStringContainsString('dripicons-', $modalSlice);
        $this->assertStringContainsString('id="product-modal-usage-badge"', $modalSlice);
    }
}

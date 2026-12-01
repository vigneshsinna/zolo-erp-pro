<?php

namespace Tests\Feature;

use App\Http\Controllers\PackingSlipController;
use App\Models\CompanyWarrantySetting;
use App\Models\Product;
use App\Models\Product_Sale;
use App\Models\Sale;
use App\Models\User;
use App\Services\Fulfillment\LabNumberService;
use App\Services\Platform\CompanyContext;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CompanyContextTestCase;

class LabReceiptAndShippingLabelsTest extends CompanyContextTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasTable('categories')) {
            Schema::create('categories', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('name');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('packing_slips')) {
            Schema::create('packing_slips', function (Blueprint $table) {
                $table->increments('id');
                $table->string('reference_no');
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->unsignedBigInteger('delivery_id')->nullable();
                $table->string('amount')->nullable();
                $table->string('status')->default('Pending');
                $table->timestamps();
            });
        }

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'is_active')) $table->boolean('is_active')->default(true);
            if (!Schema::hasColumn('customers', 'phone_number')) $table->string('phone_number')->nullable();
            if (!Schema::hasColumn('customers', 'address')) $table->text('address')->nullable();
            if (!Schema::hasColumn('customers', 'city')) $table->string('city')->nullable();
            if (!Schema::hasColumn('customers', 'postal_code')) $table->string('postal_code')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'category_id')) $table->unsignedBigInteger('category_id')->nullable();
            if (!Schema::hasColumn('products', 'warranty')) $table->string('warranty')->nullable();
            if (!Schema::hasColumn('products', 'warranty_type')) $table->string('warranty_type')->nullable();
            if (!Schema::hasColumn('products', 'is_active')) $table->boolean('is_active')->default(true);
        });

        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'reversed_at')) $table->timestamp('reversed_at')->nullable();
            if (!Schema::hasColumn('sales', 'shipping_name')) $table->string('shipping_name')->nullable();
            if (!Schema::hasColumn('sales', 'shipping_phone')) $table->string('shipping_phone')->nullable();
            if (!Schema::hasColumn('sales', 'shipping_address')) $table->text('shipping_address')->nullable();
            if (!Schema::hasColumn('sales', 'shipping_city')) $table->string('shipping_city')->nullable();
            if (!Schema::hasColumn('sales', 'shipping_zip')) $table->string('shipping_zip')->nullable();
        });

        (require database_path('migrations/2026_11_27_000001_create_company_warranty_settings_table.php'))->up();
        (require database_path('migrations/2026_11_27_000002_create_warranties_table.php'))->up();
        (require database_path('migrations/2026_11_27_000003_create_warranty_claim_events_table.php'))->up();
        (require database_path('migrations/2026_11_27_000004_add_warranty_and_lab_columns_to_erp_tables.php'))->up();
        (require database_path('migrations/2026_11_27_000005_add_lab_print_on_create_to_warranty_settings.php'))->up();
        (require database_path('migrations/2026_11_27_000006_add_bulk_print_enabled_to_company_warranty_settings.php'))->up();

        app(SchemaCache::class)->flush();

        DB::table('customers')->insert([
            'id' => 11, 'company_id' => $this->company->id, 'name' => 'Apex Optics Store',
            'is_active' => true, 'city' => 'Bengaluru', 'postal_code' => '560001', 'phone_number' => '9000112233',
        ]);
        DB::table('warehouses')->where('id', 1)->update(['company_id' => $this->company->id, 'branch_id' => $this->branch->id]);
        DB::table('billers')->where('id', 1)->update(['company_id' => $this->company->id]);
    }

    public function test_lab_number_sequence_supports_company_isolation_and_reset_modes(): void
    {
        $ctxA = $this->resolver->resolve(1, $this->company->id, $this->branch->id, $this->year->id);
        $ctxB = $this->resolver->resolve(2, $this->other->id, $this->otherBranch->id, $this->otherYear->id);

        $settingsSvc = app(WarrantySettingsService::class);
        $labSvc = app(LabNumberService::class);

        $settingsSvc->saveForCompany($ctxA, [
            'lab_no_enabled' => true,
            'lab_no_prefix' => 'JOB-',
            'lab_no_next' => 1,
            'lab_no_padding' => 3,
            'lab_no_reset_mode' => 'cyclic',
            'lab_no_max' => 2,
        ]);
        $settingsSvc->saveForCompany($ctxB, [
            'lab_no_enabled' => true,
            'lab_no_prefix' => 'TRAY-',
            'lab_no_next' => 1,
            'lab_no_padding' => 2,
            'lab_no_reset_mode' => 'daily',
        ]);

        // Cyclic 1 -> 2 -> 1 for Company A
        $this->assertSame('JOB-001', $labSvc->previewNext($ctxA));
        $this->assertSame('JOB-001', $labSvc->claimNext($ctxA));
        $this->assertSame('JOB-002', $labSvc->claimNext($ctxA));
        $this->assertSame('JOB-001', $labSvc->claimNext($ctxA));

        // Independent Daily reset for Company B
        $day1 = Carbon::parse('2026-10-03 09:00:00');
        $day2 = Carbon::parse('2026-10-04 09:00:00');
        $this->assertSame('TRAY-01', $labSvc->claimNext($ctxB, $day1));
        $this->assertSame('TRAY-02', $labSvc->claimNext($ctxB, $day1));
        $this->assertSame('TRAY-01', $labSvc->claimNext($ctxB, $day2));
    }

    public function test_combined_and_bulk_shipping_labels_use_configured_hub_rules_and_enforce_company_scope(): void
    {
        $ctxA = $this->resolver->resolve(1, $this->company->id, $this->branch->id, $this->year->id);
        $ctxB = $this->resolver->resolve(2, $this->other->id, $this->otherBranch->id, $this->otherYear->id);

        app(WarrantySettingsService::class)->saveForCompany($ctxA, [
            'shipping_labels_enabled' => true,
            'default_shipping_format' => 'a5_dual',
            'shipping_logistics_hubs_json' => [
                ['pattern' => '560', 'city_label' => 'Bengaluru', 'hub_code' => 'BLR'],
            ],
        ]);

        $prod = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Widget A', 'code' => 'W-A']);
        $sale1 = Sale::forceCreate([
            'company_id' => $this->company->id, 'reference_no' => 'INV-1001', 'customer_id' => 11,
            'warehouse_id' => 1, 'biller_id' => 1, 'user_id' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100, 'grand_total' => 100,
            'sale_status' => 1, 'payment_status' => 1, 'shipping_city' => 'Bengaluru', 'shipping_zip' => '560001',
        ]);
        $sale2 = Sale::forceCreate([
            'company_id' => $this->company->id, 'reference_no' => 'INV-1002', 'customer_id' => 11,
            'warehouse_id' => 1, 'biller_id' => 1, 'user_id' => 1, 'item' => 1, 'total_qty' => 2,
            'total_discount' => 0, 'total_tax' => 0, 'total_price' => 200, 'grand_total' => 200,
            'sale_status' => 1, 'payment_status' => 1, 'shipping_city' => 'Bengaluru', 'shipping_zip' => '560001',
        ]);
        Product_Sale::create(['sale_id' => $sale1->id, 'product_id' => $prod->id, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 100, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => 100]);
        Product_Sale::create(['sale_id' => $sale2->id, 'product_id' => $prod->id, 'qty' => 2, 'sale_unit_id' => 1, 'net_unit_price' => 100, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => 200]);

        $this->actingAs(User::findOrFail(1));
        $req = Request::create('/packing-slips/combined', 'GET', ['sale_ids' => $sale1->id . ',' . $sale2->id]);
        $req->attributes->set(CompanyContext::class, $ctxA);

        $controller = app(PackingSlipController::class);
        $view = $controller->combined($req);
        $data = $view->getData();

        $this->assertTrue($data['isMultiOrder']);
        $this->assertCount(1, $data['slipGroups']);
        $this->assertSame('BLR', $data['slipGroups'][0]['hub']['hub_code']);
        $this->assertSame('BLR', $data['slipGroups'][0]['dest_hub']['hub_code']);
        $this->assertArrayHasKey('origin_hub', $data['slipGroups'][0]);
        $this->assertSame(300.0, (float) $data['slipGroups'][0]['combined_amount']);
        $this->assertSame('a5_dual', $data['defaultFormat']);

        // Separated settings controllers isolate Warranty, Lab Receipt, and Shipping Labels
        $settingsSvc = app(WarrantySettingsService::class);
        $settingsSvc->saveForCompany($ctxA, [
            'warranty_enabled' => true,
            'lab_no_enabled' => true,
            'lab_no_print_on_create' => true,
            'shipping_labels_enabled' => true,
        ]);

        $labReq = Request::create('/settings/lab-receipt', 'POST', [
            'lab_no_enabled' => '1',
            'lab_no_auto_on_create' => '1',
            'lab_no_print_on_create' => '1',
            'lab_no_auto_on_print' => '1',
            'lab_no_label' => 'Tray #',
            'lab_no_prefix' => 'T-',
            'lab_no_next' => 5,
            'lab_no_padding' => 3,
            'lab_no_reset_mode' => 'continuous',
            'lab_no_position' => 'top-right',
            'lab_no_font_size' => 18,
            'lab_no_color' => '#000000',
        ]);
        $labReq->setUserResolver(fn () => User::findOrFail(1));
        $labReq->attributes->set(CompanyContext::class, $ctxA);
        $labCtrl = app(\App\Http\Controllers\Fulfillment\FulfillmentSettingsController::class);
        $labCtrl->updateLabReceipt($labReq);

        $fresh = $settingsSvc->forCompany($ctxA);
        $this->assertTrue((bool) $fresh->warranty_enabled);
        $this->assertTrue((bool) $fresh->shipping_labels_enabled);
        $this->assertTrue((bool) $fresh->lab_no_print_on_create);
        $this->assertSame('Tray #', $fresh->lab_no_label);

        $shipReq = Request::create('/settings/shipping-labels', 'POST', [
            'shipping_labels_enabled' => '1',
            'default_shipping_format' => 'thermal_100mm',
            'shipping_hubs' => [['pattern' => '560', 'city_label' => 'BENGALURU', 'hub_code' => 'BLR']],
        ]);
        $shipReq->setUserResolver(fn () => User::findOrFail(1));
        $shipReq->attributes->set(CompanyContext::class, $ctxA);
        $labCtrl->updateShippingLabels($shipReq);

        $fresh2 = $settingsSvc->forCompany($ctxA);
        $this->assertTrue((bool) $fresh2->warranty_enabled);
        $this->assertTrue((bool) $fresh2->lab_no_enabled);
        $this->assertSame('thermal_100mm', $fresh2->default_shipping_format);

        $bulkReq = Request::create('/packing-slips/bulk', 'GET', ['sale_ids' => [$sale1->id, $sale2->id], 'format' => 'a5_full']);
        $bulkReq->attributes->set(CompanyContext::class, $ctxA);
        $bulkView = $controller->bulk($bulkReq);
        $bulkData = $bulkView->getData();
        $this->assertCount(2, $bulkData['slipGroups']);
        $this->assertSame('a5_full', $bulkData['defaultFormat']);

        // Shipping label renders all 7 paper formats, toggles, zoom controls, FROM/TO/BOX QR, and zero hardcoded LenzBreeze text
        $labelHtml = $bulkView->render();
        foreach (['btn-paper-a5-dual', 'btn-paper-a5-full', 'btn-paper-a5', 'btn-paper-a6', 'btn-paper-a4-quad', 'btn-paper-a4', 'btn-paper-a4-combo'] as $btnId) {
            $this->assertStringContainsString($btnId, $labelHtml);
        }
        foreach (['toggle-package-table', 'toggle-item-visibility', 'toggle-price-visibility', 'toggle-payment-status', 'toggle-page-1', 'toggle-page-2', 'btn-zoom-100', 'btn-zoom-115', 'btn-zoom-130'] as $ctrlId) {
            $this->assertStringContainsString($ctrlId, $labelHtml);
        }
        $this->assertStringContainsString('FROM', $labelHtml);
        $this->assertStringContainsString('TO', $labelHtml);
        $this->assertStringContainsString('BOX QR', $labelHtml);
        $this->assertStringContainsString('<svg', $labelHtml);
        $this->assertStringNotContainsString('LenzBreeze', $labelHtml);

        // Lab receipt supports blank label (bare number) and compact 320px sticker format
        $labBlankReq = Request::create('/settings/lab-receipt', 'POST', [
            'lab_no_enabled' => '1',
            'lab_no_auto_on_create' => '1',
            'lab_no_auto_on_print' => '1',
            'lab_no_label' => '',
            'lab_no_prefix' => '',
            'lab_no_next' => 71,
            'lab_no_padding' => 0,
            'lab_no_reset_mode' => 'continuous',
            'lab_no_position' => 'top-right',
            'lab_no_font_size' => 18,
            'lab_no_color' => '#000000',
        ]);
        $labBlankReq->setUserResolver(fn () => User::findOrFail(1));
        $labBlankReq->attributes->set(CompanyContext::class, $ctxA);
        $labCtrl->updateLabReceipt($labBlankReq);
        $this->assertSame('', $settingsSvc->forCompany($ctxA)->lab_no_label);

        $sale1->lab_no = '71';
        $sale1->save();
        $labPrintReq = Request::create('/sales/lab_receipt/' . $sale1->id, 'GET');
        $labPrintReq->attributes->set(CompanyContext::class, $ctxA);
        $labPrintReq->setUserResolver(fn () => User::findOrFail(1));
        $labHtml = app(\App\Http\Controllers\SaleController::class)->genLabReceipt($labPrintReq, $sale1->id)->render();
        $this->assertStringContainsString('width: 320px !important;', $labHtml);
        $this->assertStringContainsString('Ord No. INV-1001', $labHtml);
        $this->assertStringContainsString('>71<', $labHtml);
        $this->assertStringNotContainsString('JOB / LAB NO. SLIP', $labHtml);

        // Company B cannot view Company A's sale label
        $crossReq = Request::create('/packing-slips/sale/' . $sale1->id, 'GET');
        $crossReq->attributes->set(CompanyContext::class, $ctxB);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $controller->bySale($crossReq, $sale1->id);
    }

    public function test_bulk_print_and_lab_numbering_addons_work_with_order_preservation_and_company_gating(): void
    {
        if (!Schema::hasTable('print_profiles')) {
            Schema::create('print_profiles', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id');
                $table->string('document_type')->nullable();
                $table->string('format')->default('a4');
                $table->integer('paper_width')->default(210);
                $table->integer('height_lines')->default(68);
                $table->text('settings_json')->nullable();
                $table->text('copies_json')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('units')) {
            Schema::create('units', function (Blueprint $table) {
                $table->increments('id');
                $table->string('unit_code')->default('Pc');
                $table->string('unit_name')->default('Piece');
            });
            DB::table('units')->insert(['id' => 1, 'unit_code' => 'Pc', 'unit_name' => 'Piece']);
        }
        if (!Schema::hasTable('party_tax_profiles')) {
            Schema::create('party_tax_profiles', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id');
                $table->string('party_type');
                $table->unsignedBigInteger('party_id');
                $table->string('state_code')->nullable();
                $table->string('gstin')->nullable();
            });
        }

        if (!Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table) {
                $table->increments('id');
                $table->string('code')->default('INR');
                $table->string('name')->default('Indian Rupee');
            });
            DB::table('currencies')->insert(['id' => 1, 'code' => 'INR', 'name' => 'Indian Rupee']);
        }
        if (!Schema::hasTable('tax_registrations')) {
            Schema::create('tax_registrations', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id');
                $table->string('gstin')->nullable();
                $table->string('trade_name')->nullable();
            });
        }
        if (!Schema::hasTable('product_batches')) {
            Schema::create('product_batches', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('product_id');
                $table->string('batch_no')->nullable();
            });
        }
        Schema::table('companies', function (Blueprint $table) {
            foreach (['trade_name', 'state_code', 'address', 'city', 'postal_code', 'phone', 'email', 'website', 'pan', 'logo', 'settings_json'] as $col) {
                if (!Schema::hasColumn('companies', $col)) {
                    $table->text($col)->nullable();
                }
            }
            if (!Schema::hasColumn('companies', 'base_currency_id')) {
                $table->unsignedInteger('base_currency_id')->default(1);
            }
        });
        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'company_name')) $table->string('company_name')->nullable();
            if (!Schema::hasColumn('customers', 'email')) $table->string('email')->nullable();
        });
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'hsn_code')) $table->string('hsn_code')->nullable();
        });

        (require database_path('migrations/2026_11_27_000006_add_bulk_print_enabled_to_company_warranty_settings.php'))->up();
        app(SchemaCache::class)->flush();

        $ctxA = $this->resolver->resolve(1, $this->company->id, $this->branch->id, $this->year->id);
        $settingsSvc = app(WarrantySettingsService::class);
        $settingsSvc->saveForCompany($ctxA, [
            'lab_no_enabled' => true,
            'lab_no_prefix' => 'T-',
            'lab_no_next' => 10,
            'lab_no_padding' => 2,
            'shipping_labels_enabled' => true,
            'bulk_print_enabled' => false,
        ]);

        $prod = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Addon Lens', 'code' => 'LNS-1']);
        $sale1 = Sale::forceCreate([
            'company_id' => $this->company->id, 'reference_no' => 'MJ-101', 'customer_id' => 11,
            'warehouse_id' => 1, 'biller_id' => 1, 'user_id' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100, 'grand_total' => 100,
            'sale_status' => 1, 'payment_status' => 2,
        ]);
        $sale2 = Sale::forceCreate([
            'company_id' => $this->company->id, 'reference_no' => 'MJ-102', 'customer_id' => 11,
            'warehouse_id' => 1, 'biller_id' => 1, 'user_id' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 0, 'total_price' => 200, 'grand_total' => 200,
            'sale_status' => 1, 'payment_status' => 2,
        ]);
        Product_Sale::forceCreate(['company_id' => $this->company->id, 'sale_id' => $sale1->id, 'product_id' => $prod->id, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 100, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => 100]);
        Product_Sale::forceCreate(['company_id' => $this->company->id, 'sale_id' => $sale2->id, 'product_id' => $prod->id, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 200, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => 200]);

        $this->actingAs(User::findOrFail(1));
        $saleCtrl = app(\App\Http\Controllers\SaleController::class);

        // When bulk_print_enabled is OFF, bulk print endpoints reject access (addon gating)
        $blockedReq = Request::create('/sales/bulk-invoices', 'GET', ['sale_ids' => $sale2->id . ',' . $sale1->id]);
        $blockedReq->attributes->set(CompanyContext::class, $ctxA);
        $blockedReq->setUserResolver(fn () => User::findOrFail(1));
        try {
            $saleCtrl->bulkInvoices($blockedReq);
            $this->fail('Expected 403 when bulk_print_enabled is false.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Turn ON Bulk Print addon and test both Bulk Invoices and Bulk Lab Receipts preserving selection order
        $settingsSvc->saveForCompany($ctxA, ['bulk_print_enabled' => true]);
        $this->assertTrue($settingsSvc->isBulkPrintEnabled($ctxA));

        $invReq = Request::create('/sales/bulk-invoices', 'GET', ['sale_ids' => $sale2->id . ',' . $sale1->id]);
        $invReq->attributes->set(CompanyContext::class, $ctxA);
        $invReq->setUserResolver(fn () => User::findOrFail(1));
        $invHtml = $saleCtrl->bulkInvoices($invReq)->render();
        $this->assertStringContainsString('MJ-102', $invHtml);
        $this->assertStringContainsString('MJ-101', $invHtml);
        $this->assertLessThan(strpos($invHtml, 'MJ-101'), strpos($invHtml, 'MJ-102'), 'Selection order must be preserved.');

        $labReq = Request::create('/sales/bulk-lab-receipts', 'GET', ['sale_ids' => $sale2->id . ',' . $sale1->id]);
        $labReq->attributes->set(CompanyContext::class, $ctxA);
        $labReq->setUserResolver(fn () => User::findOrFail(1));
        $labHtml = $saleCtrl->bulkLabReceipts($labReq)->render();
        $this->assertStringContainsString('T-10', $labHtml);
        $this->assertStringContainsString('T-11', $labHtml);
        $this->assertStringContainsString('width: 320px !important;', $labHtml);

        // Verify SaleController source escapes Non-GST reference_no safely and exposes Lab/Shipping menu items
        $ctrlSrc = file_get_contents(app_path('Http/Controllers/SaleController.php'));
        $this->assertStringNotContainsString("data-reference_no=\"'.\$nestedData['reference_no']", $ctrlSrc);
        $this->assertStringNotContainsString("return-sale/create?reference_no='.\$nestedData['reference_no']", $ctrlSrc);
        $this->assertStringContainsString('Packing / Shipping Label', $ctrlSrc);
        $this->assertStringContainsString('Address Label', $ctrlSrc);
        $this->assertStringContainsString("route('sale.lab_receipt'", $ctrlSrc);
    }
}

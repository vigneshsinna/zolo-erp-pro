<?php

namespace Tests\Feature;

use App\Http\Controllers\OpticalOrderSheetController;
use App\Models\CommercialOrderItem;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Support\Database\SchemaCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CompanyContextTestCase;

class OpticalOrderSheetTest extends CompanyContextTestCase
{
    private int $opticalCompanyId;
    private int $opticalBranchId;
    private int $opticalFyId;
    private int $otherCompanyId;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('commercial.enabled', true);

        if (!Schema::hasTable('company_industry_settings')) {
            Schema::create('company_industry_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();
                $table->string('profile_key', 60);
                $table->string('subtype', 60)->nullable();
                $table->json('settings_json')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('title');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('units')) {
            Schema::create('units', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('unit_code')->default('pair');
                $table->string('unit_name')->default('Pair');
                $table->unsignedBigInteger('base_unit')->nullable();
                $table->string('operator')->default('*');
                $table->decimal('operation_value', 16, 4)->default(1);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        } elseif (!Schema::hasColumn('units', 'company_id')) {
            Schema::table('units', function (Blueprint $table) {
                $table->unsignedBigInteger('company_id')->nullable();
            });
        }

        if (!Schema::hasTable('taxes')) {
            Schema::create('taxes', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('name');
                $table->decimal('rate', 8, 2)->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('document_sequences')) {
            Schema::create('document_sequences', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('financial_year_id')->nullable();
                $table->string('document_type', 40);
                $table->string('prefix', 40)->default('SO-');
                $table->unsignedBigInteger('next_number')->default(1);
                $table->unsignedTinyInteger('padding')->default(4);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('document_number_reservations')) {
            Schema::create('document_number_reservations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('financial_year_id')->nullable();
                $table->string('document_type', 40);
                $table->string('formatted_number', 100);
                $table->string('status', 20)->default('reserved');
                $table->unsignedBigInteger('sequence_number')->default(1);
                $table->string('document_table', 60)->nullable();
                $table->unsignedBigInteger('document_id')->nullable();
                $table->unsignedBigInteger('reserved_by')->nullable();
                $table->timestamp('reserved_at')->nullable();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('idempotency_keys')) {
            Schema::create('idempotency_keys', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->string('key', 150);
                $table->string('request_hash', 64);
                $table->string('response_type', 40);
                $table->unsignedBigInteger('response_ref');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('sales_orders')) {
            (require database_path('migrations/2026_10_17_000008_create_commercial_order_lifecycle.php'))->up();
        }

        Schema::table('sales_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('sales_orders', 'lab_no')) {
                $table->string('lab_no', 50)->nullable();
            }
        });

        Schema::table('commercial_order_items', function (Blueprint $table) {
            if (!Schema::hasColumn('commercial_order_items', 'optical_spec_json')) {
                $table->json('optical_spec_json')->nullable();
            }
            if (!Schema::hasColumn('commercial_order_items', 'optical_signature')) {
                $table->string('optical_signature', 64)->nullable();
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'is_active')) $table->boolean('is_active')->default(true);
            if (!Schema::hasColumn('customers', 'city')) $table->string('city')->nullable();
            if (!Schema::hasColumn('customers', 'phone_number')) $table->string('phone_number')->nullable();
            if (!Schema::hasColumn('customers', 'customer_group_id')) $table->unsignedBigInteger('customer_group_id')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'brand_id')) $table->unsignedBigInteger('brand_id')->nullable();
            if (!Schema::hasColumn('products', 'unit_id')) $table->unsignedBigInteger('unit_id')->nullable();
            if (!Schema::hasColumn('products', 'sale_unit_id')) $table->unsignedBigInteger('sale_unit_id')->nullable();
            if (!Schema::hasColumn('products', 'price')) $table->decimal('price', 16, 4)->default(0);
            if (!Schema::hasColumn('products', 'tax_id')) $table->unsignedBigInteger('tax_id')->nullable();
            if (!Schema::hasColumn('products', 'is_active')) $table->boolean('is_active')->default(true);
            if (!Schema::hasColumn('products', 'product_usage')) $table->string('product_usage', 24)->default('composite');
        });

        Schema::table('warehouses', function (Blueprint $table) {
            if (!Schema::hasColumn('warehouses', 'is_active')) $table->boolean('is_active')->default(true);
        });

        (require database_path('migrations/2026_11_27_000001_create_company_warranty_settings_table.php'))->up();
        (require database_path('migrations/2026_11_27_000005_add_lab_print_on_create_to_warranty_settings.php'))->up();
        (require database_path('migrations/2026_11_27_000006_add_bulk_print_enabled_to_company_warranty_settings.php'))->up();

        app(SchemaCache::class)->flush();

        $this->opticalCompanyId = $this->company->id;
        $this->opticalBranchId = $this->branch->id;
        $this->opticalFyId = $this->year->id;
        $this->operator = User::findOrFail(1);

        DB::table('company_industry_settings')->updateOrInsert(
            ['company_id' => $this->opticalCompanyId],
            ['profile_key' => 'opticals', 'subtype' => 'optical_lab', 'settings_json' => json_encode([])]
        );

        DB::table('warehouses')->where('id', 1)->update([
            'company_id' => $this->opticalCompanyId,
            'branch_id' => $this->opticalBranchId,
            'is_active' => true,
        ]);

        DB::table('units')->updateOrInsert(['id' => 1], [
            'company_id' => $this->opticalCompanyId, 'unit_code' => 'pair', 'unit_name' => 'Pair', 'operator' => '*', 'operation_value' => 1, 'is_active' => true,
        ]);

        DB::table('brands')->insert([
            'id' => 1, 'company_id' => $this->opticalCompanyId, 'title' => 'OSP', 'is_active' => true,
        ]);

        DB::table('customers')->insert([
            'id' => 11, 'company_id' => $this->opticalCompanyId, 'name' => 'Lensmart', 'city' => 'Peroorkada', 'is_active' => true,
        ]);
        DB::table('customers')->insert([
            'id' => 12, 'company_id' => $this->opticalCompanyId, 'name' => 'Thoppil', 'city' => 'Kollam', 'is_active' => true,
        ]);

        DB::table('products')->insert([
            'id' => 101, 'company_id' => $this->opticalCompanyId, 'name' => 'Progressive Extra Short', 'code' => 'PROG-ES',
            'brand_id' => 1, 'unit_id' => 1, 'sale_unit_id' => 1, 'price' => 450, 'is_active' => true, 'product_usage' => 'composite',
        ]);

        $this->otherCompanyId = $this->other->id;
        DB::table('company_industry_settings')->updateOrInsert(
            ['company_id' => $this->otherCompanyId],
            ['profile_key' => 'textile', 'subtype' => 'trading', 'settings_json' => json_encode([])]
        );
    }

    public function test_non_optical_company_is_blocked_with_403(): void
    {
        $nonOpticalCtx = new CompanyContext($this->otherCompanyId, $this->opticalBranchId, $this->opticalFyId);
        $this->assertFalse(IndustryProfileService::isOptical($nonOpticalCtx));

        $req = Request::create('/commercial/optical/order-sheet', 'GET');
        $req->setUserResolver(fn () => $this->operator);
        $req->attributes->set(CompanyContext::class, $nonOpticalCtx);

        $controller = app(OpticalOrderSheetController::class);

        try {
            $controller->index($req);
            $this->fail('Expected 403 for non-optical company on order sheet index.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        try {
            $controller->products($req);
            $this->fail('Expected 403 for non-optical company on order sheet products.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_creates_sales_orders_with_normalized_rx_specs_axis_and_half_pair_qty(): void
    {
        $ctx = new CompanyContext($this->opticalCompanyId, $this->opticalBranchId, $this->opticalFyId);
        $this->assertTrue(IndustryProfileService::isOptical($ctx));

        // Grant admin/write permissions for test user if using Spatie/CommercialPermission
        DB::table('company_user')->updateOrInsert(
            ['company_id' => $this->opticalCompanyId, 'user_id' => $this->operator->id],
            ['is_default' => true]
        );

        $req = Request::create('/commercial/optical/order-sheet', 'POST', [
            'business_date' => '2026-12-21',
            'warehouse_id' => 1,
            'group_by' => 'order',
            'auto_lab_no' => false,
            'idempotency_key' => 'test-sheet-001',
            'orders' => [
                // Order 1: Single eye LE only -> 0.5P auto quantity
                [
                    'sheet_ord_no' => '01',
                    'customer_id' => 11,
                    'brand_id' => 1,
                    'product_id' => 101,
                    'unit_rate' => 450,
                    'discount' => 15,
                    'src_unc' => '65 thin',
                    'dia' => '65',
                    'customer_order_no' => '6670',
                    'remark' => 'Urgent',
                    'eyes' => [
                        're' => ['sph' => '', 'cyl' => '', 'axis' => '', 'addition' => ''],
                        'le' => ['sph' => '-2.00', 'cyl' => '-2.00', 'axis' => '90', 'addition' => '3.00'],
                    ],
                ],
                // Order 2: Both eyes -> 1.0P (0.5 RE + 0.5 LE)
                [
                    'sheet_ord_no' => '02',
                    'customer_id' => 12,
                    'brand_id' => 1,
                    'product_id' => 101,
                    'unit_rate' => 450,
                    'discount' => 30,
                    'src_unc' => '68 supra',
                    'dia' => '68',
                    'customer_order_no' => 'OB 6055',
                    'remark' => '',
                    'eyes' => [
                        're' => ['sph' => '+3.50', 'cyl' => '+1.00', 'axis' => '180', 'addition' => '2.75'],
                        'le' => ['sph' => '+3.25', 'cyl' => '+0.75', 'axis' => '170', 'addition' => '2.75'],
                    ],
                ],
            ],
        ]);
        $req->setUserResolver(fn () => $this->operator);
        $req->attributes->set(CompanyContext::class, $ctx);

        $response = app(OpticalOrderSheetController::class)->store($req);
        $this->assertSame(201, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame(2, $data['count']);

        $firstOrder = SalesOrder::with('items')->findOrFail($data['orders'][0]['id']);
        $this->assertSame(1, $firstOrder->items->count());
        $firstItem = $firstOrder->items->first();
        $this->assertEquals(0.5, $firstItem->qty);
        $this->assertSame('L', $firstItem->optical_spec_json['lr']);
        $this->assertSame('-2.00', $firstItem->optical_spec_json['sph']);
        $this->assertSame('-2.00', $firstItem->optical_spec_json['cyl']);
        $this->assertSame('90', $firstItem->optical_spec_json['axis']);
        $this->assertSame('+3.00', $firstItem->optical_spec_json['addition']);
        $this->assertSame('65', $firstItem->optical_spec_json['dia']);
        $this->assertSame('6670', $firstOrder->attributes_json['customer_order_no']);

        $secondOrder = SalesOrder::with('items')->findOrFail($data['orders'][1]['id']);
        $this->assertSame(2, $secondOrder->items->count());
        $this->assertEquals(0.5, $secondOrder->items[0]->qty);
        $this->assertEquals(0.5, $secondOrder->items[1]->qty);
        $this->assertSame('180', $secondOrder->items[0]->optical_spec_json['axis']);
        $this->assertSame('170', $secondOrder->items[1]->optical_spec_json['axis']);
        $this->assertEquals(420.0, $secondOrder->attributes_json['net_total']);
    }

    public function test_rejects_missing_axis_when_cyl_is_non_zero(): void
    {
        $ctx = new CompanyContext($this->opticalCompanyId, $this->opticalBranchId, $this->opticalFyId);
        $req = Request::create('/commercial/optical/order-sheet', 'POST', [
            'business_date' => '2026-12-21',
            'warehouse_id' => 1,
            'group_by' => 'order',
            'idempotency_key' => 'test-sheet-no-axis',
            'orders' => [
                [
                    'customer_id' => 11,
                    'product_id' => 101,
                    'eyes' => [
                        're' => ['sph' => '-1.00', 'cyl' => '-0.50', 'axis' => '', 'addition' => ''],
                    ],
                ],
            ],
        ]);
        $req->setUserResolver(fn () => $this->operator);
        $req->attributes->set(CompanyContext::class, $ctx);

        $this->expectException(ValidationException::class);
        app(OpticalOrderSheetController::class)->store($req);
    }

    public function test_group_by_customer_merges_rows_and_products_endpoint_scopes_to_company(): void
    {
        $ctx = new CompanyContext($this->opticalCompanyId, $this->opticalBranchId, $this->opticalFyId);
        DB::table('company_user')->updateOrInsert(
            ['company_id' => $this->opticalCompanyId, 'user_id' => $this->operator->id],
            ['is_default' => true]
        );
        DB::table('products')->insert([
            'id' => 999, 'company_id' => $this->otherCompanyId, 'name' => 'Textile Fabric', 'code' => 'TEX-1',
            'unit_id' => 1, 'sale_unit_id' => 1, 'price' => 100, 'is_active' => true, 'product_usage' => 'composite',
        ]);

        // Products endpoint must only return optical company products
        $prodReq = Request::create('/commercial/optical/order-sheet/products?brand_id=1', 'GET');
        $prodReq->setUserResolver(fn () => $this->operator);
        $prodReq->attributes->set(CompanyContext::class, $ctx);
        $prodResp = app(OpticalOrderSheetController::class)->products($prodReq)->getData(true);
        $this->assertCount(1, $prodResp['items']);
        $this->assertSame(101, $prodResp['items'][0]['id']);

        // Group by customer merges 2 rows for customer 11 into 1 SalesOrder with 2 line items
        $storeReq = Request::create('/commercial/optical/order-sheet', 'POST', [
            'business_date' => '2026-12-21',
            'warehouse_id' => 1,
            'group_by' => 'customer',
            'idempotency_key' => 'test-sheet-grouped-01',
            'orders' => [
                [
                    'sheet_ord_no' => '01',
                    'customer_id' => 11,
                    'brand_id' => 1,
                    'product_id' => 101,
                    'customer_order_no' => 'A1',
                    'fitting_charge' => '10.50',
                    'tinting_cost' => '4.50',
                    'shipping_cost' => '10',
                    'gst_rate' => '12',
                    'eyes' => ['re' => ['sph' => '-1.00']],
                ],
                [
                    'sheet_ord_no' => '02',
                    'customer_id' => 11,
                    'brand_id' => 1,
                    'product_id' => 101,
                    'customer_order_no' => 'A2',
                    'eyes' => ['le' => ['sph' => '+1.25']],
                ],
            ],
        ]);
        $storeReq->setUserResolver(fn () => $this->operator);
        $storeReq->attributes->set(CompanyContext::class, $ctx);

        $resp = app(OpticalOrderSheetController::class)->store($storeReq);
        $this->assertSame(201, $resp->getStatusCode());
        $data = $resp->getData(true);
        $this->assertSame(1, $data['count']);
        $order = SalesOrder::with('items')->findOrFail($data['orders'][0]['id']);
        $this->assertCount(2, $order->items);
        $this->assertSame('30.00', $order->attributes_json['sheet_estimates'][0]['gst_amount']);
        $this->assertSame('505.00', $order->attributes_json['estimated_total']);
        $this->assertSame('505.00', $data['orders'][0]['estimated_total']);
        $this->assertEquals(450, $order->attributes_json['net_total']);
        $this->assertSame('A1, A2', $order->attributes_json['customer_order_no']);
    }

    public function test_optional_product_uses_pending_placeholder_and_pair_checkbox_controls_qty(): void
    {
        $ctx = new CompanyContext($this->opticalCompanyId, $this->opticalBranchId, $this->opticalFyId);
        DB::table('company_user')->updateOrInsert(
            ['company_id' => $this->opticalCompanyId, 'user_id' => $this->operator->id],
            ['is_default' => true]
        );

        $storeReq = Request::create('/commercial/optical/order-sheet', 'POST', [
            'business_date' => '2026-12-21',
            'warehouse_id' => 1,
            'group_by' => 'order',
            'idempotency_key' => 'test-sheet-optional-prod-01',
            'orders' => [
                // No product_id + is_pair=false -> 0.5P Single
                [
                    'sheet_ord_no' => '01',
                    'customer_id' => 11,
                    'brand_id' => 1,
                    'is_pair' => false,
                    'unit_rate' => 400,
                    'eyes' => ['re' => ['sph' => '-1.50']],
                ],
                // No product_id + is_pair=true -> 1.0P Pair
                [
                    'sheet_ord_no' => '02',
                    'customer_id' => 12,
                    'brand_id' => 1,
                    'is_pair' => true,
                    'unit_rate' => 400,
                    'eyes' => ['le' => ['sph' => '-2.00']],
                ],
            ],
        ]);
        $storeReq->setUserResolver(fn () => $this->operator);
        $storeReq->attributes->set(CompanyContext::class, $ctx);

        $resp = app(OpticalOrderSheetController::class)->store($storeReq);
        $this->assertSame(201, $resp->getStatusCode());
        $data = $resp->getData(true);
        $this->assertSame(2, $data['count']);

        $singleOrder = SalesOrder::with('items')->findOrFail($data['orders'][0]['id']);
        $singleItem = $singleOrder->items->first();
        $this->assertEquals(0.5, $singleItem->qty);
        $this->assertTrue((bool) ($singleItem->optical_spec_json['prescription_json']['product_pending'] ?? false));
        $this->assertEquals(200.0, $singleOrder->attributes_json['net_total']);

        $pairOrder = SalesOrder::with('items')->findOrFail($data['orders'][1]['id']);
        $pairItem = $pairOrder->items->first();
        $this->assertEquals(1.0, $pairItem->qty);
        $this->assertEquals(400.0, $pairOrder->attributes_json['net_total']);
    }
}

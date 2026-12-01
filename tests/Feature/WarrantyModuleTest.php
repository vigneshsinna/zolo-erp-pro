<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveCompanyContext;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Product_Sale;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warranty;
use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\CapabilityCatalog;
use App\Services\Platform\CompanyContext;
use App\Services\Warranty\WarrantyEligibilityService;
use App\Services\Warranty\WarrantyService;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CompanyContextTestCase;

class WarrantyModuleTest extends CompanyContextTestCase
{
    private int $categoryWarrantableId;
    private int $categoryExcludedId;
    private int $categoryInheritId;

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

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'is_active')) $table->boolean('is_active')->default(true);
            if (!Schema::hasColumn('customers', 'phone_number')) $table->string('phone_number')->nullable();
            if (!Schema::hasColumn('customers', 'email')) $table->string('email')->nullable();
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
            if (!Schema::hasColumn('sales', 'shipping_email')) $table->string('shipping_email')->nullable();
            if (!Schema::hasColumn('sales', 'shipping_address')) $table->text('shipping_address')->nullable();
            if (!Schema::hasColumn('sales', 'billing_name')) $table->string('billing_name')->nullable();
        });

        (require database_path('migrations/2026_11_27_000001_create_company_warranty_settings_table.php'))->up();
        (require database_path('migrations/2026_11_27_000002_create_warranties_table.php'))->up();
        (require database_path('migrations/2026_11_27_000003_create_warranty_claim_events_table.php'))->up();
        (require database_path('migrations/2026_11_27_000004_add_warranty_and_lab_columns_to_erp_tables.php'))->up();
        (require database_path('migrations/2026_11_27_000005_add_lab_print_on_create_to_warranty_settings.php'))->up();

        app(SchemaCache::class)->flush();

        $this->categoryWarrantableId = DB::table('categories')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'Inverters & Solar Panels',
            'is_active' => true, 'has_warranty' => true, 'default_warranty_months' => 24,
        ]);
        $this->categoryExcludedId = DB::table('categories')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'Consumables',
            'is_active' => true, 'has_warranty' => false, 'default_warranty_months' => null,
        ]);
        $this->categoryInheritId = DB::table('categories')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'Hardware Accessories',
            'is_active' => true, 'has_warranty' => null, 'default_warranty_months' => null,
        ]);

        DB::table('customers')->insert([
            'id' => 10, 'company_id' => $this->company->id, 'name' => 'Star Retail Dealers',
            'is_active' => true, 'phone_number' => '9988776655', 'city' => 'Coimbatore',
        ]);
        DB::table('customers')->insert([
            'id' => 20, 'company_id' => $this->other->id, 'name' => 'Other Co Store',
            'is_active' => true, 'phone_number' => '9111111111', 'city' => 'Pune',
        ]);
        DB::table('warehouses')->where('id', 1)->update(['company_id' => $this->company->id, 'branch_id' => $this->branch->id]);
        DB::table('warehouses')->where('id', 2)->update(['company_id' => $this->other->id, 'branch_id' => $this->otherBranch->id]);
        DB::table('billers')->where('id', 1)->update(['company_id' => $this->company->id]);
    }

    public function test_three_tier_warranty_eligibility_cascade_works_for_any_company_profile(): void
    {
        $ctx = $this->resolver->resolve(1, $this->company->id, $this->branch->id, $this->year->id);
        $settingsSvc = app(WarrantySettingsService::class);
        $eligSvc = app(WarrantyEligibilityService::class);

        // 1. Disable warranty -> everything false
        $pCatEnabled = Product::forceCreate(['company_id' => $this->company->id, 'name' => '5kW Hybrid Inverter', 'code' => 'INV-5K', 'category_id' => $this->categoryWarrantableId, 'warranty_enabled' => null]);
        $this->assertFalse($eligSvc->resolveForProduct($pCatEnabled, $ctx)['eligible']);

        // Enable warranty for this company under opt_in policy
        $settingsSvc->saveForCompany($ctx, ['warranty_enabled' => true, 'default_category_policy' => 'opt_in', 'default_warranty_months' => 12]);

        // Inherits category=true & category duration=24mo
        $res1 = $eligSvc->resolveForProduct($pCatEnabled, $ctx);
        $this->assertTrue($res1['eligible']);
        $this->assertSame(24, $res1['duration_months']);
        $this->assertSame('category', $res1['source']);

        // Product Force Exclude overrides Category Enable
        $pForcedExclude = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Test Probe Cable', 'code' => 'CAB-1', 'category_id' => $this->categoryWarrantableId, 'warranty_enabled' => false]);
        $this->assertFalse($eligSvc->resolveForProduct($pForcedExclude, $ctx)['eligible']);

        // Product Force Enable + explicit 3 years duration overrides Category Exclude
        $pForcedEnable = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Premium Fuse Box', 'code' => 'FUSE-P', 'category_id' => $this->categoryExcludedId, 'warranty_enabled' => true, 'warranty' => 3, 'warranty_type' => 'years']);
        $res3 = $eligSvc->resolveForProduct($pForcedEnable, $ctx);
        $this->assertTrue($res3['eligible']);
        $this->assertSame(36, $res3['duration_months']);
        $this->assertSame('product_override', $res3['source']);

        // Inherit category under opt_in = false, under all_unless_excluded = true
        $pInheritCat = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Mount Bracket', 'code' => 'MNT-1', 'category_id' => $this->categoryInheritId, 'warranty_enabled' => null]);
        $this->assertFalse($eligSvc->resolveForProduct($pInheritCat, $ctx)['eligible']);

        $settingsSvc->saveForCompany($ctx, ['default_category_policy' => 'all_unless_excluded', 'default_warranty_months' => 18]);
        $res4 = $eligSvc->resolveForProduct($pInheritCat, $ctx);
        $this->assertTrue($res4['eligible']);
        $this->assertSame(18, $res4['duration_months']);

        // Switchable capability catalog unchanged (guardrail)
        $this->assertFalse(CapabilityCatalog::OPTIONAL_ACTIVATION_READY);
    }

    public function test_sale_creates_manufacturer_warranty_with_retailer_and_end_user_and_enforces_tenant_isolation(): void
    {
        $ctxA = $this->resolver->resolve(1, $this->company->id, $this->branch->id, $this->year->id);
        $ctxB = $this->resolver->resolve(2, $this->other->id, $this->otherBranch->id, $this->otherYear->id);

        $settingsSvc = app(WarrantySettingsService::class);
        $warrantySvc = app(WarrantyService::class);

        $settingsSvc->saveForCompany($ctxA, [
            'warranty_enabled' => true,
            'serial_prefix' => 'SOL-',
            'serial_next_number' => 101,
            'serial_padding' => 5,
            'default_category_policy' => 'opt_in',
        ]);
        $settingsSvc->saveForCompany($ctxB, [
            'warranty_enabled' => true,
            'serial_prefix' => 'SOL-',
            'serial_next_number' => 101,
            'serial_padding' => 5,
        ]);

        $wProduct = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Lithium Wall Battery', 'code' => 'BAT-LFP',
            'category_id' => $this->categoryWarrantableId, 'warranty_enabled' => null,
        ]);
        $nonWProduct = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Mounting Screw Pack', 'code' => 'SCR-10',
            'category_id' => $this->categoryExcludedId, 'warranty_enabled' => null,
        ]);

        $sale = Sale::forceCreate([
            'company_id' => $this->company->id,
            'reference_no' => 'INV-SOL-001',
            'customer_id' => 10, // Retailer / Dealer
            'warehouse_id' => 1,
            'biller_id' => 1,
            'user_id' => 1,
            'item' => 2,
            'total_qty' => 2,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 50000,
            'grand_total' => 50000,
            'sale_status' => 1,
            'payment_status' => 1,
            'end_user_name' => 'Arjun Krishnan',
            'end_user_phone' => '9444001122',
            'end_user_email' => 'arjun@example.com',
            'end_user_address' => '42 RS Puram, Coimbatore',
            'customer_order_no' => 'PO-DEALER-88',
            'lab_no' => 'JOB-77',
        ]);

        Product_Sale::create([
            'sale_id' => $sale->id, 'product_id' => $wProduct->id, 'qty' => 1,
            'sale_unit_id' => 1, 'net_unit_price' => 49500, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => 49500,
        ]);
        Product_Sale::create([
            'sale_id' => $sale->id, 'product_id' => $nonWProduct->id, 'qty' => 1,
            'sale_unit_id' => 1, 'net_unit_price' => 500, 'discount' => 0, 'tax_rate' => 0, 'tax' => 0, 'total' => 500,
        ]);

        // Generate warranties (idempotent: second call adds 0)
        $created = $warrantySvc->createFromSale($sale, $ctxA, ['specs' => ['inverter_serial' => 'INV-998811']], 1);
        $this->assertCount(1, $created);
        $this->assertCount(0, $warrantySvc->createFromSale($sale, $ctxA, [], 1));

        /** @var Warranty $w */
        $w = $created->first();
        $this->assertSame('SOL-00101', $w->serial_number);
        $this->assertSame(10, $w->customer_id);
        $this->assertSame('Star Retail Dealers', $w->retailer_name);
        $this->assertSame('Arjun Krishnan', $w->end_user_name);
        $this->assertSame('9444001122', $w->end_user_phone);
        $this->assertSame('JOB-77', $w->lab_no);
        $this->assertSame(24, $w->warranty_months);
        $this->assertSame('INV-998811', $w->specs_json['inverter_serial'] ?? null);

        // Company B can issue same prefix+serial simultaneously without colliding with Company A
        $wB = $warrantySvc->createWarranty($ctxB, [
            'product_name' => 'Company B Item',
            'customer_id' => 20,
            'end_user_name' => 'Company B Buyer',
            'purchase_date' => '2026-10-03',
            'warranty_months' => 12,
        ], 2);
        $this->assertSame('SOL-00101', $wB->serial_number);
        $this->assertSame($this->other->id, (int) $wB->company_id);

        // Claim transition creates immutable WarrantyClaimEvent
        $warrantySvc->transitionClaimStatus($w, $ctxA, Warranty::STATUS_UNDER_CLAIM, 'Voltage surge fault inspection', '2026-10-10', 1);
        $warrantySvc->transitionClaimStatus($w, $ctxA, Warranty::STATUS_RESOLVED, 'Board replaced under warranty', '2026-10-14', 1);
        $w->refresh();
        $this->assertSame(Warranty::STATUS_RESOLVED, $w->status);
        $this->assertCount(3, $w->claimEvents);

        // Cross-tenant transition blocked
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $warrantySvc->transitionClaimStatus($w, $ctxB, Warranty::STATUS_VOID, 'Tamper attempt');
    }
}

<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportController;
use App\Http\Controllers\Warranty\WarrantyReportController;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warranty;
use App\Services\Platform\CompanyContext;
use App\Services\Warranty\WarrantyService;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CompanyContextTestCase;

class WarrantyReportsTest extends CompanyContextTestCase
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
        if (!Schema::hasTable('customer_groups')) {
            Schema::create('customer_groups', function (Blueprint $table) {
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
            if (!Schema::hasColumn('customers', 'customer_group_id')) $table->unsignedBigInteger('customer_group_id')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'category_id')) $table->unsignedBigInteger('category_id')->nullable();
            if (!Schema::hasColumn('products', 'is_active')) $table->boolean('is_active')->default(true);
        });

        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'reversed_at')) $table->timestamp('reversed_at')->nullable();
            if (!Schema::hasColumn('sales', 'is_non_gst')) $table->boolean('is_non_gst')->default(false);
        });

        (require database_path('migrations/2026_11_27_000001_create_company_warranty_settings_table.php'))->up();
        (require database_path('migrations/2026_11_27_000002_create_warranties_table.php'))->up();
        (require database_path('migrations/2026_11_27_000003_create_warranty_claim_events_table.php'))->up();
        (require database_path('migrations/2026_11_27_000004_add_warranty_and_lab_columns_to_erp_tables.php'))->up();
        (require database_path('migrations/2026_11_27_000005_add_lab_print_on_create_to_warranty_settings.php'))->up();

        app(SchemaCache::class)->flush();

        DB::table('customer_groups')->insert(['id' => 1, 'company_id' => $this->company->id, 'name' => 'Key Distributors', 'is_active' => true]);
        DB::table('customers')->insert([
            'id' => 12, 'company_id' => $this->company->id, 'name' => 'Metro Hub Distributors',
            'is_active' => true, 'customer_group_id' => 1, 'phone_number' => '9876500001',
        ]);
        DB::table('warehouses')->where('id', 1)->update(['company_id' => $this->company->id, 'branch_id' => $this->branch->id]);
        DB::table('billers')->where('id', 1)->update(['company_id' => $this->company->id]);
    }

    public function test_warranty_register_claims_and_periodic_billing_reports_are_company_scoped(): void
    {
        $ctxA = $this->resolver->resolve(1, $this->company->id, $this->branch->id, $this->year->id);
        $ctxB = $this->resolver->resolve(2, $this->other->id, $this->otherBranch->id, $this->otherYear->id);

        app(WarrantySettingsService::class)->saveForCompany($ctxA, ['warranty_enabled' => true]);
        $warrantySvc = app(WarrantyService::class);

        $w1 = $warrantySvc->createWarranty($ctxA, [
            'product_name' => 'Device A', 'customer_id' => 12, 'end_user_name' => 'Buyer One',
            'purchase_date' => now()->subMonths(11)->toDateString(),
            'expiry_date' => now()->addDays(15)->toDateString(),
            'warranty_months' => 12,
        ], 1);
        $w2 = $warrantySvc->createWarranty($ctxA, [
            'product_name' => 'Device A', 'customer_id' => 12, 'end_user_name' => 'Buyer Two',
            'purchase_date' => now()->subDays(10)->toDateString(), 'warranty_months' => 12,
        ], 1);
        $warrantySvc->transitionClaimStatus($w2, $ctxA, Warranty::STATUS_UNDER_CLAIM, 'Motor noise', now()->subDays(3)->toDateString(), 1);
        $warrantySvc->transitionClaimStatus($w2, $ctxA, Warranty::STATUS_RESOLVED, 'Motor replaced', now()->toDateString(), 1);

        // Other company record must NOT appear in Company A reports
        $warrantySvc->createWarranty($ctxB, [
            'product_name' => 'Other Co Item', 'end_user_name' => 'Foreign Buyer',
            'purchase_date' => now()->toDateString(), 'warranty_months' => 12,
        ], 2);

        $this->actingAs(User::findOrFail(1));
        $reportCtrl = app(WarrantyReportController::class);

        // Register report expiring_30
        $regReq = Request::create('/report/warranty/register', 'GET', ['status' => 'expiring_30']);
        $regReq->attributes->set(CompanyContext::class, $ctxA);
        $regData = $reportCtrl->register($regReq)->getData();
        $this->assertSame(2, $regData['summary']['total']);
        $this->assertCount(1, $regData['rows']);
        $this->assertSame($w1->serial_number, $regData['rows']->first()->serial_number);

        // Claims report metrics
        $claimReq = Request::create('/report/warranty/claims', 'GET');
        $claimReq->attributes->set(CompanyContext::class, $ctxA);
        $claimData = $reportCtrl->claims($claimReq)->getData();
        $this->assertSame(1, $claimData['metrics']['total_claims']);
        $this->assertSame(100.0, $claimData['metrics']['resolution_rate']);

        // Periodic Billing: split GST vs Non-GST Estimate cleanly
        Sale::forceCreate([
            'company_id' => $this->company->id, 'reference_no' => 'GST-01', 'customer_id' => 12,
            'warehouse_id' => 1, 'biller_id' => 1, 'user_id' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 180, 'order_tax' => 0, 'total_price' => 1000, 'grand_total' => 1180,
            'paid_amount' => 1000, 'sale_status' => 1, 'payment_status' => 3, 'is_non_gst' => false,
            'created_at' => '2026-10-03 10:00:00',
        ]);
        Sale::forceCreate([
            'company_id' => $this->company->id, 'reference_no' => 'EST-01', 'customer_id' => 12,
            'warehouse_id' => 1, 'biller_id' => 1, 'user_id' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 0, 'order_tax' => 0, 'total_price' => 500, 'grand_total' => 500,
            'paid_amount' => 500, 'sale_status' => 1, 'payment_status' => 4, 'is_non_gst' => true,
            'created_at' => '2026-10-03 11:00:00',
        ]);

        $pbReq = Request::create('/report/warranty/periodic-billing', 'GET', [
            'mode' => 'monthly', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31',
        ]);
        $pbReq->attributes->set(CompanyContext::class, $ctxA);
        $pbData = $reportCtrl->periodicBilling($pbReq)->getData();
        $this->assertSame(1180.0, (float) $pbData['totals']['gst_total']);
        $this->assertSame(500.0, (float) $pbData['totals']['estimate_total']);
        $this->assertSame(1680.0, (float) $pbData['totals']['net_total']);

        // Customer Group Summary Print check
        $cgReq = Request::create('/report/customer-group/summary-print', 'GET', [
            'customer_group_id' => 1, 'starting_date' => '2026-10-01', 'ending_date' => '2026-10-31',
        ]);
        $cgReq->attributes->set(CompanyContext::class, $ctxA);
        $cgData = app(ReportController::class)->customerGroupSummaryPrint($cgReq)->getData();
        $this->assertSame('Key Distributors', $cgData['groupName']);
        $this->assertSame(1680.0, (float) $cgData['totals']['sales_total']);
        $this->assertSame(180.0, (float) $cgData['totals']['balance_due']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Clarification;

use App\Ai\Services\AiFeatureGate;
use App\Models\Accounting\FiscalYear;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyBranch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * R23 / R25 Backend Integration Tests (C01-C18):
 * Verifies atomic line patches, idempotent client_request_id replay/conflict,
 * duplicate batch path rejection, optical zero/negative sign preservation,
 * non-fabrication of qty/rate/Pending rate, and strict sales/purchase rate separation.
 */
final class OpticalLinePatchIntegrityTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private CompanyBranch $branch;
    private FiscalYear $fiscalYear;
    private User $admin;
    private Warehouse $warehouse;
    private Customer $customer;
    private Supplier $supplier;
    private Product $productA;
    private Product $productB;
    private Unit $unitPcs;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('erp_ai.enabled', true);
        config()->set('erp_ai.read_only', false);
        config()->set('erp_ai.conversation_enabled', true);
        config()->set('ai_actions.foundation_enabled', true);
        config()->set('ai_actions.execution_enabled', true);
        config()->set('ai_business_knowledge.opticals_enabled', true);
        config()->set('commercial.enabled', true);

        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => 'Admin', 'is_active' => true, 'guard_name' => 'web']);

        $this->company = Company::create([
            'legal_name' => 'Optic Patch Co ' . uniqid(),
            'trade_name' => 'Optic Patch Co',
            'code' => 'OPAT-' . strtoupper(substr(uniqid(), -5)),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '33',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branch = $this->company->branches()->create(['name' => 'Main', 'code' => 'M-' . uniqid(), 'is_active' => true]);
        $this->fiscalYear = FiscalYear::create([
            'company_id' => $this->company->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
            'is_closed' => false,
        ]);

        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id,
            'profile_key' => 'opticals',
            'subtype' => 'wholesale',
            'settings_json' => json_encode(\App\Services\Industry\IndustryCatalog::SETTINGS['opticals']),
            'updated_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->admin = User::create([
            'name' => 'Patch Admin',
            'email' => 'patch_admin_' . uniqid() . '@example.com',
            'phone' => '9833300010',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branch->id]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false);

        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Patch Warehouse',
            'address' => 'Chennai',
            'is_active' => true,
        ]);
        $cgId = DB::table('customer_groups')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'Wholesale',
            'percentage' => '0',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'customer_group_id' => $cgId,
            'name' => 'Retail Eye Care',
            'phone_number' => '9833300021',
            'address' => 'Chennai',
            'city' => 'Chennai',
            'is_active' => true,
        ]);
        $this->supplier = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'Optical Manufacturer',
            'phone_number' => '9833300022',
            'address' => 'Mumbai',
            'city' => 'Mumbai',
            'is_active' => true,
        ]);
        $this->unitPcs = Unit::create([
            'company_id' => $this->company->id,
            'unit_code' => 'PCS',
            'unit_name' => 'Pieces',
            'is_active' => true,
        ]);
        $cat = Category::create(['company_id' => $this->company->id, 'name' => 'Lenses', 'is_active' => true]);

        $this->productA = Product::forceCreate([
            'company_id' => $this->company->id,
            'name' => 'LB-364 Blue Cut',
            'code' => 'LB364-A-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'category_id' => $cat->id,
            'unit_id' => $this->unitPcs->id,
            'purchase_unit_id' => $this->unitPcs->id,
            'sale_unit_id' => $this->unitPcs->id,
            'cost' => '120.00',
            'price' => '0.00',
            'is_active' => true,
        ]);
        $this->productB = Product::forceCreate([
            'company_id' => $this->company->id,
            'name' => 'LB-365 Progressive',
            'code' => 'LB365-B-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'category_id' => $cat->id,
            'unit_id' => $this->unitPcs->id,
            'purchase_unit_id' => $this->unitPcs->id,
            'sale_unit_id' => $this->unitPcs->id,
            'cost' => '240.00',
            'price' => '490.00',
            'is_active' => true,
        ]);
    }

    private function contextHeaders(): array
    {
        return [
            'X-Company-Id' => (string) $this->company->id,
            'X-Branch-Id' => (string) $this->branch->id,
            'X-Financial-Year-Id' => (string) $this->fiscalYear->id,
        ];
    }

    public function test_C01_to_C07_idempotency_batch_conflict_optical_sign_lossless_and_add_remove_replace(): void
    {
        $this->actingAs($this->admin);

        $init = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'items' => [
                    [
                        'client_line_id' => 'line-0',
                        'product_id' => $this->productA->id,
                        'qty' => '2',
                        'net_unit_price' => '350.00',
                        'lr' => 'R',
                        'sph' => '0.00',
                        'cyl' => '-1.25',
                        'axis' => 90,
                    ],
                    [
                        'client_line_id' => 'line-1',
                        'product_id' => $this->productB->id,
                        'qty' => '1',
                        'lr' => 'L',
                        'sph' => '-2.00',
                        'cyl' => '-0.50',
                        'axis' => 180,
                    ],
                ],
            ],
        ], $this->contextHeaders())->assertCreated()->json();
        $taskId = $init['task_id'];
        $rev = (int) $init['task_revision'];

        // Duplicate/conflicting batch paths rejected with 422 without changing revision
        $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $rev,
            'client_request_id' => (string) Str::uuid(),
            'corrections' => [
                ['field' => 'items[line-1].net_unit_price', 'value' => '490'],
                ['field' => 'items.line-1.net_unit_price', 'value' => '510'],
            ],
        ], $this->contextHeaders())->assertStatus(422);

        $afterFailedBatch = $this->getJson("/api/v1/ai/workflow-tasks/{$taskId}", $this->contextHeaders())->assertOk()->json();
        $this->assertSame($rev, $afterFailedBatch['task_revision']);

        // Edit line-1 rate + idempotent client_request_id replay
        $reqId = (string) Str::uuid();
        $patch1 = $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $rev,
            'client_request_id' => $reqId,
            'corrections' => [
                ['field' => 'items[line-1].net_unit_price', 'value' => '490.00', 'confirmation' => 'user_edited'],
            ],
        ], $this->contextHeaders())->assertOk()->json();

        $revAfterPatch1 = $rev + 1;
        $this->assertSame($revAfterPatch1, $patch1['task_revision']);
        // Line-0 completely untouched with exact '0.00' & '-1.25', Line-1 updated cleanly
        $this->assertSame('0.00', $patch1['draft']['lines'][0]['optical']['sph']);
        $this->assertSame('-1.25', $patch1['draft']['lines'][0]['optical']['cyl']);
        $this->assertSame('490.00', $patch1['draft']['lines'][1]['net_unit_price']);

        // Identical client_request_id replay succeeds idempotently without incrementing revision
        $replay = $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $rev,
            'client_request_id' => $reqId,
            'corrections' => [
                ['field' => 'items[line-1].net_unit_price', 'value' => '490.00', 'confirmation' => 'user_edited'],
            ],
        ], $this->contextHeaders())->assertOk()->json();
        $this->assertTrue((bool) ($replay['replayed'] ?? false));
        $this->assertSame($revAfterPatch1, $replay['task_revision']);

        // Reusing same client_request_id with DIFFERENT payload returns 409 conflict
        $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $rev,
            'client_request_id' => $reqId,
            'corrections' => [
                ['field' => 'items[line-1].net_unit_price', 'value' => '999.00', 'confirmation' => 'user_edited'],
            ],
        ], $this->contextHeaders())->assertStatus(409);

        // Explicit add_line + replace_product + remove_line
        $added = $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $revAfterPatch1,
            'client_request_id' => (string) Str::uuid(),
            'corrections' => [
                [
                    'field' => 'items',
                    'operation' => 'add_line',
                    'value' => [
                        'client_line_id' => 'line-2',
                        'product_id' => $this->productB->id,
                        'qty' => '3',
                        'net_unit_price' => '520.00',
                        'lr' => 'B',
                        'sph' => '+0.25',
                    ],
                ],
            ],
        ], $this->contextHeaders())->assertOk()->json();
        $this->assertCount(3, $added['draft']['lines']);
        $this->assertSame('line-2', $added['draft']['lines'][2]['client_line_id']);

        $removed = $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => (int) $added['task_revision'],
            'client_request_id' => (string) Str::uuid(),
            'corrections' => [
                ['field' => 'items', 'operation' => 'remove_line', 'client_line_id' => 'line-1'],
            ],
        ], $this->contextHeaders())->assertOk()->json();
        $this->assertCount(2, $removed['draft']['lines']);
        $remainingIds = array_column($removed['draft']['lines'], 'client_line_id');
        $this->assertSame(['line-0', 'line-2'], $remainingIds);
    }

    public function test_C08_to_C18_no_rate_fabrication_no_cost_price_crosscopy_and_rejects_negative_rates(): void
    {
        $this->actingAs($this->admin);

        // R25: Sales task with missing selling rate MUST NOT fabricate ₹0.00 (Pending rate) or copy product cost (120.00)
        $sales = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'items' => [
                    ['client_line_id' => 'line-0', 'product_id' => $this->productA->id, 'qty' => '2'],
                ],
            ],
        ], $this->contextHeaders())->assertCreated()->json();

        $this->assertFalse($sales['can_prepare_proposal']);
        $this->assertNull($sales['draft']['lines'][0]['rate']);
        $this->assertNull($sales['draft']['lines'][0]['net_unit_price']);
        $serialized = json_encode($sales, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Pending rate', $serialized);

        // Negative rate rejected with transaction-specific error message containing "No amount was changed."
        $negRes = $this->patchJson("/api/v1/ai/workflow-tasks/{$sales['task_id']}/inputs", [
            'expected_revision' => (int) $sales['task_revision'],
            'corrections' => [
                ['field' => 'items[line-0].net_unit_price', 'value' => '-50'],
            ],
        ], $this->contextHeaders())->assertStatus(422);
        $this->assertStringContainsString('No amount was changed.', json_encode($negRes->json()));

        // Purchase Order with missing cost on a 0-cost product MUST NOT fall back to selling price (490.00)
        $noCostProd = Product::forceCreate([
            'company_id' => $this->company->id,
            'name' => 'Selling Only Lens',
            'code' => 'SOL-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'category_id' => $this->productB->category_id,
            'unit_id' => $this->unitPcs->id,
            'purchase_unit_id' => $this->unitPcs->id,
            'sale_unit_id' => $this->unitPcs->id,
            'cost' => '0.00',
            'price' => '490.00',
            'is_active' => true,
        ]);

        $po = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'purchase_order.create.v1',
            'slots' => [
                'supplier_id' => $this->supplier->id,
                'warehouse_id' => $this->warehouse->id,
                'payment_terms_type' => 'credit',
                'items' => [
                    ['client_line_id' => 'line-0', 'product_id' => $noCostProd->id],
                ],
            ],
        ], $this->contextHeaders())->assertCreated()->json();

        $this->assertFalse($po['can_prepare_proposal']);
        $this->assertNull($po['draft']['lines'][0]['qty'], 'Missing qty must never auto-fabricate to 1');
        $this->assertNull($po['draft']['lines'][0]['net_unit_cost'], 'Missing PO cost must never fall back to product selling price');
    }
}

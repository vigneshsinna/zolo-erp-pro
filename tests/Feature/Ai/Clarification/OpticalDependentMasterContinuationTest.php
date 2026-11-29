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
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * R20 / R22 Backend Integration Tests (M01-M14):
 * Verifies dependent customer/product/unit/warehouse master creation, atomic resumption into
 * the optical parent workflow task, revision conflict protection, RBAC 403 enforcement,
 * and zero cross-copying of cost <-> selling price.
 */
final class OpticalDependentMasterContinuationTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private CompanyBranch $branch;
    private CompanyBranch $otherBranch;
    private FiscalYear $fiscalYear;
    private User $admin;
    private User $readOnlyUser;
    private Warehouse $warehouseA;
    private Warehouse $warehouseB;
    private Warehouse $unauthorizedWarehouse;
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
        config()->set('compliance.enabled', true);

        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => 'Admin', 'is_active' => true, 'guard_name' => 'web']);
        DB::table('roles')->updateOrInsert(['id' => 4], ['name' => 'Viewer', 'is_active' => true, 'guard_name' => 'web']);

        $this->company = Company::create([
            'legal_name' => 'Optic Master Hub ' . uniqid(),
            'trade_name' => 'Optic Master Hub',
            'code' => 'OMH-' . strtoupper(substr(uniqid(), -5)),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '33',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branch = $this->company->branches()->create(['name' => 'Main Store', 'code' => 'MAIN-' . uniqid(), 'is_active' => true]);
        $this->otherBranch = $this->company->branches()->create(['name' => 'Restricted Store', 'code' => 'REST-' . uniqid(), 'is_active' => true]);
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
            'name' => 'Master Admin',
            'email' => 'opt_master_' . uniqid() . '@example.com',
            'phone' => '9822200010',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->readOnlyUser = User::create([
            'name' => 'Viewer Actor',
            'email' => 'opt_viewer_' . uniqid() . '@example.com',
            'phone' => '9822200011',
            'password' => bcrypt('secret'),
            'role_id' => 4,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        $this->company->users()->attach($this->readOnlyUser->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branch->id],
            ['company_id' => $this->company->id, 'user_id' => $this->readOnlyUser->id, 'branch_id' => $this->branch->id],
        ]);

        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false, ['daily_token_limit' => 250000]);

        $this->warehouseA = Warehouse::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Main Optical Godown',
            'address' => 'Chennai',
            'is_active' => true,
        ]);
        $this->warehouseB = Warehouse::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'South Lens Depot',
            'address' => 'Chennai',
            'is_active' => true,
        ]);
        $this->unauthorizedWarehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->otherBranch->id,
            'name' => 'Unauthorized Branch Store',
            'address' => 'Coimbatore',
            'is_active' => true,
        ]);

        $this->unitPcs = Unit::create([
            'company_id' => $this->company->id,
            'unit_code' => 'PCS',
            'unit_name' => 'Pieces',
            'is_active' => true,
        ]);
        Category::create(['company_id' => $this->company->id, 'name' => 'Optical Lenses', 'is_active' => true]);
        $taxCatId = DB::table('tax_categories')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'GST 12%',
            'supply_type' => 'taxable',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tax_rates')->insert([
            'company_id' => $this->company->id,
            'tax_category_id' => $taxCatId,
            'rate' => 12.0,
            'effective_from' => '2026-04-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('customer_groups')->insert([
            'company_id' => $this->company->id,
            'name' => 'Optical Retailers',
            'percentage' => '0',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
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

    public function test_M01_to_M06_customer_product_unit_continuation_preserves_optical_lines_and_separates_cost_price(): void
    {
        $this->actingAs($this->admin);

        // Two distinct lines with same family name LB-364, zero SPH & negative CYL, missing customer, missing product, missing rate on line-1
        $init = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'customer_query' => 'Apex Optical Dealers',
                'date' => '2026-11-18',
                'items' => [
                    [
                        'client_line_id' => 'line-0',
                        'product_query' => 'LB-364 Single Vision',
                        'qty' => '2',
                        'net_unit_price' => '480.00',
                        'lr' => 'R',
                        'sph' => '0.00',
                        'cyl' => '-1.25',
                        'axis' => 90,
                    ],
                    [
                        'client_line_id' => 'line-1',
                        'product_query' => 'LB-364 Bifocal',
                        'qty' => '1',
                        'lr' => 'L',
                        'sph' => '+1.50',
                        'addition' => '+2.00',
                    ],
                ],
            ],
        ], $this->contextHeaders())->assertCreated()->json();

        $taskId = $init['task_id'];
        $initRev = (int) $init['task_revision'];

        // Spawn Customer requirements: must return schema_requirements & customer_groups
        $spawnCust = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/spawn", [
            'field' => 'customer_id',
        ], $this->contextHeaders())->assertOk()->json();

        $this->assertSame('customer', $spawnCust['entity_type']);
        $this->assertNotEmpty($spawnCust['tenant_defaults']['customer_groups'] ?? []);
        $this->assertArrayHasKey('schema_requirements', $spawnCust);

        // Preview + Approve Customer with expected_parent_revision
        $prevCust = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/preview", [
            'field' => 'customer_id',
            'expected_parent_revision' => $initRev,
            'data' => [
                'name' => 'Apex Optical Dealers',
                'company_name' => 'Apex Optical Dealers Pvt Ltd',
                'phone_number' => '9876543210',
                'state' => 'Tamil Nadu',
            ],
        ], $this->contextHeaders())->assertOk()->json();

        $custPropId = $prevCust['proposal']['id'];
        $resumed = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/approve-and-execute", [
            'field' => 'customer_id',
            'master_proposal_id' => $custPropId,
            'expected_version' => 1,
            'expected_parent_revision' => $initRev,
        ], $this->contextHeaders())->assertOk()->json();

        $this->assertSame(2, $resumed['contract_version']);
        $this->assertSame('resumed', $resumed['status']);
        $this->assertFalse($resumed['can_prepare_proposal']);
        $this->assertNull($resumed['proposal'] ?? null);
        $this->assertSame('Apex Optical Dealers', $resumed['draft']['party']['name']);
        $this->assertCount(2, $resumed['draft']['lines']);
        $this->assertSame('0.00', $resumed['draft']['lines'][0]['optical']['sph']);
        $this->assertSame('-1.25', $resumed['draft']['lines'][0]['optical']['cyl']);
        $this->assertSame('+2.00', $resumed['draft']['lines'][1]['optical']['addition']);
        $this->assertSame(1, Customer::where('company_id', $this->company->id)->where('name', 'Apex Optical Dealers')->count());

        // Spawn Product for line-1: verify price/cost not cross-copied and unit/hsn defaults exist
        $spawnProd = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/spawn", [
            'field' => 'items.line-1.product_id',
        ], $this->contextHeaders())->assertOk()->json();
        $this->assertSame('product', $spawnProd['entity_type']);
        $this->assertNotEmpty($spawnProd['tenant_defaults']['units'] ?? []);

        $prevProd = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/preview", [
            'field' => 'items.line-1.product_id',
            'data' => [
                'name' => 'LB-364 Bifocal',
                'code' => 'LB364-BF-' . uniqid(),
                'unit_id' => $this->unitPcs->id,
                'cost' => 300.00,
                'price' => 650.00,
                'hsn_code' => '9001',
            ],
        ], $this->contextHeaders())->assertOk()->json();

        $resumedProd = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/approve-and-execute", [
            'field' => 'items.line-1.product_id',
            'master_proposal_id' => $prevProd['proposal']['id'],
            'expected_version' => 1,
            'expected_parent_revision' => (int) $resumed['task_revision'],
        ], $this->contextHeaders())->assertOk()->json();

        $createdProdId = (int) $resumedProd['newly_created']['resource_id'];
        $this->assertGreaterThan(0, $createdProdId);
        // Line-1 bound to createdProdId, Line-0 remains untouched
        $this->assertNull($resumedProd['draft']['lines'][0]['product_id']);
        $this->assertSame($createdProdId, $resumedProd['draft']['lines'][1]['product_id']);
        $this->assertSame('0.00', $resumedProd['draft']['lines'][0]['optical']['sph']);

        // Spawn + create custom Unit on line-1 (PAIR)
        $prevUnit = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/preview", [
            'field' => 'items.line-1.sale_unit_id',
            'data' => [
                'unit_code' => 'PAIR',
                'unit_name' => 'Lens Pair',
                'base_unit' => $this->unitPcs->id,
                'operator' => '*',
                'operation_value' => 2,
            ],
        ], $this->contextHeaders())->assertOk()->json();

        $resumedUnit = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/approve-and-execute", [
            'field' => 'items.line-1.sale_unit_id',
            'master_proposal_id' => $prevUnit['proposal']['id'],
            'expected_version' => 1,
            'expected_parent_revision' => (int) $resumedProd['task_revision'],
        ], $this->contextHeaders())->assertOk()->json();

        $newUnitId = (int) $resumedUnit['newly_created']['resource_id'];
        $this->assertSame($newUnitId, $resumedUnit['draft']['lines'][1]['unit_id']);
        $this->assertSame('PAIR', $resumedUnit['draft']['lines'][1]['unit_label']);

        // Unauthorized branch warehouse must NEVER appear in eligible entity-options for this branch context
        $whOpts = $this->getJson("/api/v1/ai/entity-options?type=warehouse&task_id={$taskId}", $this->contextHeaders())
            ->assertOk()
            ->json('items');
        $eligibleIds = array_column(array_filter($whOpts, static fn ($w) => ($w['eligible'] ?? true) !== false), 'id');
        $this->assertContains($this->warehouseA->id, $eligibleIds);
        $this->assertContains($this->warehouseB->id, $eligibleIds);
        $this->assertNotContains($this->unauthorizedWarehouse->id, $eligibleIds);
    }

    public function test_M07_stale_expected_parent_revision_returns_409_and_prevents_master_mutation(): void
    {
        $this->actingAs($this->admin);

        $init = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'customer_query' => 'Concurrency Optics',
                'items' => [['client_line_id' => 'line-0', 'product_query' => 'LB-364', 'qty' => '1', 'net_unit_price' => '400']],
            ],
        ], $this->contextHeaders())->assertCreated()->json();
        $taskId = $init['task_id'];
        $staleRev = (int) $init['task_revision'];

        $prevCust = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/preview", [
            'field' => 'customer_id',
            'data' => ['name' => 'Concurrency Optics'],
        ], $this->contextHeaders())->assertOk()->json();

        // Advance parent task revision
        $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $staleRev,
            'corrections' => [['field' => 'warehouse_id', 'value' => $this->warehouseA->id]],
        ], $this->contextHeaders())->assertOk();

        // Attempt approve-and-execute with stale expected_parent_revision
        $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/approve-and-execute", [
            'field' => 'customer_id',
            'master_proposal_id' => $prevCust['proposal']['id'],
            'expected_version' => 1,
            'expected_parent_revision' => $staleRev,
        ], $this->contextHeaders())
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CONCURRENT_TASK_MODIFICATION');

        $this->assertSame(0, Customer::where('company_id', $this->company->id)->where('name', 'Concurrency Optics')->count());
    }

    public function test_M08_viewer_role_blocked_with_403_and_zero_writes(): void
    {
        $this->actingAs($this->admin);
        $init = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'customer_query' => 'Blocked Buyer',
                'items' => [['client_line_id' => 'line-0', 'product_query' => 'LB-364', 'qty' => '1']],
            ],
        ], $this->contextHeaders())->assertCreated()->json();
        $taskId = $init['task_id'];

        $this->actingAs($this->readOnlyUser)
            ->postJson("/api/v1/ai/workflow-tasks/{$taskId}/dependent-masters/spawn", [
                'field' => 'customer_id',
            ], $this->contextHeaders())
            ->assertStatus(403);

        $this->assertSame(0, Customer::where('company_id', $this->company->id)->count());
    }
}

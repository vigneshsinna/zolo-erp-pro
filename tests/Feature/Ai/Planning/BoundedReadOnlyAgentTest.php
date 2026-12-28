<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\ErpToolResult;
use App\Ai\Planning\AgentBudget;
use App\Ai\Planning\AgentPlan;
use App\Ai\Planning\AgentPlanStep;
use App\Ai\Planning\AiAgentOrchestrator;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 07 acceptance tests covering bounded read-only planning, plan
 * validation, cycle detection, repeated-observation guards, budget exhaustion,
 * mid-plan permission revocation, and verified join limits (A01–A06).
 */
final class BoundedReadOnlyAgentTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->company = Company::create([
            'legal_name' => 'P07 Planner Mills',
            'code' => 'P07-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P07 Admin', 'email' => Str::uuid() . '@p07.test', 'phone' => '9700000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        $unit = Unit::forceCreate([
            'company_id' => $this->company->id, 'unit_code' => 'M' . strtoupper(Str::random(5)), 'unit_name' => 'Meter', 'is_active' => true,
        ]);
        $category = Category::forceCreate(['company_id' => $this->company->id, 'name' => 'P07 Yarn', 'is_active' => true]);
        $warehouse = Warehouse::forceCreate([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'name' => 'P07 WH', 'address' => 'Erode', 'is_active' => true,
        ]);
        $product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P07 Combed Yarn', 'code' => 'SKU-P07-' . strtoupper(Str::random(4)),
            'type' => 'standard', 'barcode_symbology' => 'code128', 'category_id' => $category->id,
            'cost' => 200, 'price' => 260, 'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'sale_unit_id' => $unit->id, 'is_active' => true, 'alert_quantity' => 50, 'qty' => 5,
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.agent_planner_enabled' => true,
            'ai_actions.foundation_enabled' => true,
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
    }

    public function test_a01_low_stock_plus_open_orders_runs_bounded_reads_and_discloses_unjoinable_granularity(): void
    {
        $principal = $this->principal();
        $plan = AiAgentOrchestrator::buildLowStockAndOpenOrdersPlan('inventory-review');
        $result = app(AiAgentOrchestrator::class)->execute($principal, $plan, skillAllowedTools: ['inventory.stock_summary.v1', 'orders.open.v1']);

        $this->assertSame('complete', $result->status);
        $this->assertSame('COMPLETED', $result->stopReason);
        $this->assertSame(2, $result->budget['tool_calls']);
        $this->assertCount(2, $result->facts);
        $this->assertCount(2, $result->progressEvents);
        $this->assertSame('Checking low-stock inventory', $result->progressEvents[0]['label']);
        $this->assertSame('Checking open purchase orders', $result->progressEvents[1]['label']);
        $this->assertTrue(collect($result->limitations)->contains(fn (string $l): bool => str_contains($l, 'order-header level')));
        $this->assertSame(0, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
        Http::assertNothingSent();
    }

    public function test_a02_cyclic_plan_and_unknown_tool_are_rejected_before_dispatch(): void
    {
        $principal = $this->principal();
        $orchestrator = app(AiAgentOrchestrator::class);
        $dispatched = 0;
        $runner = function () use (&$dispatched): ErpToolResult {
            $dispatched++;
            return ErpToolResult::ok('inventory.stock_summary.v1', [], []);
        };

        $cyclic = new AgentPlan('Cyclic', 1, 'inventory-review', 'read', [
            new AgentPlanStep('s1', 'inventory.stock_summary.v1', 'read', [], ['s2']),
            new AgentPlanStep('s2', 'orders.open.v1', 'read', [], ['s1']),
        ], 'stop');
        $cyclicRes = $orchestrator->execute($principal, $cyclic, toolRunner: $runner);
        $this->assertSame('denied', $cyclicRes->status);
        $this->assertSame('INVALID_PLAN', $cyclicRes->stopReason);
        $this->assertSame(0, $dispatched);

        $unknown = new AgentPlan('Unknown tool', 1, 'inventory-review', 'read', [
            new AgentPlanStep('s1', 'database.raw_sql.v9', 'read'),
        ], 'stop');
        $unknownRes = $orchestrator->execute($principal, $unknown, toolRunner: $runner);
        $this->assertSame('denied', $unknownRes->status);
        $this->assertSame('INVALID_PLAN', $unknownRes->stopReason);
        $this->assertSame(0, $dispatched);

        $writeOp = new AgentPlan('Write blocked', 1, 'inventory-review', 'prepare', [
            new AgentPlanStep('s1', 'purchase_order.create.v1', 'prepare'),
        ], 'stop');
        $writeRes = $orchestrator->execute($principal, $writeOp, toolRunner: $runner);
        $this->assertSame('denied', $writeRes->status);
        $this->assertSame(0, $dispatched);
    }

    public function test_invalid_second_step_and_widened_skill_are_rejected_before_dispatch(): void
    {
        $runner = app(AiAgentOrchestrator::class);
        foreach ([
            new AgentPlanStep('orders', 'orders.open.v1', 'read', ['type' => 'invalid']),
            new AgentPlanStep('sales', 'sales.summary.v1'),
        ] as $step) {
            $plan = new AgentPlan('Validate all steps', 1, 'inventory-review', 'read', [
                new AgentPlanStep('stock', 'inventory.stock_summary.v1'), $step,
            ], 'stop');
            $result = $runner->execute($this->principal(), $plan, skillAllowedTools: ['inventory.stock_summary.v1', $step->toolKey]);
            $this->assertSame('INVALID_PLAN', $result->stopReason);
            $this->assertSame(0, $result->budget['tool_calls']);
        }
    }

    public function test_failed_prerequisite_never_dispatches_dependent_step(): void
    {
        $result = app(AiAgentOrchestrator::class)->execute($this->principal(),
            AiAgentOrchestrator::buildLowStockAndOpenOrdersPlan(),
            toolRunner: fn ($step) => ErpToolResult::error($step->toolKey, 'Unavailable', 'TEST_ERROR'));
        $this->assertSame('DEPENDENCY_FAILED', $result->stopReason);
        $this->assertSame('tool_error', $result->answerStatus);
        $this->assertCount(1, $result->trace);
    }

    public function test_a03_repeated_unchanged_observation_stops_immediately_with_bounded_calls(): void
    {
        $principal = $this->principal();
        $plan = new AgentPlan('Duplicate obs', 1, 'inventory-review', 'read', [
            new AgentPlanStep('s1', 'inventory.stock_summary.v1', 'read', ['below_reorder_only' => true]),
            new AgentPlanStep('s2', 'inventory.stock_summary.v1', 'read', ['below_reorder_only' => true], ['s1']),
            new AgentPlanStep('s3', 'inventory.stock_summary.v1', 'read', ['below_reorder_only' => true], ['s2']),
        ], 'stop');

        $calls = 0;
        $stockPayload = [
            'currency' => 'INR',
            'total_products_checked' => 0,
            'total_stock_qty' => '0.00',
            'total_stock_value' => '0.00',
            'below_reorder_count' => 0,
            'items' => [],
        ];
        $res = app(AiAgentOrchestrator::class)->execute($principal, $plan, toolRunner: function (AgentPlanStep $step) use (&$calls, $stockPayload): ErpToolResult {
            $calls++;
            return ErpToolResult::ok($step->toolKey, ['company_id' => $this->company->id], $stockPayload);
        });

        $this->assertSame('partial', $res->status);
        $this->assertSame('REPEATED_OBSERVATION', $res->stopReason);
        $this->assertSame(2, $calls);
    }

    public function test_a04_budget_exhaustion_stops_and_returns_partial_result(): void
    {
        $principal = $this->principal();
        $plan = AiAgentOrchestrator::buildLowStockAndOpenOrdersPlan('inventory-review');
        $budget = new AgentBudget(maxToolCalls: 1, maxProviderAttempts: 1, maxTokens: 1000, maxWallSeconds: 20);

        $calls = 0;
        $stockPayload = [
            'currency' => 'INR',
            'total_products_checked' => 0,
            'total_stock_qty' => '0.00',
            'total_stock_value' => '0.00',
            'below_reorder_count' => 0,
            'items' => [],
        ];
        $res = app(AiAgentOrchestrator::class)->execute($principal, $plan, $budget, toolRunner: function (AgentPlanStep $step) use (&$calls, $stockPayload): ErpToolResult {
            $calls++;
            return ErpToolResult::ok($step->toolKey, ['company_id' => $this->company->id], $stockPayload);
        });

        $this->assertSame('partial', $res->status);
        $this->assertSame('BUDGET_EXHAUSTED', $res->stopReason);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $res->budget['tool_calls']);
    }

    public function test_a05_permission_revocation_between_steps_stops_and_suppresses_unauthorized_facts(): void
    {
        $principal = $this->principal();
        $plan = AiAgentOrchestrator::buildLowStockAndOpenOrdersPlan('inventory-review');

        // Create a restricted role without purchases-index / sales-index
        $restrictedRole = max(3, (int) DB::table('roles')->max('id') + 1);
        DB::table('roles')->insert(['id' => $restrictedRole, 'name' => 'P07 No Orders', 'guard_name' => 'web', 'is_active' => true]);
        foreach (['ai.use', 'warehouse-stock-report'] as $perm) {
            $permId = DB::table('permissions')->where('name', $perm)->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $perm, 'guard_name' => 'web']);
            DB::table('role_has_permissions')->insert(['role_id' => $restrictedRole, 'permission_id' => $permId]);
        }

        $res = app(AiAgentOrchestrator::class)->execute($principal, $plan, toolRunner: function (AgentPlanStep $step) use ($restrictedRole): ErpToolResult {
            // Revoke order permissions right after step 1 succeeds
            if ($step->stepKey === 'low_stock') {
                DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->admin->id)
                    ->update(['role_id_override' => $restrictedRole]);
            }
            return ErpToolResult::ok($step->toolKey, ['company_id' => $this->company->id], ['items' => []]);
        });

        $this->assertSame('denied', $res->status);
        $this->assertSame('PERMISSION_REVOKED', $res->stopReason);
        $this->assertSame([], $res->facts);
        $this->assertSame([], $res->verifiedFacts);
    }

    public function test_a06_exact_read_inside_compound_analysis_uses_only_planned_tools_and_one_budget(): void
    {
        $principal = $this->principal();
        $plan = new AgentPlan('Compound restricted', 1, 'sales-analysis', 'read', [
            new AgentPlanStep('s1', 'sales.summary.v1', 'read'),
            new AgentPlanStep('s2', 'inventory.stock_summary.v1', 'read'),
        ], 'stop');
        $budget = new AgentBudget(maxToolCalls: 2, maxProviderAttempts: 1, maxTokens: 4000, maxWallSeconds: 20);

        $res = app(AiAgentOrchestrator::class)->execute(
            $principal,
            $plan,
            $budget,
            skillAllowedTools: ['sales.summary.v1'],
        );

        $this->assertSame('denied', $res->status);
        $this->assertSame('INVALID_PLAN', $res->stopReason);
        $this->assertSame(0, $res->budget['tool_calls']);
    }

    private function principal(): AiPrincipal
    {
        return app(AiPrincipalFactory::class)->createForUser($this->admin->id, $this->company->id, $this->branchId, $this->fyId);
    }
}

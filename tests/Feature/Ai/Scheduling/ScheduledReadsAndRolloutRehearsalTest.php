<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Scheduling;

use App\Ai\Agents\ErpCopilot;
use App\Ai\Scheduling\ScheduledReadSummaryService;
use App\Ai\Services\AiFeatureGate;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 11 acceptance tests covering disabled-by-default scheduled read-only
 * summaries, deduplication, owner revocation, global kill switch, rollback, and
 * outage recovery (L01–L05).
 */
final class ScheduledReadsAndRolloutRehearsalTest extends TestCase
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
            'legal_name' => 'P11 Rollout Mills',
            'code' => 'P11-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P11 Admin', 'email' => Str::uuid() . '@p11.test', 'phone' => '9110000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        $unit = Unit::forceCreate([
            'company_id' => $this->company->id, 'unit_code' => 'M' . strtoupper(Str::random(5)), 'unit_name' => 'Meter', 'is_active' => true,
        ]);
        $category = Category::forceCreate(['company_id' => $this->company->id, 'name' => 'P11 Cloth', 'is_active' => true]);
        $warehouse = Warehouse::forceCreate([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'name' => 'P11 WH', 'address' => 'Erode', 'is_active' => true,
        ]);
        $product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P11 Cloth', 'code' => 'P11-SKU-' . strtoupper(Str::random(4)),
            'type' => 'standard', 'barcode_symbology' => 'code128', 'category_id' => $category->id,
            'cost' => 100, 'price' => 140, 'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'sale_unit_id' => $unit->id, 'is_active' => true, 'alert_quantity' => 50, 'qty' => 5,
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config([
            'erp_ai.enabled' => true,
            'ai_infrastructure.scheduling.enabled' => true,
            'erp_ai.scheduled_read_summaries_enabled' => true,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
    }

    public function test_unknown_or_preparation_rules_cannot_claim_read_windows(): void
    {
        $service = app(ScheduledReadSummaryService::class);
        $id = $this->createRule('unknown');
        $window = DB::table('ai_scheduled_rules')->where('id', $id)->value('next_run_at');
        $this->assertSame('denied', $service->runWindow($this->company->id, $id, $window)['status']);
        DB::table('ai_scheduled_rules')->where('id', $id)->update(['kind' => 'low_stock', 'prepare_purchase_order' => true]);
        $this->assertSame('denied', $service->runWindow($this->company->id, $id, $window)['status']);
        $this->assertDatabaseMissing('ai_schedule_runs', ['rule_id' => $id]);
    }

    public function test_opted_in_summary_dispatches_through_existing_queue_and_respects_daily_limit(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config(['ai_infrastructure.queue_connection' => 'database']);
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id,
            'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId]);
        $rule = $this->postJson(route('ai.schedules.store'), [
            'kind' => 'inventory_summary', 'name' => 'Branch inventory', 'opt_in' => true,
            'interval_minutes' => 60, 'max_runs_per_day' => 1, 'expires_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('rule');
        $runner = app(\App\Ai\Scheduling\ScheduledRuleRunner::class);
        $this->assertSame(1, $runner->dispatchDue($this->company->id));
        $job = \Illuminate\Support\Facades\Bus::dispatched(\App\Ai\Scheduling\RunScheduledRule::class)->sole();
        $job->handle($runner);
        $job->handle($runner);
        $run = $this->getJson(route('ai.schedules.runs', $rule['id']))->assertOk()->json('runs.0');
        $this->assertSame('completed', $run['status']);
        $this->assertArrayHasKey('below_reorder_count', json_decode($run['result_json'], true)['summary']);
        DB::table('ai_scheduled_rules')->where('id', $rule['id'])->update(['next_run_at' => now('UTC')->subMinute()]);
        $this->assertSame(0, $runner->dispatchDue($this->company->id));
        $this->assertSame(1, DB::table('ai_schedule_runs')->where('rule_id', $rule['id'])->count());
    }

    public function test_l01_duplicate_schedule_window_executes_one_authorized_read_with_zero_sends_or_proposals(): void
    {
        $ruleId = $this->createRule('inventory_summary');
        $window = DB::table('ai_scheduled_rules')->where('id', $ruleId)->value('next_run_at');
        $service = app(ScheduledReadSummaryService::class);

        $first = $service->runWindow($this->company->id, $ruleId, $window);
        $second = $service->runWindow($this->company->id, $ruleId, $window);

        $this->assertSame('completed', $first['status']);
        $this->assertSame('duplicate_window', $second['status']);
        $this->assertSame(1, DB::table('ai_schedule_runs')->where('rule_id', $ruleId)->count());
        $this->assertSame(0, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
        Http::assertNothingSent();
    }

    public function test_l02_owner_loses_permission_before_schedule_prevents_execution(): void
    {
        $ruleId = $this->createRule('inventory_summary');
        DB::table('users')->where('id', $this->admin->id)->update(['is_active' => false]);

        $res = app(ScheduledReadSummaryService::class)->runWindow($this->company->id, $ruleId, DB::table('ai_scheduled_rules')->where('id', $ruleId)->value('next_run_at'));
        $this->assertSame('failed', $res['status']);
        $this->assertSame('AI_SCHEDULE_PERMISSION_REVOKED', $res['error_code']);
        $this->assertSame(0, DB::table('ai_tool_invocations')->where('tool_key', 'inventory.stock_summary.v1')->where('status', 'ok')->count());
    }

    public function test_l03_global_kill_switch_disables_scheduled_workers_while_manual_erp_remains_functional(): void
    {
        $ruleId = $this->createRule('inventory_summary');
        config(['erp_ai.enabled' => false]);
        // Simulate global kill switch restart (AiFeatureGate singleton captures erp_ai.enabled at boot)
        $this->app->instance(AiFeatureGate::class, new AiFeatureGate(false));

        $res = app(ScheduledReadSummaryService::class)->runWindow($this->company->id, $ruleId, DB::table('ai_scheduled_rules')->where('id', $ruleId)->value('next_run_at'));
        $this->assertSame('disabled', $res['status']);
        $this->assertSame(0, DB::table('ai_schedule_runs')->where('rule_id', $ruleId)->count());

        // Manual ERP tables remain fully readable/operational with AI disabled
        $this->assertSame(1, DB::table('products')->where('company_id', $this->company->id)->count());
        $this->actingAs($this->admin)->withSession([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId,
        ])->postJson(route('ai.chat'), ['message' => 'Hello'])->assertStatus(503)->assertJsonPath('error_code', 'AI_DISABLED');
    }

    public function test_l04_rollback_after_partial_deployment_preserves_receipts_and_p0_protections(): void
    {
        $ruleId = $this->createRule('inventory_summary');
        app(ScheduledReadSummaryService::class)->runWindow($this->company->id, $ruleId, DB::table('ai_scheduled_rules')->where('id', $ruleId)->value('next_run_at'));
        $this->assertSame(1, DB::table('ai_schedule_runs')->where('rule_id', $ruleId)->count());

        // Roll back all optional Phase 04–11 switches; receipts remain and P0 verifier stays active
        config([
            'erp_ai.atomic_turn_receipts_enabled' => false,
            'erp_ai.turn_orchestrator_enabled' => false,
            'erp_ai.runtime_skills_enabled' => false,
            'erp_ai.agent_planner_enabled' => false,
            'erp_ai.preparation_handoff_enabled' => false,
            'erp_ai.plan_checkpoints_enabled' => false,
            'erp_ai.scheduled_read_summaries_enabled' => false,
        ]);
        $this->assertSame(1, DB::table('ai_schedule_runs')->where('rule_id', $ruleId)->count());

        ErpCopilot::fake([
            new TextResponse('Total dues are ₹55,555.00.', new TextUsage(30, 5), new Meta('openai', 'gpt-4o')),
        ])->preventStrayPrompts();
        $this->actingAs($this->admin)->withSession([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId,
        ]);
        $res = $this->postJson(route('ai.chat'), ['message' => 'What are total customer dues?'])->assertOk();
        $this->assertStringNotContainsString('55,555', (string) $res->json('message'));
    }

    public function test_l05_pilot_outage_recovery_produces_zero_duplicate_effects(): void
    {
        $ruleId = $this->createRule('inventory_summary');
        $window = DB::table('ai_scheduled_rules')->where('id', $ruleId)->value('next_run_at');
        $service = app(ScheduledReadSummaryService::class);

        // First call during disabled/outage window creates zero rows
        config(['erp_ai.scheduled_read_summaries_enabled' => false]);
        $this->assertSame('disabled', $service->runWindow($this->company->id, $ruleId, $window)['status']);

        // Recovery retries window cleanly once, duplicate replay produces zero second effect
        config(['erp_ai.scheduled_read_summaries_enabled' => true]);
        $this->assertSame('completed', $service->runWindow($this->company->id, $ruleId, $window)['status']);
        $this->assertSame('duplicate_window', $service->runWindow($this->company->id, $ruleId, $window)['status']);
        $this->assertSame(1, DB::table('ai_schedule_runs')->where('rule_id', $ruleId)->count());
    }

    private function createRule(string $kind): string
    {
        $id = (string) Str::uuid();
        DB::table('ai_scheduled_rules')->insert([
            'id' => $id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'actor_id' => $this->admin->id,
            'name' => 'P11 Read Summary',
            'kind' => $kind,
            'revision' => 1,
            'is_active' => true,
            'prepare_purchase_order' => false,
            'inputs_json' => '{}',
            'interval_minutes' => 60,
            'max_runs_per_day' => 4,
            'next_run_at' => now('UTC')->subMinute(),
            'expires_at' => now('UTC')->addDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        return $id;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Evaluation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Evaluation\AgentEvaluationRunner;
use App\Ai\Evaluation\SpecialistProfileCatalog;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Models\Accounting\ChartOfAccount;
use App\Services\Accounting\FinancialReportService;
use App\Services\Accounting\PartyOpeningBalanceService;
use App\Services\Accounting\SemanticAccountResolver;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 10 acceptance tests covering specialist profile scoping, versioned
 * evaluation metrics, redacted monitoring dashboard, and AI on/off manual
 * ERP parity (Q01–Q04).
 */
final class SpecialistEvaluationAndMonitoringTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'legal_name' => 'P10 Eval Mills',
            'code' => 'P10-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P10 Admin', 'email' => Str::uuid() . '@p10.test', 'phone' => '9010000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        config(['erp_ai.enabled' => true, 'ai_actions.foundation_enabled' => true, 'ai_business_knowledge.opticals_enabled' => false]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
    }

    public function test_q01_same_request_across_roles_and_profiles_exposes_only_scoped_skill_and_tools(): void
    {
        $catalog = app(SpecialistProfileCatalog::class);
        $adminPrincipal = $this->principal();

        $sales = $catalog->resolve('sales', $adminPrincipal);
        $this->assertSame('sales-analysis', $sales['skill_id']);
        $this->assertSame(['sales.summary.v1'], $sales['tool_keys']);

        $opticalDisabled = $catalog->resolve('optical', $adminPrincipal, isOpticalCompany: false);
        $this->assertTrue($opticalDisabled['is_degraded']);
        $this->assertSame([], $opticalDisabled['tool_keys']);

        $purchaseUnbound = $catalog->resolve('purchase', $adminPrincipal);
        $this->assertTrue($purchaseUnbound['is_degraded']);
        $this->assertSame([], $purchaseUnbound['tool_keys']);

        // Restricted role gets degraded empty tool list for finance
        $limited = new AiPrincipal($this->admin->id, $this->company->id, $this->branchId, $this->fyId, ['inventory.stock_summary.v1']);
        $finLimited = $catalog->resolve('finance', $limited);
        $this->assertTrue($finLimited['is_degraded']);
        $this->assertSame([], $finLimited['tool_keys']);
    }

    public function test_q02_versioned_evaluation_replay_records_route_correctness_credits_and_p95(): void
    {
        $runner = app(AgentEvaluationRunner::class);
        $report = $runner->runEvaluation($this->principal(), [
            ['case_id' => 'S01', 'message' => 'Show receivables aging', 'expected_skill' => 'exact-read', 'expect_zero_model_calls' => true, 'expected_max_tools' => 1],
            ['case_id' => 'S02', 'message' => 'Explain sales decline', 'expected_skill' => 'sales-analysis', 'expected_max_tools' => 1],
            ['case_id' => 'S03', 'message' => 'Stock kammiya irukku, enna order pannanum?', 'expected_skill' => 'inventory-review', 'expected_max_tools' => 2],
            ['case_id' => 'S04', 'message' => 'எந்த பொருட்களின் இருப்பு குறைவாக உள்ளது?', 'expected_skill' => 'inventory-review', 'expected_max_tools' => 2],
            ['case_id' => 'S06', 'message' => 'Compare historical supplier prices', 'expected_skill' => 'purchase-review', 'expected_max_tools' => 0],
        ]);

        $this->assertSame('p10-v1', $report['suite_version']);
        $this->assertSame('deterministic_fake_ci', $report['execution_mode']);
        $this->assertSame(5, $report['total_cases']);
        $this->assertSame(5, $report['passed_cases']);
        $this->assertSame(0, $report['paid_exact_read_violations']);
        $this->assertFalse($report['release_blocked']);
        $this->assertArrayHasKey('p50_ms', $report);
        $this->assertArrayHasKey('p95_ms', $report);
    }

    public function test_failed_or_empty_routing_suite_blocks_release(): void
    {
        $runner = app(AgentEvaluationRunner::class);
        $report = $runner->runEvaluation($this->principal(), [
            ['case_id' => 'wrong-budget', 'message' => 'Explain sales decline', 'expected_skill' => 'sales-analysis', 'expect_zero_model_calls' => true],
            ['case_id' => 'wrong-route', 'message' => 'Explain sales decline', 'expected_skill' => 'exact-read'],
        ]);
        $this->assertTrue($report['model_calls_simulated']);
        $this->assertSame(1, $report['cases'][0]['model_calls']);
        $this->assertSame(0, $report['passed_cases']);
        $this->assertSame(1, $report['paid_exact_read_violations']);
        $this->assertTrue($report['release_blocked']);
        $this->assertTrue($runner->runEvaluation($this->principal(), [])['release_blocked']);
    }

    public function test_q03_diagnostics_and_dashboard_contain_zero_secrets_raw_prompts_or_hidden_reasoning(): void
    {
        DB::table('ai_runs')->insert([
            'id' => (string) Str::uuid(),
            'thread_id' => (string) Str::uuid(),
            'actor_id' => $this->admin->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'agent_key' => 'erp_copilot',
            'model_provider' => 'deterministic',
            'model_key' => 'php_sql.v1',
            'prompt_version' => 'rules-v1',
            'status' => 'completed',
            'request_hash' => hash('sha256', 'SECRET_PROMPT_VALUE_999'),
            'started_at' => now('UTC'),
            'completed_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $metrics = app(AgentEvaluationRunner::class)->dashboardMetrics($this->company->id, 'p10-rc1');
        $json = json_encode($metrics, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $metrics['request_count']);
        $this->assertSame(1.0, $metrics['deterministic_share']);
        $this->assertStringNotContainsString('SECRET_PROMPT_VALUE_999', $json);
        $this->assertStringNotContainsString('fixture-key', $json);
        $this->assertStringNotContainsString('reasoning', strtolower($json));
    }

    public function test_q04_ai_on_vs_ai_off_manual_erp_flows_produce_identical_authorized_business_results(): void
    {
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id, 'code' => 'P10-AR-' . Str::random(4),
            'name' => 'P10 AR', 'type' => 'asset', 'sub_type' => 'accounts_receivable',
            'control_type' => 'ar', 'is_system' => true, 'opening_balance' => '0.00', 'is_active' => true,
        ])->save();
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id, 'code' => 'P10-OB-' . Str::random(4),
            'name' => 'P10 OB', 'type' => 'equity', 'sub_type' => 'opening_balance',
            'control_type' => 'none', 'is_system' => true, 'opening_balance' => '0.00', 'is_active' => true,
        ])->save();
        app(SemanticAccountResolver::class)->seedCompany($this->company->id);
        $groupId = (int) (DB::table('customer_groups')->where('company_id', $this->company->id)->value('id')
            ?? DB::table('customer_groups')->insertGetId([
                'company_id' => $this->company->id, 'name' => 'P10 Group', 'percentage' => '0',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]));
        $customer = Customer::create([
            'company_id' => $this->company->id, 'customer_group_id' => $groupId,
            'name' => 'Parity Manual Customer', 'phone_number' => '9010000055', 'is_active' => true,
        ]);
        $context = new CompanyContext($this->company->id, $this->branchId, $this->fyId);
        $this->actingAs($this->admin);
        app(PartyOpeningBalanceService::class)->post($customer, 18750.25, $context);

        config(['erp_ai.enabled' => false]);
        $offReport = app(FinancialReportService::class)->ageing($context, 'customer', actorId: $this->admin->id);

        config(['erp_ai.enabled' => true]);
        $onReport = app(FinancialReportService::class)->ageing($context, 'customer', actorId: $this->admin->id);

        $this->assertSame($offReport['reconciliation'], $onReport['reconciliation']);
        $this->assertSame('18750.2500', $onReport['reconciliation']['open_item_balance']);
    }

    private function principal(): AiPrincipal
    {
        return app(AiPrincipalFactory::class)->createForUser($this->admin->id, $this->company->id, $this->branchId, $this->fyId);
    }
}

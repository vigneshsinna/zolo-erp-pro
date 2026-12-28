<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Orchestration;

use App\Ai\Agents\ErpCopilot;
use App\Ai\Services\AiFeatureGate;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FinancialReportService;
use App\Services\Accounting\PartyOpeningBalanceService;
use App\Services\Accounting\SemanticAccountResolver;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 05 acceptance tests proving exact contract parity between the original
 * coordinator and extracted ChatTurnOrchestrator (O01–O03).
 */
final class ChatTurnOrchestratorParityTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        RateLimiter::clear('ai:rpm:openai');

        $this->company = Company::create([
            'legal_name' => 'P05 Parity Ltd',
            'code' => 'P05-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P05 Admin', 'email' => Str::uuid() . '@p05.test', 'phone' => '9500000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id, 'code' => 'P05-AR-' . Str::random(4),
            'name' => 'P05 AR', 'type' => 'asset', 'sub_type' => 'accounts_receivable',
            'control_type' => 'ar', 'is_system' => true, 'opening_balance' => '0.00', 'is_active' => true,
        ])->save();
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id, 'code' => 'P05-OB-' . Str::random(4),
            'name' => 'P05 OB', 'type' => 'equity', 'sub_type' => 'opening_balance',
            'control_type' => 'none', 'is_system' => true, 'opening_balance' => '0.00', 'is_active' => true,
        ])->save();
        app(SemanticAccountResolver::class)->seedCompany($this->company->id);

        $unit = Unit::forceCreate([
            'company_id' => $this->company->id, 'unit_code' => 'M' . strtoupper(Str::random(5)), 'unit_name' => 'Meter', 'is_active' => true,
        ]);
        $category = Category::forceCreate(['company_id' => $this->company->id, 'name' => 'P05 Fabric', 'is_active' => true]);
        $warehouse = Warehouse::forceCreate([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'name' => 'P05 WH', 'address' => 'Erode', 'is_active' => true,
        ]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P05 Linen', 'code' => 'SKU-P05-' . strtoupper(Str::random(4)),
            'type' => 'standard', 'barcode_symbology' => 'code128', 'category_id' => $category->id,
            'cost' => 100, 'price' => 150, 'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'sale_unit_id' => $unit->id, 'is_active' => true, 'alert_quantity' => 50, 'qty' => 5,
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $this->product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.conversation_enabled' => true,
            'ai_actions.foundation_enabled' => true,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
        $this->actingAs($this->admin)->withSession($this->sessionVars());
    }

    public function test_o01_old_vs_extracted_coordinator_produce_identical_normalized_outputs_and_effects(): void
    {
        $groupId = (int) (DB::table('customer_groups')->where('company_id', $this->company->id)->value('id')
            ?? DB::table('customer_groups')->insertGetId([
                'company_id' => $this->company->id, 'name' => 'P05 Group', 'percentage' => '0',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]));
        $customer = Customer::create([
            'company_id' => $this->company->id, 'customer_group_id' => $groupId,
            'name' => 'Parity Customer Ltd', 'phone_number' => '9500000010', 'is_active' => true,
        ]);
        $context = new CompanyContext($this->company->id, $this->branchId, $this->fyId);
        app(PartyOpeningBalanceService::class)->post($customer, 25000.00, $context);
        $report = app(FinancialReportService::class)->ageing($context, 'customer', actorId: $this->admin->id);

        // (a) Deterministic read parity
        $det = [];
        foreach ([false, true] as $useOrchestrator) {
            config(['erp_ai.turn_orchestrator_enabled' => $useOrchestrator]);
            $res = $this->postJson(route('ai.chat'), ['message' => 'Show low stock'])->assertOk();
            $det[$useOrchestrator ? 'new' : 'old'] = $this->normalize($res->json());
        }
        $this->assertSame($det['old'], $det['new']);

        // (b) Workflow start parity
        $wf = [];
        foreach ([false, true] as $useOrchestrator) {
            config(['erp_ai.turn_orchestrator_enabled' => $useOrchestrator]);
            $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
            $res = $this->postJson(route('ai.chat'), [
                'thread_id' => $thread, 'message' => 'Create a purchase order', 'client_turn_id' => (string) Str::uuid(),
            ])->assertOk();
            $wf[$useOrchestrator ? 'new' : 'old'] = $this->normalize($res->json());
        }
        $this->assertSame(array_keys($wf['old']), array_keys($wf['new']));
        $this->assertSame($wf['old']['answer_status'], $wf['new']['answer_status']);
        $this->assertSame($wf['old']['interaction_type'], $wf['new']['interaction_type']);
        $this->assertSame($wf['old']['message'], $wf['new']['message']);

        // (c) Copilot financial verification parity + zero extra HTTP calls
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->toolCallResponse('c1', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('Total is ₹99,999.00.'))
                ->push($this->toolCallResponse('c2', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('Total is ₹99,999.00.')),
        ]);
        $cop = [];
        foreach ([false, true] as $useOrchestrator) {
            config(['erp_ai.turn_orchestrator_enabled' => $useOrchestrator]);
            $res = $this->postJson(route('ai.chat'), ['message' => 'What is my total customer outstanding balance?'])->assertOk();
            $cop[$useOrchestrator ? 'new' : 'old'] = $this->normalize($res->json());
        }
        $this->assertSame($cop['old'], $cop['new']);
        $this->assertStringNotContainsString('99,999', (string) $cop['new']['message']);
        $this->assertStringContainsString('25,000.00', (string) $cop['new']['message']);
        Http::assertSentCount(4);
    }

    public function test_o02_image_validation_and_optional_client_turn_id_preserve_behavior_across_both_coordinators(): void
    {
        foreach ([false, true] as $useOrchestrator) {
            config(['erp_ai.turn_orchestrator_enabled' => $useOrchestrator]);
            $this->postJson(route('ai.chat'), [
                'message' => 'Inspect this image',
                'image' => 'https://untrusted.example/invoice.png',
            ])->assertUnprocessable()->assertJsonPath('error_code', 'REMOTE_URL_FORBIDDEN');

            $det = $this->postJson(route('ai.chat'), ['message' => 'what is 18% of 500'])->assertOk();
            $det->assertJsonPath('message', 'Result: 90');
        }
    }

    public function test_o03_rollback_flag_retains_p0_protections_and_prevents_dual_dispatch(): void
    {
        config(['erp_ai.turn_orchestrator_enabled' => false]);
        ErpCopilot::fake([
            new TextResponse('Total dues are ₹77,777.00.', new TextUsage(50, 10), new Meta('openai', 'gpt-4o')),
        ])->preventStrayPrompts();

        $res = $this->postJson(route('ai.chat'), ['message' => 'What are total customer dues?'])->assertOk();
        $this->assertStringNotContainsString('77,777', (string) $res->json('message'));
        $this->assertSame(1, DB::table('ai_runs')->where('company_id', $this->company->id)->count());
        $this->assertSame(1, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('request_count'));
    }

    /** @param array<string, mixed> $payload */
    private function normalize(array $payload): array
    {
        unset($payload['run_id'], $payload['thread_id']);
        if (isset($payload['workflow']['task_id'])) {
            unset($payload['workflow']['task_id'], $payload['workflow']['choice_set_id']);
        }
        return $payload;
    }

    private function sessionVars(): array
    {
        return ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
    }

    private function toolCallResponse(string $callId, string $toolName, array $args): array
    {
        return [
            'id' => 'resp_' . $callId,
            'status' => 'completed',
            'model' => 'gpt-4o',
            'output' => [[
                'type' => 'function_call',
                'call_id' => $callId,
                'name' => $toolName,
                'arguments' => json_encode($args, JSON_THROW_ON_ERROR),
                'status' => 'completed',
            ]],
            'usage' => ['input_tokens' => 80, 'output_tokens' => 15],
        ];
    }

    private function textResponse(string $text): array
    {
        return [
            'id' => 'resp_' . Str::random(6),
            'status' => 'completed',
            'model' => 'gpt-4o',
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $text]],
                'status' => 'completed',
            ]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 15],
        ];
    }
}

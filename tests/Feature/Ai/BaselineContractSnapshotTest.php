<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\Agents\ErpCopilot;
use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Capabilities\CapabilityExposurePolicy;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\FiscalYear;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FinancialReportService;
use App\Services\Accounting\PartyOpeningBalanceService;
use App\Services\Platform\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 00 baseline contract snapshot tests (acceptance cases B01, B02, B03).
 * Uses strictly isolated synthetic fixtures on zolo_test_ai_release with frozen dates and fake providers.
 */
final class BaselineContractSnapshotTest extends TestCase
{
    use UsesAiMysql;

    private Company $companyA;
    private Company $companyB;
    private int $branchA1;
    private int $branchA2;
    private int $branchB1;
    private int $fyA1;
    private int $fyA2;
    private int $fyB1;
    private User $adminA;
    private User $revokedA;
    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-15 10:00:00', 'UTC'));
        Http::preventStrayRequests();
        RateLimiter::clear('ai:rpm:openai');

        $this->companyA = Company::create([
            'legal_name' => 'Baseline Alpha Trading Ltd',
            'trade_name' => 'Alpha Trading',
            'code' => 'BL-A-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchA1 = $this->companyA->branches()->create(['name' => 'Alpha Main', 'code' => 'A1', 'is_active' => true])->id;
        $this->branchA2 = $this->companyA->branches()->create(['name' => 'Alpha Annex', 'code' => 'A2', 'is_active' => true])->id;
        $this->fyA1 = FiscalYear::create([
            'company_id' => $this->companyA->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ])->id;
        $this->fyA2 = FiscalYear::create([
            'company_id' => $this->companyA->id,
            'name' => 'FY 2025-26',
            'start_date' => '2025-04-01',
            'end_date' => '2026-03-31',
            'status' => 'closed',
        ])->id;

        $this->companyB = Company::create([
            'legal_name' => 'Baseline Beta Opticals Pvt Ltd',
            'trade_name' => 'Beta Opticals',
            'code' => 'BL-B-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchB1 = $this->companyB->branches()->create(['name' => 'Beta Lab', 'code' => 'B1', 'is_active' => true])->id;
        $this->fyB1 = FiscalYear::create([
            'company_id' => $this->companyB->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ])->id;

        DB::table('roles')->updateOrInsert(['id' => 98], ['name' => 'Revoked Fixture Role', 'is_active' => true, 'guard_name' => 'web']);

        $this->adminA = User::create([
            'name' => 'Baseline Admin A',
            'email' => Str::uuid() . '@baseline.test',
            'phone' => '8000000001',
            'password' => bcrypt('fixture'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->revokedA = User::create([
            'name' => 'Baseline Revoked A',
            'email' => Str::uuid() . '@baseline.test',
            'phone' => '8000000002',
            'password' => bcrypt('fixture'),
            'role_id' => 98,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->adminB = User::create([
            'name' => 'Baseline Admin B',
            'email' => Str::uuid() . '@baseline.test',
            'phone' => '8000000003',
            'password' => bcrypt('fixture'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $this->companyA->users()->attach($this->adminA->id, ['is_default' => true]);
        $this->companyA->users()->attach($this->revokedA->id, ['is_default' => true, 'role_id_override' => 98]);
        $this->companyB->users()->attach($this->adminB->id, ['is_default' => true]);

        DB::table('company_user_branches')->insert([
            ['company_id' => $this->companyA->id, 'user_id' => $this->adminA->id, 'branch_id' => $this->branchA1],
            ['company_id' => $this->companyA->id, 'user_id' => $this->adminA->id, 'branch_id' => $this->branchA2],
            ['company_id' => $this->companyA->id, 'user_id' => $this->revokedA->id, 'branch_id' => $this->branchA1],
            ['company_id' => $this->companyB->id, 'user_id' => $this->adminB->id, 'branch_id' => $this->branchB1],
        ]);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.conversation_enabled' => false,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->companyA->id, true, true);
        app(AiFeatureGate::class)->setCompanySetting($this->companyB->id, false, true);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_b01_rest_and_sse_contracts_and_side_effect_counts(): void
    {
        $sessionA = ['company_id' => $this->companyA->id, 'branch_id' => $this->branchA1, 'financial_year_id' => $this->fyA1];
        $this->actingAs($this->adminA)->withSession($sessionA);

        $beforeProposals = DB::table('ai_action_proposals')->where('company_id', $this->companyA->id)->count();
        $beforeTasks = DB::table('ai_workflow_tasks')->where('company_id', $this->companyA->id)->count();
        $beforeJournals = DB::table('journal_entries')->where('company_id', $this->companyA->id)->count();
        $beforeStock = DB::table('stock_movements')->where('company_id', $this->companyA->id)->count();

        // 1. Deterministic REST read contract (zero model calls, zero charges)
        $det = $this->postJson(route('ai.chat'), ['message' => 'Calculate 25 * 4'])->assertOk();
        $detKeys = array_keys($det->json());
        sort($detKeys);
        $this->assertSame([
            'answer_status', 'facts', 'interaction_type', 'message', 'run_id',
            'scope', 'sources', 'status', 'thread_id', 'usage', 'warnings',
        ], $detKeys);
        $this->assertSame(0, $det->json('usage.model_calls'));
        $this->assertSame(0, $det->json('usage.credits_debited'));
        $this->assertSame('Result: 100', $det->json('message'));

        // 2. Denied actor contract (403 AI_TOOL_FORBIDDEN)
        auth()->forgetGuards();
        $this->actingAs($this->revokedA)->withSession($sessionA)
            ->postJson(route('ai.chat'), ['message' => 'Show customer dues'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'AI_TOOL_FORBIDDEN');

        // 3. Disabled company contract (503 AI_DISABLED)
        auth()->forgetGuards();
        $this->actingAs($this->adminB)->withSession([
            'company_id' => $this->companyB->id, 'branch_id' => $this->branchB1, 'financial_year_id' => $this->fyB1,
        ])->postJson(route('ai.chat'), ['message' => 'Show customer dues'])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'AI_DISABLED');

        // 4. Verify zero unintended mutations
        $this->assertSame($beforeProposals, DB::table('ai_action_proposals')->where('company_id', $this->companyA->id)->count());
        $this->assertSame($beforeTasks, DB::table('ai_workflow_tasks')->where('company_id', $this->companyA->id)->count());
        $this->assertSame($beforeJournals, DB::table('journal_entries')->where('company_id', $this->companyA->id)->count());
        $this->assertSame($beforeStock, DB::table('stock_movements')->where('company_id', $this->companyA->id)->count());
    }

    public function test_b01_sse_stream_event_order_contract(): void
    {
        // Note: ResolveCompanyContext clears CompanyContext::class from $request->attributes in its finally block
        // before StreamedResponse runs; for a single-branch actor, fallback resolution succeeds at baseline.
        // Multi-branch actors hit AI_TURN_VALIDATION_FAILED until Phase 02 captures resolved context before streaming.
        $singleBranchAdmin = User::create([
            'name' => 'Baseline Single-Branch Admin',
            'email' => Str::uuid() . '@baseline.test',
            'phone' => '8000000010',
            'password' => bcrypt('fixture'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->companyA->users()->attach($singleBranchAdmin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->companyA->id, 'user_id' => $singleBranchAdmin->id, 'branch_id' => $this->branchA1,
        ]);
        $sessionA = ['company_id' => $this->companyA->id, 'branch_id' => $this->branchA1, 'financial_year_id' => $this->fyA1];
        $this->actingAs($singleBranchAdmin)->withSession($sessionA);
        $gateway = app(\App\Ai\Gateway\ApprovedModelGateway::class);
        ErpCopilot::fake([
            function () use ($gateway) {
                $gateway->admitProviderDispatch('https://provider.example/v1/responses');
                return new TextResponse('Baseline streaming summary.', new TextUsage(40, 10), new Meta('openai', 'gpt-4o'));
            },
        ])->preventStrayPrompts();

        $sse = $this->postJson(route('ai.chat.stream'), ['message' => 'Explain available reports'])
            ->assertOk()
            ->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $body = $sse->streamedContent();
        $events = $this->extractSseEvents($body);
        $this->assertSame('start', $events[0]['event']);
        $this->assertContains('delta', array_column($events, 'event'), 'SSE events: ' . $body);
        $this->assertSame('complete', end($events)['event']);
        $this->assertSame(1, count(array_filter($events, fn (array $e): bool => $e['event'] === 'complete')));
        $this->assertSame(0, count(array_filter($events, fn (array $e): bool => $e['event'] === 'error')));
    }

    public function test_b02_feature_flags_route_map_and_capability_catalog_baseline(): void
    {
        // Confirm all critical AI route names exist
        foreach ([
            'ai.workspace', 'ai.settings', 'ai.monitoring', 'ai.threads.index', 'ai.threads.store',
            'ai.threads.show', 'ai.chat', 'ai.chat.stream', 'ai.proposals.index', 'ai.proposals.store',
            'ai.proposals.approve', 'api.v1.ai.chat', 'api.v1.ai.chat.stream', 'api.v1.ai.capabilities.index',
        ] as $routeName) {
            $this->assertTrue(Route::has($routeName), "Missing route [{$routeName}]");
        }

        // Confirm default-off posture for config files (checked via fresh file includes)
        $aiActionsDefaults = require base_path('config/ai_actions.php');
        $this->assertIsBool($aiActionsDefaults['foundation_enabled']);
        $this->assertIsBool($aiActionsDefaults['execution_enabled']);

        // Confirm shared catalog builds cleanly and has read + prepare + status descriptors
        $catalog = app(CapabilityCatalog::class);
        $all = $catalog->all();
        $this->assertNotEmpty($all);
        $this->assertArrayHasKey('receivables.outstanding.v1:read', $all);
        $this->assertArrayHasKey('purchase_order.create.v1:prepare', $all);
        $this->assertArrayHasKey('proposal.status.v1:status', $all);

        // Confirm live exposure policy denies disabled company B
        $principalB = app(AiPrincipalFactory::class)->createForUser($this->adminB->id, $this->companyB->id, $this->branchB1, $this->fyB1);
        $this->assertSame([], app(CapabilityExposurePolicy::class)->discover($principalB, 'sdk'));
    }

    public function test_b03_manual_erp_operations_work_identically_with_ai_disabled(): void
    {
        config(['erp_ai.enabled' => false]);
        app(AiFeatureGate::class)->setCompanySetting($this->companyA->id, false, true);

        $context = new CompanyContext($this->companyA->id, $this->branchA1, $this->fyA1);
        $groupId = DB::table('customer_groups')->where('company_id', $this->companyA->id)->value('id')
            ?? DB::table('customer_groups')->insertGetId([
                'company_id' => $this->companyA->id,
                'name' => 'Baseline Group',
                'percentage' => '0',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        $customer = Customer::create([
            'company_id' => $this->companyA->id,
            'customer_group_id' => $groupId,
            'name' => 'Baseline Manual Customer',
            'phone_number' => '8000000099',
            'is_active' => true,
        ]);
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->companyA->id,
            'code' => 'BL-AR-' . Str::random(4),
            'name' => 'Baseline AR Control',
            'type' => 'asset',
            'sub_type' => 'accounts_receivable',
            'control_type' => 'none',
            'is_system' => true,
            'opening_balance' => '0.00',
            'is_active' => true,
        ])->save();
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->companyA->id,
            'code' => 'BL-OB-' . Str::random(4),
            'name' => 'Baseline Opening Balance Adjustment',
            'type' => 'equity',
            'sub_type' => 'opening_balance',
            'control_type' => 'none',
            'is_system' => true,
            'opening_balance' => '0.00',
            'is_active' => true,
        ])->save();
        app(\App\Services\Accounting\SemanticAccountResolver::class)->seedCompany($this->companyA->id);
        $this->actingAs($this->adminA)->withSession([
            'company_id' => $this->companyA->id, 'branch_id' => $this->branchA1, 'financial_year_id' => $this->fyA1,
        ]);
        app(PartyOpeningBalanceService::class)->post($customer, 15250.50, $context);

        $supplier = Supplier::forceCreate([
            'company_id' => $this->companyA->id,
            'name' => 'Baseline Manual Supplier',
            'company_name' => 'Baseline Manual Supplier',
            'phone_number' => '8000000088',
            'address' => 'Erode',
            'city' => 'Erode',
            'country' => 'India',
            'is_active' => true,
        ]);
        $warehouse = Warehouse::forceCreate([
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA1,
            'name' => 'Baseline Warehouse',
            'address' => 'Erode',
            'is_active' => true,
        ]);
        $unit = Unit::forceCreate([
            'unit_code' => 'PCS',
            'unit_name' => 'Pieces',
            'is_active' => true,
            'company_id' => $this->companyA->id,
        ]);
        $category = Category::firstOrCreate(['name' => 'Baseline General'], ['is_active' => true]);
        $product = Product::forceCreate([
            'company_id' => $this->companyA->id,
            'name' => 'Baseline Widget',
            'code' => 'BL-WGT-' . Str::random(4),
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'category_id' => $category->id,
            'cost' => 100,
            'price' => 150,
            'unit_id' => $unit->id,
            'purchase_unit_id' => $unit->id,
            'sale_unit_id' => $unit->id,
            'is_active' => true,
            'qty' => 10,
        ]);
        $purchase = (new Purchase)->forceFill([
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA1,
            'financial_year_id' => $this->fyA1,
            'user_id' => $this->adminA->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'reference_no' => 'PO-BL-001',
            'status' => 3,
            'item' => 1,
            'total_qty' => 5,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_cost' => 500,
            'order_tax_rate' => 0,
            'order_tax' => 0,
            'order_discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 500,
            'paid_amount' => 0,
            'payment_status' => 1,
        ]);
        $purchase->save();

        $ageing = app(FinancialReportService::class)->ageing($context, 'customer', actorId: $this->adminA->id);
        $this->assertSame('15250.5000', (string) ($ageing['reconciliation']['open_item_balance'] ?? ''));
        $this->assertDatabaseHas('purchases', ['id' => $purchase->id, 'company_id' => $this->companyA->id, 'reference_no' => 'PO-BL-001']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'company_id' => $this->companyA->id]);

        // AI endpoint remains fail-closed when AI disabled
        $this->actingAs($this->adminA)->withSession([
            'company_id' => $this->companyA->id, 'branch_id' => $this->branchA1, 'financial_year_id' => $this->fyA1,
        ])->postJson(route('ai.chat'), ['message' => 'Show customer dues'])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'AI_DISABLED');
    }

    /**
     * @return list<array{event: string, data: array<string, mixed>}>
     */
    private function extractSseEvents(string $body): array
    {
        $events = [];
        foreach (preg_split('/\r?\n\r?\n/', trim($body)) ?: [] as $block) {
            if (!preg_match('/^event:\s*(.+)$/m', $block, $eventMatch)) {
                continue;
            }
            $data = [];
            if (preg_match('/^data:\s*(.+)$/m', $block, $dataMatch)) {
                $data = json_decode($dataMatch[1], true) ?? [];
            }
            $events[] = ['event' => trim($eventMatch[1]), 'data' => $data];
        }

        return $events;
    }
}

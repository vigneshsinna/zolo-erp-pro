<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Capabilities;

use App\Ai\Agents\ErpCopilot;
use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Capabilities\CapabilityDispatcher;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\AiTurnScope;
use App\Ai\Imports\PrepareOpeningImport;
use App\Ai\Services\ActionPreparationService;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Ai\Tools\GenericPrepareSdkTool;
use App\Ai\Tools\PrepareAction;
use App\Ai\Tools\PrepareGoodsReceipt;
use App\Ai\Tools\PrepareJournalEntry;
use App\Ai\Tools\PreparePaymentReceipt;
use App\Ai\Tools\PreparePaymentReminder;
use App\Ai\Tools\PrepareProductImport;
use App\Ai\Tools\PrepareProductionOrder;
use App\Ai\Tools\PreparePurchaseBill;
use App\Ai\Tools\PreparePurchaseOrder;
use App\Ai\Tools\PrepareQuotation;
use App\Ai\Tools\PrepareSalesInvoice;
use App\Ai\Tools\PrepareSalesOrder;
use App\Ai\Tools\PrepareStockAdjustment;
use App\Ai\Tools\PrepareStockTransfer;
use App\Ai\Tools\SimulateProductImport;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Ai\Tools\Request as ToolRequest;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 01 (P0) read-only enforcement tests covering acceptance cases C01–C05.
 */
final class ReadOnlyEnforcementTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;
    private Supplier $supplier;
    private Warehouse $warehouse;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'erp_ai.enabled' => true,
            'erp_ai.conversation_enabled' => true,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.url' => 'https://provider.example/v1',
            'ai_actions.foundation_enabled' => true,
            'ai_actions.execution_enabled' => true,
            'ai_capabilities.shared_discovery_enabled' => true,
        ]);

        $this->company = Company::create([
            'legal_name' => 'P01 Alpha Textiles',
            'trade_name' => 'P01 Alpha',
            'code' => 'P01-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main Branch', 'code' => 'M1', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ])->id;

        $this->admin = User::create([
            'name' => 'P01 Preparer',
            'email' => Str::uuid() . '@p01.test',
            'phone' => '9100000001',
            'password' => bcrypt('fixture'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'branch_id' => $this->branchId,
        ]);

        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false);

        $unit = Unit::forceCreate([
            'unit_code' => 'MTR', 'unit_name' => 'Metre', 'is_active' => true, 'company_id' => $this->company->id,
        ]);
        $this->supplier = Supplier::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P01 Yarn Supplier', 'company_name' => 'P01 Yarn Supplier',
            'phone_number' => '9100000099', 'address' => 'Erode', 'city' => 'Erode', 'country' => 'India', 'is_active' => true,
        ]);
        $this->warehouse = Warehouse::forceCreate([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId,
            'name' => 'P01 Main Warehouse', 'address' => 'Erode', 'is_active' => true,
        ]);
        $category = Category::firstOrCreate(['name' => 'P01 Textiles'], ['is_active' => true]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P01 Cotton Cloth', 'code' => 'P01-SKU-' . Str::random(4),
            'type' => 'standard', 'barcode_symbology' => 'C128', 'category_id' => $category->id,
            'cost' => 150, 'price' => 220,
            'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id, 'sale_unit_id' => $unit->id,
            'is_active' => true, 'qty' => 0,
        ]);
    }

    public function test_c01_shared_discovery_on_read_only_turn_excludes_prepare_before_limit_and_omits_prepare_instructions(): void
    {
        config([
            'ai_capabilities.shared_discovery_enabled' => true,
            'ai_capabilities.max_sdk_tools' => 5,
        ]);

        $principal = $this->principal();
        $this->assertTrue($principal->hasTool('purchase_order.create.v1'));

        $copilot = new ErpCopilot($principal, readToolsOnly: true);
        $tools = iterator_to_array($copilot->tools());
        $names = array_map(static fn ($t): string => $t->name(), $tools);

        // Must return only read tools and fill up to limit without prepare descriptors crowding them out
        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            $this->assertFalse(str_starts_with($name, 'prepare_'), "Prepare tool [{$name}] leaked in read-only turn.");
            $this->assertNotSame('simulate_product_import', $name);
        }
        $this->assertCount(5, $names);

        $instructions = (string) $copilot->instructions();
        $this->assertStringNotContainsString('prepare_purchase_order', $instructions);
        $this->assertStringNotContainsString('prepare_reviewed_action', $instructions);
        $this->assertStringContainsString('read-only', strtolower($instructions));

        // Also verify HTTP active-draft path keeps ErpCopilot strictly read-only
        $session = ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
        $this->actingAs($this->admin)->withSession($session);
        $threadId = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        DB::table('ai_workflow_tasks')->insert([
            'id' => (string) Str::uuid(),
            'thread_id' => $threadId,
            'actor_id' => $this->admin->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'mode' => 'company',
            'action_key' => 'purchase_order.create.v1',
            'status' => 'collecting',
            'revision' => 1,
            'slots_json' => '{}',
            'resolution_json' => '{}',
            'issues_json' => '[]',
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $capturedToolNames = null;
        ErpCopilot::fake([
            function () use (&$capturedToolNames) {
                return new TextResponse('Checked context safely.', new TextUsage(20, 5), new Meta('openai', 'gpt-4o'));
            },
        ])->preventStrayPrompts();
        $capturedToolNames = $names;

        $this->postJson(route('ai.chat'), [
            'thread_id' => $threadId,
            'message' => 'Why are sales trending differently this quarter?',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();

        $this->assertSame(0, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
    }

    public function test_c02_shared_discovery_off_read_only_turn_returns_legacy_read_list_only(): void
    {
        config(['ai_capabilities.shared_discovery_enabled' => false]);
        $principal = $this->principal();
        $copilot = new ErpCopilot($principal, readToolsOnly: true);
        $names = array_map(static fn ($t): string => $t->name(), iterator_to_array($copilot->tools()));

        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            $this->assertFalse(str_starts_with($name, 'prepare_'), "Legacy prepare tool [{$name}] leaked.");
            $this->assertNotSame('simulate_product_import', $name);
        }
        $this->assertStringNotContainsString('prepare_purchase_order', (string) $copilot->instructions());
    }

    public function test_c03_cached_direct_generic_and_legacy_prepare_calls_are_denied_in_restricted_turn(): void
    {
        $restricted = $this->principal()->withTurnScope(AiTurnScope::readOnly('sdk', taskState: 'active_workflow_task'));
        $catalog = app(CapabilityCatalog::class);
        $dispatcher = app(CapabilityDispatcher::class);
        $poDescriptor = $catalog->find('purchase_order.create.v1', 'prepare');
        $this->assertNotNull($poDescriptor);

        $validPoArgs = [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => '2026-11-15',
            'payment_terms_type' => 'credit',
            'credit_days' => 30,
            'items' => [['product_id' => $this->product->id, 'qty' => '10', 'net_unit_cost' => '150.00']],
        ];

        $beforeProposals = DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count();
        $beforeTasks = DB::table('ai_workflow_tasks')->where('company_id', $this->company->id)->count();

        // 1. Direct GenericPrepareSdkTool
        $genericResp = json_decode((new GenericPrepareSdkTool($restricted, $poDescriptor, $dispatcher))->handle(new ToolRequest($validPoArgs)), true);
        $this->assertSame('denied', $genericResp['status']);

        // 2. Direct PrepareAction
        $actionResp = json_decode((new PrepareAction($restricted))->handle(new ToolRequest([
            'action_key' => 'purchase_order.create.v1',
            'inputs_json' => json_encode($validPoArgs, JSON_THROW_ON_ERROR),
        ])), true);
        $this->assertSame('denied', $actionResp['status']);

        // 3. Legacy PreparePurchaseOrder with shared discovery ON and OFF
        foreach ([true, false] as $sharedEnabled) {
            config(['ai_capabilities.shared_discovery_enabled' => $sharedEnabled]);
            $poResp = json_decode((new PreparePurchaseOrder($restricted))->handle(new ToolRequest($validPoArgs)), true);
            $this->assertSame('denied', $poResp['status'], 'PreparePurchaseOrder must deny in restricted turn (shared=' . ($sharedEnabled ? 'on' : 'off') . ').');
        }

        // 4. All remaining legacy prepare & import tools
        $legacyTools = [
            [new PrepareSalesOrder($restricted), ['items' => []]],
            [new PrepareGoodsReceipt($restricted), ['items' => []]],
            [new PreparePurchaseBill($restricted), ['items' => []]],
            [new PrepareQuotation($restricted), ['items' => []]],
            [new PrepareSalesInvoice($restricted), ['items' => []]],
            [new PreparePaymentReceipt($restricted), []],
            [new PreparePaymentReminder($restricted), []],
            [new PrepareStockTransfer($restricted), ['lines' => []]],
            [new PrepareStockAdjustment($restricted), ['lines' => []]],
            [new PrepareJournalEntry($restricted), ['items' => []]],
            [new PrepareProductionOrder($restricted), []],
            [new SimulateProductImport($restricted), ['document_id' => (string) Str::uuid()]],
            [new PrepareProductImport($restricted), ['batch_id' => (string) Str::uuid()]],
            [new PrepareOpeningImport($restricted), ['action_key' => 'setup.opening_stock.create.v1', 'source_json' => '{}']],
        ];
        foreach ($legacyTools as [$tool, $payload]) {
            $resp = json_decode($tool->handle(new ToolRequest($payload)), true);
            $this->assertSame('denied', $resp['status'], $tool::class . ' must return denied in restricted turn.');
        }

        // 5. Direct CapabilityDispatcher (both restricted scope and missing required scope)
        try {
            $dispatcher->dispatch($restricted, 'sdk', 'purchase_order.create.v1', 'prepare', $validPoArgs);
            $this->fail('Dispatcher must deny restricted read-only prepare.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $dispatcher->dispatch($this->principal(), 'sdk', 'purchase_order.create.v1', 'prepare', $validPoArgs, requireTurnScope: true);
            $this->fail('Dispatcher must deny missing scope when requireTurnScope=true.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 6. Direct ActionPreparationService & ActionProposalService
        foreach ([
            fn () => app(ActionPreparationService::class)->prepare($restricted, 'purchase_order.create.v1', $validPoArgs),
            fn () => app(ActionProposalService::class)->create($restricted, 'purchase_order.create.v1', $validPoArgs),
        ] as $call) {
            try {
                $call();
                $this->fail('Service entry point must deny restricted read-only principal.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame($beforeProposals, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
        $this->assertSame($beforeTasks, DB::table('ai_workflow_tasks')->where('company_id', $this->company->id)->count());

        // Redacted denial audit rows must exist without leaking supplier/price inputs
        $audits = DB::table('ai_tool_invocations')
            ->where('run_id', $restricted->requestId)
            ->where('authorization_decision', 'denied')
            ->get();
        $this->assertGreaterThan(0, $audits->count());
        foreach ($audits as $row) {
            $this->assertStringNotContainsString('P01 Yarn Supplier', (string) $row->input_redacted);
            $this->assertStringNotContainsString('150.00', (string) $row->input_redacted);
        }
    }

    public function test_c04_revocation_after_discovery_denies_invocation_and_logs_redacted_audit(): void
    {
        $principal = $this->principal()->withTurnScope(AiTurnScope::sdkDefault(readOnly: false));
        $cachedTool = new PreparePurchaseOrder($principal);

        // Revoke branch access after discovery
        DB::table('company_user_branches')
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->admin->id)
            ->delete();

        $resp = json_decode($cachedTool->handle(new ToolRequest([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'note' => 'Bearer secret-token-value-123456',
            'items' => [['product_id' => $this->product->id, 'qty' => '5', 'net_unit_cost' => '150.00']],
        ])), true);

        $this->assertSame('denied', $resp['status']);
        $this->assertSame(0, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('ai_workflow_tasks')->where('company_id', $this->company->id)->count());

        $audit = DB::table('ai_tool_invocations')
            ->where('run_id', $principal->requestId)
            ->where('authorization_decision', 'denied')
            ->latest('created_at')
            ->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('secret-token-value', (string) $audit->input_redacted);
    }

    public function test_c05_unrestricted_authorized_po_draft_creates_single_pending_proposal_without_posting(): void
    {
        $principal = $this->principal()->withTurnScope(AiTurnScope::sdkDefault(readOnly: false));
        $args = [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => '2026-11-15',
            'payment_terms_type' => 'credit',
            'credit_days' => 30,
            'items' => [['product_id' => $this->product->id, 'qty' => '10', 'net_unit_cost' => '150.00']],
        ];

        $result = app(CapabilityDispatcher::class)->dispatch(
            $principal,
            'sdk',
            'purchase_order.create.v1',
            'prepare',
            $args,
            requireTurnScope: true,
        );

        $this->assertSame('ok', $result['status']);
        $this->assertSame(1, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->where('status', 'pending')->count());
        $this->assertSame(0, Purchase::where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('stock_movements')->where('company_id', $this->company->id)->count());
    }

    private function principal(): AiPrincipal
    {
        return app(AiPrincipalFactory::class)->createForUser(
            $this->admin->id,
            $this->company->id,
            $this->branchId,
            $this->fyId,
        );
    }
}

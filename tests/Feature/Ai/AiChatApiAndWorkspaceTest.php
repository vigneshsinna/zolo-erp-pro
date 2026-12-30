<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Services\AiFeatureGate;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\FiscalYear;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Services\Accounting\FinancialReportService;
use App\Services\Accounting\PartyOpeningBalanceService;
use App\Services\Platform\CompanyContext;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Ai\PendingStep;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

class AiChatApiAndWorkspaceTest extends TestCase
{
    use UsesAiMysql;

    protected Company $company;
    protected User $adminUser;
    protected User $unpermittedUser;
    protected int $branchId;
    protected int $fyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::where('status', 'active')->first() ?? Company::create([
            'legal_name' => 'Chat Test Company',
            'trade_name' => 'Chat Company',
            'code' => 'CHAT-' . uniqid(),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);

        $branch = $this->company->branches()->first() ?? $this->company->branches()->create([
            'name' => 'Chat Branch',
            'code' => 'BR-CHAT-' . uniqid(),
            'is_active' => true,
        ]);
        $this->branchId = $branch->id;

        $fy = FiscalYear::where('company_id', $this->company->id)->first() ?? FiscalYear::create([
            'company_id' => $this->company->id,
            'name' => 'FY 2026',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ]);
        $this->fyId = $fy->id;

        $this->adminUser = User::create([
            'name' => 'Chat Admin',
            'email' => 'chat_admin_' . uniqid() . '@example.com',
            'phone' => '7777711111',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $this->unpermittedUser = User::create([
            'name' => 'Chat Viewer',
            'email' => 'chat_viewer_' . uniqid() . '@example.com',
            'phone' => '7777722222',
            'password' => bcrypt('secret'),
            'role_id' => 99,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $this->company->users()->attach($this->adminUser->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'branch_id' => $this->branchId,
        ]);

        $this->company->users()->attach($this->unpermittedUser->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $this->unpermittedUser->id,
            'branch_id' => $this->branchId,
        ]);

        // Enable global AI and company settings
        config(['erp_ai.enabled' => true]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
    }

    public function test_deterministic_gstin_and_arithmetic_never_call_or_bill_model(): void
    {
        config()->set('erp_ai.conversation_enabled', false);
        Http::fake();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());

        $valid = \App\Services\Tax\Gstin::make('33AVMPK0140L1Z');
        $first = $this->postJson(route('ai.chat'), ['message' => 'Validate GSTIN '.$valid])
            ->assertOk()->assertJsonPath('interaction_type', 'deterministic_erp')
            ->assertJsonPath('usage.model_calls', 0)
            ->assertJsonPath('usage.credits_debited', 0)
            ->assertJsonPath('usage.input_tokens', 0)
            ->assertJsonPath('usage.output_tokens', 0);
        $this->assertStringContainsString('format and checksum are valid', $first->json('message'));
        $run = $first->json('run_id');
        $this->assertDatabaseHas('ai_runs', [
            'id' => $run, 'model_provider' => 'deterministic', 'model_key' => 'php_sql.v1',
        ]);
        $this->assertSame(0, DB::table('ai_model_invocations')->where('run_id', $run)->count());

        $second = $this->postJson(route('ai.chat'), [
            'thread_id' => $first->json('thread_id'),
            'message' => 'Calculate 12.50 * 3',
        ])->assertOk()->assertJsonPath('message', 'Result: 37.5')
            ->assertJsonPath('usage.model_calls', 0);
        $this->assertSame(0, DB::table('ai_model_invocations')
            ->whereIn('run_id', [$first->json('run_id'), $second->json('run_id')])->count());
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_supplier_setup_can_preview_and_approve_in_the_same_chat_as_erp_reads(bool $guided): void
    {
        config([
            'erp_ai.conversation_enabled' => true, 'ai_actions.foundation_enabled' => true,
            'ai_actions.execution_enabled' => true, 'ai_infrastructure.async_execution_enabled' => false,
        ]);
        config(['ai_business_knowledge.enabled' => $guided, 'ai_business_knowledge.semantic_enabled' => $guided]);
        Http::fake();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $threadId = $this->postJson(route('ai.chat'), ['message' => 'Show stock summary'])
            ->assertOk()->assertJsonPath('interaction_type', 'deterministic_erp')->json('thread_id');
        $supplierName = 'Same Chat Supplier';
        $send = fn (string $message, array $extra = []) => $this->postJson(route('ai.chat'), [
            'thread_id' => $threadId, 'message' => $message, 'client_turn_id' => (string) \Illuminate\Support\Str::uuid(), ...$extra,
        ]);
        $draft = $send('create a supplier')->assertOk()
            ->assertJsonPath('thread_id', $threadId)->assertJsonPath('interaction_type', 'workflow_continuation')
            ->assertJsonPath('workflow.action_key', 'setup.supplier.create.v1')->assertSee('You can type, dictate, record, or attach a photo.')->json('workflow');
        $context = ['active_task_id' => $draft['task_id'], 'expected_task_revision' => $draft['task_revision']];
        $details = $send('Supplier name is '.$supplierName.'. Phone number is 98653210. E-mail is receiving@example.com. City is Tiruppur. GST and you can put anything.', $context)
            ->assertOk()->assertSee('GSTIN checksum is invalid')->json('workflow');
        $context['expected_task_revision'] = $details['task_revision'];
        $correction = $send('no GSTIN', $context)->assertOk();
        if ($guided) {
            // Missing GSTIN does not establish registration status. Explicitly skip optional fields.
            $correction->assertSee('skip address')->assertJsonPath('workflow.knowledge.definitions', []);
            $context['expected_task_revision'] = $correction->json('workflow.task_revision');
            $correction = $send('skip remaining details', $context)->assertOk();
        }
        $corrected = $correction->assertSee('preview supplier')->json('workflow');
        $context['expected_task_revision'] = $corrected['task_revision'];
        $proposal = $send('preview supplier', $context)->assertOk()->assertJsonPath('workflow.preview.city', 'Tiruppur')
            ->assertJsonPath('workflow.preview.email', 'receiving@example.com')
            ->assertJsonPath('workflow.preview.phone_number', '98653210')->json('workflow');
        $oldProposalId = $proposal['proposal_id'];
        $context['expected_task_revision'] = $proposal['task_revision'];
        $edited = $send('change the phone to 1234567890', $context)->assertOk()->json('workflow');
        $this->assertDatabaseHas('ai_action_proposals', ['id' => $oldProposalId, 'status' => 'cancelled']);
        $context['expected_task_revision'] = $edited['task_revision'];
        $proposalId = $send('preview supplier', $context)->assertOk()
            ->assertJsonPath('workflow.preview.phone_number', '1234567890')->json('workflow.proposal_id');
        $request = ['thread_id' => $threadId, 'action_key' => 'setup.supplier.create.v1',
            'slots' => ['name' => $supplierName, 'city' => 'Tiruppur']];
        $this->assertDatabaseMissing('suppliers', ['company_id' => $this->company->id, 'name' => $supplierName]);
        $this->assertDatabaseHas('ai_action_proposals', ['id' => $proposalId, 'thread_id' => $threadId, 'status' => 'pending']);

        $this->postJson(route('ai.proposals.approve', $proposalId), ['expected_version' => 1])
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('execution.receipt.details.name', $supplierName);
        $history = $this->getJson(route('ai.threads.show', $threadId))->assertOk()->json('messages');
        $this->assertSame('completed', last($history)['facts'][1]['data']['proposal_status']);
        $this->postJson(route('ai.proposals.store'), $request)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson(route('ai.proposals.store'), array_replace($request, ['thread_id' => (string) \Illuminate\Support\Str::uuid()]))
            ->assertNotFound();
        $this->postJson(route('ai.chat'), ['thread_id' => $threadId, 'message' => 'Calculate 2 + 3'])
            ->assertOk()->assertJsonPath('thread_id', $threadId)->assertJsonPath('message', 'Result: 5');
        Http::assertNothingSent();
    }

    public function test_deterministic_financial_reports_use_authorized_tools_without_nemotron(): void
    {
        config()->set('erp_ai.conversation_enabled', false);
        Http::fake();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        foreach ([
            ['Show receivables aging', 'receivables.outstanding.v1'],
            ['Show open purchase orders', 'orders.open.v1'],
            ['Show low stock', 'inventory.stock_summary.v1'],
            ['Check duplicate supplier invoice ABC-2026-100', 'erp_checks.duplicate_purchase.v1'],
        ] as [$question, $tool]) {
            $response = $this->postJson(route('ai.chat'), ['message' => $question])
                ->assertOk()->assertJsonPath('interaction_type', 'deterministic_erp')
                ->assertJsonPath('usage.model_calls', 0)
                ->assertJsonPath('usage.credits_debited', 0);
            $run = $response->json('run_id');
            $this->assertDatabaseHas('ai_tool_invocations', ['run_id' => $run, 'tool_key' => $tool]);
            $this->assertSame(0, DB::table('ai_model_invocations')->where('run_id', $run)->count());
        }
        Http::assertNothingSent();
    }

    public function test_deterministic_business_rule_checks_never_guess_or_fall_back_to_model(): void
    {
        config()->set('erp_ai.conversation_enabled', false);
        Http::fake();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        foreach ([
            'Calculate GST for a purchase bill',
            'Check duplicate supplier invoice',
            'Compare PO vs GRN vs Bill',
            'Calculate 1 / 0',
        ] as $question) {
            $response = $this->postJson(route('ai.chat'), ['message' => $question])
                ->assertOk()->assertJsonPath('interaction_type', 'deterministic_erp')
                ->assertJsonPath('answer_status', 'needs_input')
                ->assertJsonPath('usage.model_calls', 0);
            $run = $response->json('run_id');
            $this->assertSame(0, DB::table('ai_model_invocations')->where('run_id', $run)->count());
            $this->assertSame(0, DB::table('ai_tool_invocations')->where('run_id', $run)->count());
        }
        Http::assertNothingSent();
    }

    public function test_deterministic_router_never_converts_ambiguous_language_to_erp_write_or_read(): void
    {
        $router = app(\App\Ai\Deterministic\DeterministicReadRouter::class);
        $this->assertNull($router->plan('Why did the three-way match fail?'));
        $this->assertNull($router->plan('Create a purchase bill with 18% GST'));
        $this->assertNull($router->plan('Draft a supplier reminder based on aging'));
        $this->assertNull($router->plan('Show stock and then create a reorder'));
        $this->assertSame(['type' => 'answer', 'message' => 'Result: 90'],
            $router->plan('What is 18% of 500'));
        $this->assertSame(['type' => 'answer', 'message' => 'True.'],
            $router->plan('Is 5 < 10?'));
        $this->assertSame(['type' => 'tool', 'tool' => 'inventory.stock_summary.v1',
            'input' => ['below_reorder_only' => true]], $router->plan('Show products below reorder level'));
        $this->assertSame(['type' => 'tool', 'tool' => 'tax.gst_summary.v1', 'input' => []],
            $router->plan('Show GST summary'));
        $this->assertSame(['type' => 'tool', 'tool' => 'erp_checks.duplicate_purchase.v1',
            'input' => ['supplier_invoice_no' => 'ABC-2026-100']],
            $router->plan('Check duplicate supplier invoice ABC-2026-100'));
    }

    public function test_workspace_view_renders_for_authenticated_actor(): void
    {
        DB::table('general_settings')->insert([
            'site_title' => 'ERP fixture',
            'currency' => $this->company->base_currency_id,
            'staff_access' => 'all',
            'date_format' => 'd/m/Y',
            'theme' => 'default.css',
            'currency_position' => 'prefix',
        ]);
        $response = $this->actingAs($this->adminUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->get(route('ai.workspace'));

        $response->assertStatus(200);
        $response->assertSee('ai-workspace-container');
        $response->assertSee('zoloERP Copilot');
        $response->assertSee($this->company->legal_name ?? $this->company->name);
        $response->assertSee('Search conversations');
        $response->assertSee('AI engine');
        $response->assertSee('window.ZoloAiStreamEnabled = false;', false);
        $response->assertSee('Provider requests / minute');
        $response->assertDontSee('RPM: --/35');

        if (getenv('ERP_EXPORT_AI_WORKSPACE_BROWSER') === '1') {
            file_put_contents(base_path('scratch/ai-workspace-disabled.html'), $response->getContent());
            config(['ai_multimodal.enabled' => true]);
            config(['erp_ai.conversation_enabled' => getenv('ERP_EXPORT_AI_CONVERSATION') === '1']);
            app(AiFeatureGate::class)->setCompanyMultimodal($this->company->id, true);
            $enabled = $this->get(route('ai.workspace'))->assertOk();
            file_put_contents(base_path('scratch/ai-workspace-enabled.html'), $enabled->getContent());
        }
    }

    public function test_settings_endpoint_returns_effective_company_configuration(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->getJson(route('ai.settings'));

        $response->assertStatus(200);
        $response->assertJson([
            'enabled' => true,
            'read_only' => true,
            'provider' => config('erp_ai.provider', 'openai'),
        ]);
        $this->assertContains('receivables.outstanding.v1', $response->json('allowed_tools'));
    }

    public function test_thread_lifecycle_create_list_and_ownership(): void
    {
        // 1. Create thread
        $createRes = $this->actingAs($this->adminUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->postJson(route('ai.threads.store'), [
                'title' => 'Receivables Investigation Thread',
            ]);

        $createRes->assertStatus(201);
        $threadId = $createRes->json('id');
        $this->assertNotEmpty($threadId);

        // 2. List threads
        $listRes = $this->actingAs($this->adminUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->getJson(route('ai.threads.index'));

        $listRes->assertStatus(200);
        $this->assertCount(1, $listRes->json('threads'));
        $this->assertSame($threadId, $listRes->json('threads.0.id'));

        // 3. Show thread
        $showRes = $this->actingAs($this->adminUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->getJson(route('ai.threads.show', ['id' => $threadId]));

        $showRes->assertStatus(200);
        $this->assertSame($threadId, $showRes->json('thread.id'));

        // 4. Other user cannot access this thread
        $this->unpermittedUser->update(['role_id' => 1]);
        $otherRes = $this->actingAs($this->unpermittedUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->getJson(route('ai.threads.show', ['id' => $threadId]));

        $otherRes->assertStatus(404);
        $this->assertSame('AI_THREAD_NOT_FOUND', $otherRes->json('error_code'));
    }

    public function test_chat_endpoint_denies_unpermitted_user(): void
    {
        $response = $this->actingAs($this->unpermittedUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->postJson(route('ai.chat'), [
                'message' => 'Show me the customer balance.',
            ]);

        $response->assertStatus(403);
        $response->assertJson([
            'error_code' => 'AI_TOOL_FORBIDDEN',
        ]);
    }

    public function test_chat_endpoint_denies_when_company_ai_disabled(): void
    {
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, false, true);

        $response = $this->actingAs($this->adminUser)
            ->withSession([
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
            ])
            ->postJson(route('ai.chat'), [
                'message' => 'Show me the customer balance.',
            ]);

        $response->assertStatus(503);
        $response->assertJson([
            'error_code' => 'AI_DISABLED',
        ]);
    }

    public function test_feature_gate_fails_closed_when_company_settings_table_is_unavailable(): void
    {
        $gate = app(AiFeatureGate::class);
        $connection = DB::connection();
        $prefix = $connection->getTablePrefix();
        try {
            $connection->setTablePrefix('missing_ai_fixture_');
            $this->assertFalse($gate->isEnabledForCompany($this->company->id));
        } finally {
            $connection->setTablePrefix($prefix);
        }
    }

    public function test_legacy_turn_orders_the_question_before_its_answer_on_timestamp_ties(): void
    {
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $id = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $common = [
            'conversation_id' => $id,
            'agent' => 'erp_copilot',
            'status' => 'completed',
            'attachments' => '[]',
            'steps' => '[]',
            'usage' => '[]',
            'meta' => '[]',
            'created_at' => now(),
        ];
        DB::table('agent_conversation_messages')->insert([
            $common + ['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'role' => 'user', 'content' => 'Original question'],
            $common + ['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'role' => 'assistant', 'content' => 'Original answer'],
        ]);

        $this->getJson(route('ai.threads.show', $id))->assertOk()
            ->assertJsonPath('messages.0.role', 'user')->assertJsonPath('messages.1.role', 'assistant');
    }

    public function test_revoked_tool_facts_are_hidden_from_history_and_provider_replay(): void
    {
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $protected = 'Protected receivables from an earlier turn';
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'conversation_id' => $thread,
            'agent' => 'erp_copilot',
            'status' => 'completed',
            'role' => 'assistant',
            'content' => $protected,
            'attachments' => '[]',
            'steps' => '[]',
            'usage' => '[]',
            'meta' => json_encode(['facts' => [['tool' => 'receivables.outstanding.v1', 'data' => ['protected' => $protected]]]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        $role = max(3, (int) DB::table('roles')->max('id') + 1);
        DB::table('roles')->insert(['id' => $role, 'name' => 'Inventory AI fixture', 'guard_name' => 'web', 'is_active' => true]);
        foreach (['ai.use', 'products-index'] as $name) {
            $permission = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web']);
            DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->adminUser->id)
            ->update(['role_id_override' => $role]);

        $this->getJson(route('ai.threads.show', $thread))->assertOk()
            ->assertJsonPath('messages.0.facts', [])->assertDontSee($protected);
        $this->configureProvider();
        Http::fake(['https://provider.example/v1/responses' => Http::response($this->providerResponse($this->providerMessage('Continue'), 20, 3))]);
        $this->postJson(route('ai.chat'), ['thread_id' => $thread, 'message' => 'Continue'])->assertOk();
        Http::assertSent(fn(ProviderRequest $request) => !str_contains($request->body(), $protected));
    }

    public function test_clarification_cards_and_action_proposals_replay_cleanly_on_show_thread(): void
    {
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');

        $clarificationContent = 'Please complete missing supplier information.';
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'conversation_id' => $thread,
            'agent' => 'erp_copilot',
            'status' => 'completed',
            'role' => 'assistant',
            'content' => $clarificationContent,
            'attachments' => '[]',
            'steps' => '[]',
            'usage' => '[]',
            'meta' => json_encode([
                'answer_status' => 'verified',
                'facts' => [
                    [
                        'tool' => 'workflow.clarification.v1',
                        'data' => [
                            'status' => 'needs_input',
                            'action_key' => 'purchase_order.create.v1',
                            'task_id' => (string) \Illuminate\Support\Str::uuid(),
                            'missing_field' => 'supplier',
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        $response = $this->getJson(route('ai.threads.show', $thread))->assertOk();
        $this->assertSame($clarificationContent, $response->json('messages.0.content'));
        $this->assertCount(1, $response->json('messages.0.facts'));
        $this->assertSame('workflow.clarification.v1', $response->json('messages.0.facts.0.tool'));
    }

    public function test_sanctum_routes_accept_bearer_tokens_and_workspace_routes_require_sessions(): void
    {
        $token = $this->adminUser->createToken('AI fixture')->plainTextToken;
        $this->withToken($token)->withHeaders([
            'X-Company-ID' => (string) $this->company->id,
            'X-Branch-ID' => (string) $this->branchId,
            'X-Financial-Year-ID' => (string) $this->fyId,
        ]);
        $this->getJson('/ai/settings')->assertUnauthorized();
        $this->getJson('/api/v1/ai/settings')->assertOk()->assertJsonPath('scope', $this->workspaceContext());
    }

    public function test_threads_are_bound_to_their_active_branch_and_financial_year(): void
    {
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $id = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $branch = $this->company->branches()->create(['name' => 'Other branch', 'code' => 'AI-OTHER', 'is_active' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'branch_id' => $branch->id,
        ]);
        $year = $this->company->fiscalYears()->create([
            'name' => 'AI historical fixture',
            'start_date' => '2020-04-01',
            'end_date' => '2021-03-31',
            'status' => 'closed',
        ]);

        foreach ([['branch_id' => $branch->id], ['financial_year_id' => $year->id]] as $change) {
            $this->withSession(array_replace($this->workspaceContext(), $change));
            $this->getJson(route('ai.threads.index'))->assertOk()->assertJsonCount(0, 'threads');
            $this->getJson(route('ai.threads.show', $id))->assertNotFound();
            $this->postJson(route('ai.chat'), ['thread_id' => $id, 'message' => 'Continue'])->assertNotFound();
            $this->getJson(route('ai.threads.index'), ['X-AI-Scope' => implode('/', $this->workspaceContext())])->assertConflict();
        }

        DB::table('company_user_branches')->where('company_id', $this->company->id)
            ->where('user_id', $this->adminUser->id)->where('branch_id', $this->branchId)->delete();
        $this->withSession($this->workspaceContext())->getJson(route('ai.threads.show', $id))->assertForbidden();
    }

    public function test_report_role_requires_ai_permission_and_company_override_applies_to_admin(): void
    {
        DB::table('roles')->insert(['id' => 99, 'name' => 'AI reporting fixture', 'guard_name' => 'web', 'is_active' => true]);
        $this->company->users()->updateExistingPivot($this->adminUser->id, ['role_id_override' => 99]);
        $grant = function (string $name): void {
            DB::table('role_has_permissions')->insert([
                'role_id' => 99,
                'permission_id' => DB::table('permissions')->where('name', $name)->value('id'),
            ]);
        };
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $grant('accounting.reports.view');
        $this->postJson(route('ai.threads.store'))->assertForbidden();
        $grant('ai.use');
        $id = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        DB::table('role_has_permissions')->where('role_id', 99)->delete();
        $this->getJson(route('ai.threads.show', $id))->assertForbidden();
    }

    public function test_step_reservation_blocks_an_overlapping_company_call_and_releases_unused_tokens(): void
    {
        config(['erp_ai.daily_company_tokens' => 500000, 'erp_ai.max_output_tokens' => 1536]);
        $this->configureProvider();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $date = now('UTC')->toDateString();
        $gateway = app(ApprovedModelGateway::class);
        $otherActor = new AiPrincipal($this->unpermittedUser->id, $this->company->id, $this->branchId, $this->fyId);
        Http::fake([
            'https://provider.example/v1/responses' => function () use ($date, $gateway, $otherActor) {
                $step = new PendingStep(0, true, 'openai', 'gpt-4o', 'instructions', [], [], null, null);
                $reservedTokens = (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('reserved_tokens');
                $this->assertGreaterThan(0, $reservedTokens);
                // Exhaust the quota using the actual hold, independent of prompt size.
                config(['erp_ai.daily_company_tokens' => $reservedTokens]);
                try {
                    $gateway->budgetStep($otherActor, $date, $step, fn() => $this->fail('Overlapping step exceeded quota'));
                    $this->fail('Expected company quota denial');
                } catch (TooManyRequestsHttpException $error) {
                    $this->assertStringContainsString('company AI token quota', $error->getMessage());
                }

                return Http::response($this->providerResponse($this->providerMessage('Unverified answer'), 150, 25));
            }
        ]);

        $this->postJson(route('ai.chat'), ['message' => 'Show customer dues'])->assertOk()->assertJsonPath('facts', [])
            ->assertJsonPath('message', 'Unverified answer');
        $this->assertDatabaseHas('ai_usage_counters', [
            'company_id' => $this->company->id,
            'input_tokens' => 150,
            'output_tokens' => 25,
            'reserved_tokens' => 0,
        ]);
        config(['erp_ai.daily_user_requests' => 1]);
        $this->postJson(route('ai.chat'), ['message' => 'Try again'])->assertTooManyRequests();
        Http::assertSentCount(1);
    }

    public function test_chat_endpoint_executes_copilot_and_persists_telemetry(): void
    {
        $this->configureProvider();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $context = new CompanyContext($this->company->id, $this->branchId, $this->fyId);
        $groupId = DB::table('customer_groups')->where('company_id', $this->company->id)->value('id');
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'customer_group_id' => $groupId,
            'name' => 'AI fixture customer',
            'phone_number' => '5550100',
            'is_active' => true,
        ]);
        app(PartyOpeningBalanceService::class)->post($customer, 45000.2512, $context);
        // An unmatched control opening amount proves reconciliation warnings come from the ERP tool.
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id,
            'code' => 'AI-FIXTURE-AR',
            'name' => 'AI reconciliation fixture',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'control_type' => 'ar',
            'opening_balance' => '20.00',
            'is_active' => true,
        ])->save();
        $report = app(FinancialReportService::class)->ageing($context, 'customer', actorId: $this->adminUser->id);
        $this->assertFalse($report['reconciliation']['is_reconciled']);

        $question = 'What is my total customer outstanding balance?';
        $explanation = 'The customer has an outstanding balance with an open variance.';
        $followUp = 'What about the same date?';
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->providerResponse([
                    'type' => 'function_call',
                    'call_id' => 'call_receivables',
                    'name' => 'CustomerOutstanding',
                    'arguments' => json_encode(['as_of' => $report['as_of_date'], 'limit' => 5]),
                ], 111, 17))
                ->push($this->providerResponse($this->providerMessage($explanation), 303, 23))
                ->push($this->providerResponse([
                    'type' => 'function_call',
                    'call_id' => 'call_followup',
                    'name' => 'CustomerOutstanding',
                    'arguments' => '{}',
                ], 175, 13))
                ->push($this->providerResponse($this->providerMessage($explanation), 370, 22))
        ]);

        $response = $this->postJson(route('ai.chat'), ['message' => $question, 'options' => ['model' => 'unapproved']]);
        $response->assertOk();
        $response->assertJson([
            'status' => 'completed',
            'answer_status' => 'unreconciled',
            'message' => $explanation,
            'scope' => $this->workspaceContext(),
            'usage' => ['input_tokens' => 414, 'output_tokens' => 40, 'tool_count' => 1],
        ]);
        $response->assertJsonPath('facts.0.data.total_outstanding', '45000.2512');
        $response->assertJsonPath('facts.0.data.reconciliation.open_item_balance', $report['reconciliation']['open_item_balance']);
        $response->assertJsonPath('facts.0.data.reconciliation.difference', $report['reconciliation']['difference']);
        $response->assertJsonPath('facts.0.data.top_customers.0.customer_name', $customer->name);
        $this->assertStringContainsString('Control account variance detected', $response->json('warnings.0'));
        $this->assertStringStartsWith('/accounting/ageing?', $response->json('sources.0.href'));

        $runId = $response->json('run_id');
        $threadId = $response->json('thread_id');
        $this->assertDatabaseHas('ai_runs', [
            'id' => $runId,
            'status' => 'completed',
            'model_provider' => 'openai',
            'model_key' => 'gpt-4o',
            'input_tokens' => 414,
            'output_tokens' => 40,
        ]);
        $this->assertDatabaseHas('ai_tool_invocations', ['run_id' => $runId, 'tool_key' => 'receivables.outstanding.v1', 'status' => 'ok']);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $runId, 'step_number' => 1, 'status' => 'completed']);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $runId, 'step_number' => 2, 'status' => 'completed']);
        $this->assertSame(2, (int) DB::table('ai_model_invocations')->where('run_id', $runId)->sum('http_attempts'));
        $this->assertDatabaseHas('ai_usage_counters', [
            'company_id' => $this->company->id,
            'user_id' => $this->adminUser->id,
            'request_count' => 1,
            'input_tokens' => 414,
            'output_tokens' => 40,
            'reserved_tokens' => 0,
        ]);
        $this->getJson(route('ai.threads.show', $threadId))->assertOk()
            ->assertJsonPath('messages.0.content', $question)
            ->assertJsonPath('messages.1.facts.0.data.total_outstanding', '45000.2512')
            ->assertJsonPath('messages.1.warnings.0', $response->json('warnings.0'));

        $this->postJson(route('ai.chat'), ['thread_id' => $threadId, 'message' => $followUp])->assertOk();
        $requests = Http::recorded()->map(fn(array $exchange): ProviderRequest => $exchange[0]);
        $this->assertCount(4, $requests);
        foreach ($requests as $request) {
            $this->assertSame('gpt-4o', $request['model']);
        }
        $tools = collect($requests[0]['tools'])->keyBy('name');
        $this->assertArrayHasKey('CustomerOutstanding', $tools->all());
        $this->assertArrayHasKey('sales_summary', $tools->all());
        $this->assertArrayNotHasKey('proposals.draft.v1', $tools->all());
        $this->assertSame(20, $tools['CustomerOutstanding']['parameters']['properties']['limit']['maximum']);
        $this->assertFalse($tools['CustomerOutstanding']['parameters']['additionalProperties']);
        $this->assertSame('date', $tools['CustomerOutstanding']['parameters']['properties']['as_of']['format']);
        foreach ($tools->keys() as $name) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/D', $name);
        }
        $history = json_encode($requests[2]['input']);
        $this->assertStringContainsString($question, $history);
        $this->assertStringContainsString($explanation, $history);
        $this->assertSame(1, substr_count($history, $followUp));
    }

    public function test_monitoring_endpoint_returns_telemetry_for_admins_and_denies_unauthorized_users(): void
    {
        $this->configureProvider();

        // 1. Unauthenticated or non-admin user is denied with 403
        $this->actingAs($this->unpermittedUser)->withSession($this->workspaceContext());
        $this->getJson(route('ai.monitoring'))->assertStatus(403)
            ->assertJsonPath('error_code', 'AI_FORBIDDEN');

        // 2. Admin user receives structured monitoring telemetry
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $response = $this->getJson(route('ai.monitoring'));
        $response->assertOk()
            ->assertJsonStructure([
                'status',
                'provider',
                'model',
                'rpm' => ['provider', 'limit', 'current', 'remaining', 'status', 'window_seconds', 'reset_in_seconds'],
                'today' => [
                    'date',
                    'user_requests',
                    'model_invocations',
                    'erp_tool_calls',
                    'input_tokens',
                    'output_tokens',
                    'total_tokens',
                    'daily_token_limit',
                    'tokens_remaining',
                ],
                'recent_runs',
                'scope',
            ])
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('rpm.status', 'healthy');

        // 3. Sanctum endpoint parity
        $responseApi = $this->getJson(route('api.v1.ai.monitoring'));
        $responseApi->assertOk()
            ->assertJsonPath('status', 'ok');
    }

    public function test_provider_rpm_rate_limiter_throttles_when_limit_exceeded(): void
    {
        $this->configureProvider();
        config(['erp_ai.nvidia_rpm_limit' => 2]);
        RateLimiter::clear('ai:rpm:openai');
        RateLimiter::clear('ai:rpm:nvidia');

        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $gateway = app(ApprovedModelGateway::class);

        // 1st request should pass
        $gateway->enforceProviderRateLimit('nvidia');
        $this->assertSame(1, RateLimiter::attempts('ai:rpm:nvidia'));

        // 2nd request should pass
        $gateway->enforceProviderRateLimit('nvidia');
        $this->assertSame(2, RateLimiter::attempts('ai:rpm:nvidia'));

        // 3rd request should hit limit and throw 429
        try {
            $gateway->enforceProviderRateLimit('nvidia');
            $this->fail('Expected rate limit exception');
        } catch (TooManyRequestsHttpException $e) {
            $this->assertStringContainsString('limit reached (2 requests per minute)', $e->getMessage());
        }

        $rpmUsage = $gateway->getProviderRpmUsage('nvidia');
        $this->assertSame(2, $rpmUsage['current']);
        $this->assertSame(2, $rpmUsage['limit']);
        $this->assertSame(0, $rpmUsage['remaining']);
        $this->assertSame('limited', $rpmUsage['status']);
        $this->assertSame(60, $rpmUsage['window_seconds']);
        $this->assertGreaterThan(0, $rpmUsage['reset_in_seconds']);
        $this->assertLessThanOrEqual(60, $rpmUsage['reset_in_seconds']);

        RateLimiter::clear('ai:rpm:nvidia');
    }

    public function test_provider_usage_reports_disabled_limit_and_expired_window_accurately(): void
    {
        $gateway = app(ApprovedModelGateway::class);
        RateLimiter::clear('ai:rpm:nvidia');
        config(['erp_ai.nvidia_rpm_limit' => 0]);
        $gateway->enforceProviderRateLimit('nvidia');
        $this->assertSame('disabled', $gateway->getProviderRpmUsage('nvidia')['status']);
        $this->assertSame(0, $gateway->getProviderRpmUsage('nvidia')['current']);

        config(['erp_ai.nvidia_rpm_limit' => 35]);
        $gateway->enforceProviderRateLimit('nvidia');
        $this->assertSame(1, $gateway->getProviderRpmUsage('deepseek')['current']);
        $this->travel(61)->seconds();
        $usage = $gateway->getProviderRpmUsage('nvidia');
        $this->assertSame(0, $usage['current']);
        $this->assertSame(0, $usage['reset_in_seconds']);
        $this->assertSame('healthy', $usage['status']);
        $this->travelBack();
        RateLimiter::clear('ai:rpm:nvidia');
    }

    public function test_nvidia_retries_share_provider_bucket_and_count_separately_from_steps(): void
    {
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        config([
            'erp_ai.provider' => 'nvidia',
            'erp_ai.model' => 'deepseek-ai/deepseek-v4.1-flash',
            'erp_ai.nvidia_rpm_limit' => 3,
            'ai.providers.nvidia.url' => 'https://nim.example/v1',
            'ai.providers.nvidia.key' => 'fixture-key',
        ]);
        RateLimiter::clear('ai:rpm:nvidia');
        Http::preventStrayRequests();
        Http::fake([
            'https://nim.example/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'fixture overload']], 503, ['Retry-After' => '0'])
                ->push([
                    'id' => 'fixture-completion',
                    'model' => 'deepseek-ai/deepseek-v4.1-flash',
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'Fixture response'], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 18, 'completion_tokens' => 3, 'total_tokens' => 21],
                ])
        ]);

        $run = $this->postJson(route('ai.chat'), ['message' => 'What can you do?'])->assertOk()->json('run_id');
        Http::assertSentCount(2);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $run, 'step_number' => 1, 'http_attempts' => 2]);
        $this->assertSame(2, app(ApprovedModelGateway::class)->getProviderRpmUsage('deepseek')['current']);
        $this->getJson(route('ai.monitoring'))->assertOk()->assertJsonPath('today.provider_retries', 1);
    }

    public function test_chat_turn_persists_model_invocation_steps(): void
    {
        $this->configureProvider();
        RateLimiter::clear('ai:rpm:openai');
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());

        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->providerResponse($this->providerMessage('Direct answer without tools'), 120, 35)),
        ]);

        $res = $this->postJson(route('ai.chat'), ['message' => 'Hello Copilot'])->assertOk();
        $runId = $res->json('run_id');

        $this->assertDatabaseHas('ai_model_invocations', [
            'run_id' => $runId,
            'company_id' => $this->company->id,
            'step_number' => 1,
            'provider' => 'openai',
            'model' => 'gpt-4o',
            'status' => 'completed',
            'input_tokens' => 120,
            'output_tokens' => 35,
        ]);
    }

    public function test_unrelated_http_posts_do_not_affect_provider_request_count(): void
    {
        $gateway = app(ApprovedModelGateway::class);
        $this->assertFalse($gateway->isProviderRequestUrl('nvidia', 'https://webhook.site/abc'));
        $this->assertFalse($gateway->isProviderRequestUrl('nvidia', 'https://example.com/api/post'));
        $this->assertTrue($gateway->isProviderRequestUrl('nvidia', 'https://integrate.api.nvidia.com/v1/chat/completions'));

        config([
            'erp_ai.provider' => 'nvidia',
            'ai.providers.nvidia.url' => 'https://nim.example/v1',
        ]);
        $this->assertTrue($gateway->isProviderRequestUrl('nvidia', 'https://nim.example/v1/chat/completions'));
        $this->assertFalse($gateway->isProviderRequestUrl('nvidia', 'https://other-service.example/notify'));

        $reflection = new \ReflectionClass($gateway);
        $providerProp = $reflection->getProperty('dispatchProvider');
        $providerProp->setAccessible(true);
        $providerProp->setValue($gateway, 'nvidia');

        $attemptsProp = $reflection->getProperty('dispatchAttempts');
        $attemptsProp->setAccessible(true);
        $attemptsProp->setValue($gateway, 0);

        // Unrelated POST should not increment
        $gateway->admitProviderDispatch('https://other-service.example/notify');
        $this->assertSame(0, $attemptsProp->getValue($gateway));

        // Matching provider POST should increment
        $gateway->admitProviderDispatch('https://nim.example/v1/chat/completions');
        $this->assertSame(1, $attemptsProp->getValue($gateway));

        $providerProp->setValue($gateway, null);
    }

    public function test_empty_model_text_triggers_deterministic_verified_summary(): void
    {
        $this->configureProvider();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $context = new CompanyContext($this->company->id, $this->branchId, $this->fyId);
        $groupId = DB::table('customer_groups')->where('company_id', $this->company->id)->value('id');
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'customer_group_id' => $groupId,
            'name' => 'Summary Test Customer',
            'phone_number' => '5550200',
            'is_active' => true,
        ]);
        app(PartyOpeningBalanceService::class)->post($customer, 12500.00, $context);
        $report = app(FinancialReportService::class)->ageing($context, 'customer', actorId: $this->adminUser->id);

        // Repeated tool results share one verified summary when the model returns no text.
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->providerResponse([
                    'type' => 'function_call',
                    'call_id' => 'call_summary',
                    'name' => 'CustomerOutstanding',
                    'arguments' => json_encode(['as_of' => $report['as_of_date'], 'limit' => 5]),
                ], 120, 18))
                ->push($this->providerResponse([
                    'type' => 'function_call',
                    'call_id' => 'call_summary_retry',
                    'name' => 'CustomerOutstanding',
                    'arguments' => json_encode(['as_of' => $report['as_of_date'], 'limit' => 5]),
                ], 180, 18))
                ->push($this->providerResponse($this->providerMessage(''), 250, 5))
        ]);

        $res = $this->postJson(route('ai.chat'), ['message' => 'What are customer dues?'])->assertOk();
        $res->assertJsonPath('answer_status', 'verified')->assertJsonCount(1, 'facts');
        $message = $res->json('message');

        $this->assertNotEmpty($message);
        $this->assertStringContainsString('Customer Outstanding Summary', $message);
        $this->assertStringContainsString('Summary Test Customer', $message);
        $this->assertStringNotContainsString('Verified ERP results are below.', $message);

        $legacyFacts = array_merge($res->json('facts'), $res->json('facts'));
        DB::table('agent_conversation_messages')->where('conversation_id', $res->json('thread_id'))
            ->where('role', 'assistant')->update([
                'content' => app(\App\Ai\Services\VerifiedSummaryBuilder::class)->build($legacyFacts),
                'meta' => json_encode(['facts' => $legacyFacts], JSON_THROW_ON_ERROR),
            ]);
        $this->getJson(route('ai.threads.show', ['id' => $res->json('thread_id')]))
            ->assertOk()->assertJsonCount(1, 'messages.1.facts')->assertJsonPath('messages.1.content', $message);
    }

    public function test_model_written_narrative_is_preserved_when_present(): void
    {
        $this->configureProvider();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());

        $writtenExplanation = 'Here is the detailed summary of your business performance with all verified context.';
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->providerResponse($this->providerMessage($writtenExplanation), 100, 25)),
        ]);

        $res = $this->postJson(route('ai.chat'), ['message' => 'Give me a summary'])->assertOk();
        $this->assertSame($writtenExplanation, $res->json('message'));
    }

    public function test_workspace_stylesheet_enforces_full_width_assistant_cards_and_no_shrink(): void
    {
        $css = file_get_contents(public_path('css/pages/ai-workspace.css'));
        $this->assertStringContainsString('--ai-content-max:', $css);
        $this->assertStringContainsString('--ai-feed-px:', $css);
        $this->assertStringContainsString('width: min(100%, var(--ai-content-max, 1280px));', $css);
        $this->assertStringContainsString('.ai-workspace-container .chat-bubble.chat-assistant', $css);
        $this->assertStringContainsString('.ai-workspace-container .erp-fact-card', $css);
        $this->assertStringContainsString('width: 100%;', $css);
        $this->assertStringContainsString('flex: 0 0 auto;', $css);
    }

    public function test_download_document_pdf_endpoint_streams_pdf(): void
    {
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $supplier = \App\Models\Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'PDF Test Supplier',
            'phone_number' => '9999999999',
            'email' => 'supplier@example.com',
            'is_active' => true,
        ]);
        $purchase = (new \App\Models\Purchase)->forceFill([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'user_id' => $this->adminUser->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => 1,
            'reference_no' => 'PO-TEST-PDF',
            'status' => 4,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_cost' => 1000,
            'order_tax_rate' => 0,
            'order_tax' => 0,
            'order_discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 1000,
            'paid_amount' => 0,
            'payment_status' => 1,
        ]);
        $purchase->save();

        $response = $this->get(route('ai.documents.pdf', ['type' => 'purchase', 'id' => $purchase->id]));
        $response->assertOk();
        $this->assertEquals('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertNotEmpty($response->getContent());

        // Hyphenated type 'purchase-order' (matches frontend URL generation)
        $poHyphen = $this->get(route('ai.documents.pdf', ['type' => 'purchase-order', 'id' => $purchase->id]));
        $poHyphen->assertOk();
        $this->assertEquals('application/pdf', $poHyphen->headers->get('Content-Type'));
        $this->assertStringContainsString('inline;', (string) $poHyphen->headers->get('Content-Disposition'));

        // Reference number string lookup with download=1
        $poDownload = $this->get(route('ai.documents.pdf', ['type' => 'purchase-order', 'id' => $purchase->reference_no, 'download' => 1]));
        $poDownload->assertOk();
        $this->assertEquals('application/pdf', $poDownload->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $poDownload->headers->get('Content-Disposition'));
        $this->assertStringContainsString('PO-TEST-PDF.pdf', (string) $poDownload->headers->get('Content-Disposition'));
    }

    private function providerResponse(array $output, int $inputTokens, int $outputTokens): array
    {
        return [
            'id' => 'resp_fixture',
            'status' => 'completed',
            'model' => 'gpt-4o',
            'output' => [$output + ['status' => 'completed']],
            'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
        ];
    }

    public function test_stream_delivers_deltas_then_persists_the_complete_answer_and_meters_deferred_dispatch(): void
    {
        $this->configureProvider();
        RateLimiter::clear('ai:rpm:openai');
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $gateway = app(ApprovedModelGateway::class);
        \App\Ai\Agents\ErpCopilot::fake([function () use ($gateway) {
            $gateway->admitProviderDispatch('https://provider.example/v1/responses');
            return new \Laravel\Ai\Responses\TextResponse('Review this streamed answer.',
                new \Laravel\Ai\Responses\Data\TextUsage(120, 18), new \Laravel\Ai\Responses\Data\Meta('openai', 'gpt-4o'));
        }])->preventStrayPrompts();
        $response = $this->postJson(route('ai.chat.stream'), ['message' => 'Explain available reports']);
        $response->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $body = $response->streamedContent();
        $this->assertStringContainsString('event: delta', $body);
        $this->assertStringContainsString('event: complete', $body);
        $this->assertLessThan(strpos($body, 'event: complete'), strpos($body, 'event: delta'));
        preg_match('/event: complete\ndata: ([^\n]+)/', $body, $match);
        $result = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Review this streamed answer.', $result['message']);
        $this->assertDatabaseHas('ai_runs', ['id' => $result['run_id'], 'status' => 'completed', 'input_tokens' => 120, 'output_tokens' => 18]);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $result['run_id'], 'status' => 'completed', 'http_attempts' => 1]);
        $this->assertDatabaseHas('ai_usage_counters', ['company_id' => $this->company->id, 'reserved_tokens' => 0, 'input_tokens' => 120]);
        $this->assertDatabaseHas('agent_conversation_messages', ['conversation_id' => $result['thread_id'], 'role' => 'assistant', 'content' => $result['message']]);
        $this->assertSame(1, $gateway->getProviderRpmUsage('openai')['current']);
        Http::assertNothingSent();
    }

    public function test_stream_reads_compatible_provider_frames_and_counts_the_real_http_dispatch(): void
    {
        config(['erp_ai.provider' => 'nvidia', 'erp_ai.model' => 'deepseek-ai/deepseek-v4.1-flash',
            'ai.providers.nvidia.key' => 'fixture-key', 'ai.providers.nvidia.url' => 'https://provider.example/v1']);
        RateLimiter::clear('ai:rpm:nvidia');
        Http::preventStrayRequests();
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $frames = [
            ['model' => 'deepseek-ai/deepseek-v4.1-flash', 'choices' => [['index' => 0, 'delta' => ['content' => 'Streamed '], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => 'ERP response.'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 123, 'completion_tokens' => 17]],
        ];
        $source = implode('', array_map(static fn (array $frame) => 'data: '.json_encode($frame, JSON_THROW_ON_ERROR)."\n\n", $frames))."data: [DONE]\n\n";
        Http::fake(['https://provider.example/v1/chat/completions' => Http::response($source, 200, ['Content-Type' => 'text/event-stream'])]);
        $body = $this->postJson(route('ai.chat.stream'), ['message' => 'Stream a response'])->assertOk()->streamedContent();
        $this->assertStringContainsString('event: delta', $body);
        $this->assertStringContainsString('event: complete', $body);
        preg_match('/event: complete\ndata: ([^\n]+)/', $body, $match);
        $result = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Streamed ERP response.', $result['message']);
        $this->assertSame(123, $result['usage']['input_tokens']);
        $this->assertSame(17, $result['usage']['output_tokens']);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $result['run_id'], 'http_attempts' => 1, 'input_tokens' => 123]);
        $this->assertSame(1, app(ApprovedModelGateway::class)->getProviderRpmUsage('nvidia')['current']);
        Http::assertSentCount(1);
    }

    public function test_stream_provider_failure_emits_error_and_retains_unknown_usage_for_reconciliation(): void
    {
        $this->configureProvider();
        RateLimiter::clear('ai:rpm:openai');
        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $gateway = app(ApprovedModelGateway::class);
        \App\Ai\Agents\ErpCopilot::fake([function () use ($gateway) {
            $gateway->admitProviderDispatch('https://provider.example/v1/responses');
            throw new \RuntimeException('fixture interrupted stream');
        }])->preventStrayPrompts();
        $body = $this->postJson(route('ai.chat.stream'), ['message' => 'Interrupted stream'])->assertOk()->streamedContent();
        $this->assertStringContainsString('event: error', $body);
        $this->assertStringNotContainsString('event: complete', $body);
        $this->assertDatabaseHas('ai_runs', ['company_id' => $this->company->id, 'status' => 'failed']);
        $this->assertDatabaseHas('ai_model_invocations', ['company_id' => $this->company->id, 'status' => 'failed', 'http_attempts' => 1]);
        $this->assertGreaterThan(0, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('reserved_tokens'));
    }

    public function test_stream_rejects_disabled_company_unauthorized_actor_and_invalid_media_before_dispatch(): void
    {
        $this->configureProvider();
        $this->actingAs($this->unpermittedUser)->withSession($this->workspaceContext());
        $this->postJson(route('ai.chat.stream'), ['message' => 'Forbidden'])->assertForbidden();
        $this->actingAs($this->adminUser);
        $this->postJson(route('ai.chat.stream'), ['message' => 'Invalid media', 'media_ids' => ['not-a-uuid']])->assertUnprocessable();
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, false, true);
        $this->postJson(route('ai.chat.stream'), ['message' => 'Disabled'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_web_ai_session_routes_enforce_ai_web_rate_limiter(): void
    {
        config()->set('erp_ai.web_rate_limit_per_minute', 2);

        $this->actingAs($this->adminUser)->withSession($this->workspaceContext());
        $first = $this->getJson('/ai/settings')->assertOk();
        $this->assertSame('2', (string) $first->headers->get('X-RateLimit-Limit'));

        $second = $this->getJson('/ai/settings')->assertOk();
        $this->assertSame('2', (string) $second->headers->get('X-RateLimit-Limit'));

        $this->getJson('/ai/settings')->assertStatus(429);

        // Separate user ID gets an independent rate-limit bucket.
        $this->actingAs($this->unpermittedUser)->withSession($this->workspaceContext());
        $other = $this->getJson('/ai/settings');
        $this->assertNotSame(429, $other->getStatusCode());
    }

    private function configureProvider(): void
    {
        config([
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.store' => false,
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        Http::preventStrayRequests();
    }

    private function providerMessage(string $text): array
    {
        return ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]];
    }

    private function workspaceContext(): array
    {
        return ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Evidence;

use App\Ai\Agents\ErpCopilot;
use App\Ai\Evidence\VerifiedFactExtractor;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\VerifiedSummaryBuilder;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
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
 * Phase 02 (P0) financial answer verification tests covering acceptance cases E01–E06
 * plus multi-branch SSE CompanyContext preservation discovered in Phase 00.
 */
final class FinancialAnswerVerificationTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $branch2Id;
    private int $fyId;
    private int $groupId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        RateLimiter::clear('ai:rpm:openai');

        $this->company = Company::create([
            'legal_name' => 'P02 Verified Mills Ltd',
            'trade_name' => 'Verified Mills',
            'code' => 'P02-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->branch2Id = $this->company->branches()->create(['name' => 'Annex', 'code' => 'A2', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ])->id;

        $this->groupId = (int) (DB::table('customer_groups')->where('company_id', $this->company->id)->value('id')
            ?? DB::table('customer_groups')->insertGetId([
                'company_id' => $this->company->id,
                'name' => 'P02 Retail',
                'percentage' => '0',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]));

        $this->admin = User::create([
            'name' => 'P02 Finance Admin',
            'email' => Str::uuid() . '@p02.test',
            'phone' => '9200000001',
            'password' => bcrypt('fixture'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId],
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branch2Id],
        ]);

        // Seed AR control & Opening Balance accounts so FinancialReportService::ageing() runs cleanly
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id,
            'code' => 'P02-AR-' . Str::random(4),
            'name' => 'P02 Accounts Receivable',
            'type' => 'asset',
            'sub_type' => 'accounts_receivable',
            'control_type' => 'ar',
            'is_system' => true,
            'opening_balance' => '0.00',
            'is_active' => true,
        ])->save();
        (new ChartOfAccount)->forceFill([
            'company_id' => $this->company->id,
            'code' => 'P02-OB-' . Str::random(4),
            'name' => 'P02 Opening Balance Adjustment',
            'type' => 'equity',
            'sub_type' => 'opening_balance',
            'control_type' => 'none',
            'is_system' => true,
            'opening_balance' => '0.00',
            'is_active' => true,
        ])->save();
        app(SemanticAccountResolver::class)->seedCompany($this->company->id);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.conversation_enabled' => false,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.store' => false,
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
        $this->actingAs($this->admin)->withSession($this->workspaceSession());
    }

    public function test_receivables_schedule_requires_automation_grant_and_returns_only_aggregates(): void
    {
        $this->createCustomerWithOpening('Synthetic customer', 45000.2512);
        config(['ai_infrastructure.scheduling.enabled' => true, 'erp_ai.scheduled_read_summaries_enabled' => true]);
        $input = ['kind' => 'receivables_summary', 'name' => 'Outstanding', 'opt_in' => true,
            'interval_minutes' => 60, 'max_runs_per_day' => 1, 'expires_at' => now()->addDay()->toIso8601String()];
        $policy = config('ai_capabilities.exposure.capabilities');
        $policy['receivables.outstanding.v1']['read']['channels']['automation'] = false;
        config(['ai_capabilities.exposure.capabilities' => $policy]);
        $this->postJson(route('ai.schedules.store'), $input)->assertForbidden();
        $policy['receivables.outstanding.v1']['read']['channels']['automation'] = true;
        config(['ai_capabilities.exposure.capabilities' => $policy]);
        app()->forgetInstance(\App\Ai\Capabilities\CapabilityCatalog::class);
        $rule = $this->postJson(route('ai.schedules.store'), $input)->assertCreated()->json('rule');
        $result = app(\App\Ai\Scheduling\ScheduledReadSummaryService::class)
            ->runWindow($this->company->id, $rule['id'], $rule['next_run_at']);
        $this->assertSame('completed', $result['status']);
        $json = $this->getJson(route('ai.schedules.runs', $rule['id']))->assertOk()->json('runs.0.result_json');
        $this->assertStringNotContainsString('Synthetic customer', $json);
        $this->assertSame('45000.2512', json_decode($json, true)['summary']['total_outstanding']);
        Http::assertNothingSent();
    }

    public function test_greeting_cannot_stream_an_unverified_financial_claim(): void
    {
        \App\Ai\Agents\ErpCopilot::fake([
            new \Laravel\Ai\Responses\TextResponse('Total sales INR 88991.',
                new \Laravel\Ai\Responses\Data\TextUsage(20, 6), new \Laravel\Ai\Responses\Data\Meta('openai', 'gpt-4o')),
        ])->preventStrayPrompts();
        $body = $this->postJson(route('ai.chat.stream'), ['message' => 'Hello'])->assertOk()->streamedContent();
        $this->assertStringContainsString('event: delta', $body);
        $this->assertStringContainsString('No verified ERP financial records', $body);
        $this->assertStringNotContainsString('88991', $body);
    }

    public function test_e01_wrong_digits_and_wrong_words_never_leak_across_rest_sse_or_replay(): void
    {
        $customer = $this->createCustomerWithOpening('Alpha Mills Ltd', 45000.2512);
        $report = app(FinancialReportService::class)->ageing($this->context(), 'customer', actorId: $this->admin->id);
        $expectedTotal = '45,000.2512';

        // 1. REST: wrong amount in digits AND wrong amount in words
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->toolCallResponse('call_ar_1', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('Total customer dues are ₹99,999.00 (ninety nine thousand rupees).'))
                ->push($this->toolCallResponse('call_ar_2', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('The total receivables amount is fifty thousand rupees.')),
        ]);

        $rest = $this->postJson(route('ai.chat'), ['message' => 'What is my total customer outstanding balance?'])->assertOk();
        $rest->assertJsonPath('answer_status', 'verified');
        $msg = (string) $rest->json('message');
        $this->assertStringNotContainsString('99,999', $msg);
        $this->assertStringNotContainsString('ninety nine thousand', strtolower($msg));
        $this->assertStringContainsString($expectedTotal, $msg);
        $this->assertStringContainsString($customer->name, $msg);

        // History replay matches canonical verified message
        $this->getJson(route('ai.threads.show', $rest->json('thread_id')))->assertOk()
            ->assertJsonPath('messages.1.content', $msg);

        // Word-number hallucination suppressed too
        $wordRest = $this->postJson(route('ai.chat'), ['message' => 'Summarize our receivables balance'])->assertOk();
        $this->assertStringNotContainsString('fifty thousand', strtolower((string) $wordRest->json('message')));
        $this->assertStringContainsString($expectedTotal, (string) $wordRest->json('message'));
    }

    public function test_e01_sse_buffered_stream_suppresses_wrong_amount_and_preserves_multibranch_context(): void
    {
        $customer = $this->createCustomerWithOpening('Alpha Mills Ltd', 45000.2512);
        $report = app(FinancialReportService::class)->ageing($this->context(), 'customer', actorId: $this->admin->id);
        $expectedTotal = '45,000.2512';

        config([
            'erp_ai.provider' => 'nvidia',
            'erp_ai.model' => 'deepseek-ai/deepseek-v4.1-flash',
            'ai.providers.nvidia.key' => 'fixture-key',
            'ai.providers.nvidia.url' => 'https://provider.example/v1',
        ]);
        RateLimiter::clear('ai:rpm:nvidia');

        $toolArgs = json_encode(['as_of' => $report['as_of_date'], 'limit' => 5], JSON_THROW_ON_ERROR);
        $toolStream = $this->sseStream([
            ['model' => 'deepseek-ai/deepseek-v4.1-flash', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => 'call_ar_sse', 'type' => 'function', 'function' => ['name' => 'CustomerOutstanding', 'arguments' => $toolArgs]]]], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 90, 'completion_tokens' => 15]],
        ]);
        $answerStream = $this->sseStream([
            ['model' => 'deepseek-ai/deepseek-v4.1-flash', 'choices' => [['index' => 0, 'delta' => ['content' => 'Customer owes ₹88,888.00 '], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => '(eighty eight thousand rupees).'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 20]],
        ]);

        Http::fake([
            'https://provider.example/v1/chat/completions' => Http::sequence()
                ->push($toolStream, 200, ['Content-Type' => 'text/event-stream'])
                ->push($answerStream, 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $sse = $this->postJson(route('ai.chat.stream'), ['message' => 'Stream customer outstanding balance'])->assertOk();
        $rawBytes = $sse->streamedContent();
        $this->assertStringNotContainsString('88,888', $rawBytes);
        $this->assertStringNotContainsString('eighty eight thousand', strtolower($rawBytes));
        $this->assertStringContainsString('event: delta', $rawBytes);
        $this->assertStringContainsString('event: complete', $rawBytes);
        $this->assertLessThan(strpos($rawBytes, 'event: complete'), strpos($rawBytes, 'event: delta'));
        $this->assertStringContainsString($expectedTotal, $rawBytes);
        $this->assertStringContainsString($customer->name, $rawBytes);
        $this->assertSame(1, substr_count($rawBytes, 'event: complete'));
        $this->assertSame(0, substr_count($rawBytes, 'event: error'));

        preg_match('/event: complete\ndata: ([^\n]+)/', $rawBytes, $match);
        $result = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('verified', $result['answer_status']);
        $this->assertStringNotContainsString('88,888', (string) $result['message']);
        $this->assertDatabaseHas('agent_conversation_messages', [
            'conversation_id' => $result['thread_id'],
            'role' => 'assistant',
            'content' => $result['message'],
        ]);
    }

    public function test_p02_rollback_flag_forces_verified_financial_templates(): void
    {
        $customer = $this->createCustomerWithOpening('Alpha Mills Ltd', 45000.2512);
        $report = app(FinancialReportService::class)->ageing($this->context(), 'customer', actorId: $this->admin->id);
        config(['erp_ai.force_verified_financial_templates' => true]);

        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->toolCallResponse('call_rb', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('Customer balances look manageable.')),
        ]);

        $res = $this->postJson(route('ai.chat'), ['message' => 'What is my total customer outstanding balance?'])->assertOk();
        $res->assertJsonPath('answer_status', 'verified');
        $msg = (string) $res->json('message');
        $this->assertStringNotContainsString('Customer balances look manageable.', $msg);
        $this->assertStringContainsString('45,000.2512', $msg);
        $this->assertStringContainsString($customer->name, $msg);
    }

    public function test_e02_correct_amount_attached_to_wrong_customer_is_suppressed(): void
    {
        $this->createCustomerWithOpening('Alpha Mills Ltd', 15000.00);
        $this->createCustomerWithOpening('Beta Fabrics Pvt Ltd', 5000.00);
        $report = app(FinancialReportService::class)->ageing($this->context(), 'customer', actorId: $this->admin->id);

        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->toolCallResponse('call_swap', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('Beta Fabrics Pvt Ltd owes ₹15,000.00 and Alpha Mills Ltd owes ₹5,000.00.')),
        ]);

        $res = $this->postJson(route('ai.chat'), ['message' => 'Break down customer balances by party'])->assertOk();
        $msg = (string) $res->json('message');
        $this->assertStringNotContainsString('Beta Fabrics Pvt Ltd owes ₹15,000.00', $msg);
        $this->assertStringContainsString('Alpha Mills Ltd', $msg);
        $this->assertStringContainsString('₹15,000.00', $msg);
        $this->assertStringContainsString('Beta Fabrics Pvt Ltd', $msg);
        $this->assertStringContainsString('₹5,000.00', $msg);
    }

    public function test_e03_negative_decimal_rounding_zero_denominator_and_missing_period(): void
    {
        $extractor = app(VerifiedFactExtractor::class);

        // Zero baseline denominator must never fabricate a percentage
        $zeroDenom = $extractor->comparePeriods('1500.00', '0.00', 'INR', '2026-11', '2026-10');
        $this->assertTrue($zeroDenom['comparable']);
        $this->assertSame('1500.00', $zeroDenom['delta']);
        $this->assertNull($zeroDenom['percent_change']);
        $this->assertSame('zero_denominator', $zeroDenom['reason']);

        // Missing period must never be inferred as zero
        $missing = $extractor->comparePeriods('1500.00', null, 'INR', '2026-11', null);
        $this->assertFalse($missing['comparable']);
        $this->assertNull($missing['delta']);
        $this->assertNull($missing['percent_change']);
        $this->assertSame('missing_period', $missing['reason']);

        // Exact negative decimal preserved cleanly (no ₹-1,250.76 float truncation)
        $summary = app(VerifiedSummaryBuilder::class)->build([
            [
                'tool' => 'receivables.outstanding.v1',
                'as_of' => '2026-11-15',
                'reconciled' => true,
                'data' => [
                    'currency' => 'INR',
                    'total_outstanding' => '-1250.7550',
                    'total_customers_with_dues' => 1,
                    'top_customers' => [
                        ['customer_name' => 'Credit Note Customer', 'outstanding_amount' => '-1250.7550', 'invoice_count' => 1, 'max_days_overdue' => 0],
                    ],
                ],
            ],
        ]);
        $this->assertStringContainsString('-₹1,250.755', $summary);
        $this->assertStringNotContainsString('₹-', $summary);
    }

    public function test_e04_unreconciled_and_partial_data_flag_limitations_and_omit_unsupported_totals(): void
    {
        $this->createCustomerWithOpening('Alpha Mills Ltd', 10000.00);
        // Inject control account variance on the mapped AR control account
        ChartOfAccount::where('company_id', $this->company->id)
            ->where('control_type', 'ar')
            ->update(['opening_balance' => '250.00']);
        $report = app(FinancialReportService::class)->ageing($this->context(), 'customer', actorId: $this->admin->id);
        $this->assertFalse($report['reconciliation']['is_reconciled']);

        // Unreconciled: false claim of "fully reconciled with zero variance" suppressed
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                ->push($this->toolCallResponse('call_unrec', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->textResponse('Accounts are fully reconciled with zero variance.'))
                ->push($this->toolCallResponse('call_ok', 'CustomerOutstanding', ['as_of' => $report['as_of_date'], 'limit' => 5]))
                ->push($this->toolCallResponse('call_fail', 'CustomerInvoices', ['customer_id' => 999999]))
                ->push($this->textResponse('Everything succeeded and combined total is ₹99,000.00.')),
        ]);
        $unrec = $this->postJson(route('ai.chat'), ['message' => 'Check receivables reconciliation'])->assertOk();
        $this->assertSame('unreconciled', $unrec->json('answer_status'));
        $this->assertStringNotContainsString('fully reconciled', strtolower((string) $unrec->json('message')));
        $this->assertStringContainsString('variance', strtolower((string) $unrec->json('message')));

        // Clear variance so partial status is verified cleanly without masking
        ChartOfAccount::where('company_id', $this->company->id)
            ->where('control_type', 'ar')
            ->update(['opening_balance' => '0.00']);

        // Partial: one succeeds, one fails -> omit unsupported combined total
        $partial = $this->postJson(route('ai.chat'), ['message' => 'Check customer dues and missing invoice'])->assertOk();
        $this->assertSame('partial', $partial->json('answer_status'));
        $this->assertStringNotContainsString('99,000', (string) $partial->json('message'));
        $this->assertStringContainsString('incomplete', strtolower((string) $partial->json('message')));
    }

    public function test_e05_no_data_tool_error_and_unsupported_suppress_invented_figures(): void
    {
        Http::fake([
            'https://provider.example/v1/responses' => Http::sequence()
                // 1. no_data
                ->push($this->toolCallResponse('call_empty', 'sales_summary', ['from' => '2026-04-01', 'to' => '2026-04-02']))
                ->push($this->textResponse('Total sales are ₹0.00 and all bills are settled.'))
                // 2. tool_error
                ->push($this->toolCallResponse('call_bad', 'CustomerInvoices', ['customer_id' => 999999]))
                ->push($this->textResponse('Customer owes ₹85,000.00 across 3 invoices.'))
                // 3. unsupported
                ->push($this->textResponse('Total customer dues are ₹50,000.00.')),
        ]);

        // 1. no_data: tool returns row_count = 0 with confident narrative claiming ₹0.00
        $noData = $this->postJson(route('ai.chat'), ['message' => 'Show sales for early April'])->assertOk();
        $this->assertSame('no_data', $noData->json('answer_status'));
        $this->assertStringNotContainsString('₹0.00', (string) $noData->json('message'));

        // 2. tool_error: tool fails with confident narrative claiming ₹85,000.00
        $err = $this->postJson(route('ai.chat'), ['message' => 'Show invoices for customer 999999'])->assertOk();
        $this->assertSame('tool_error', $err->json('answer_status'));
        $this->assertStringNotContainsString('85,000', (string) $err->json('message'));

        // 3. unsupported (zero tools) with hallucinated amount
        $unsupported = $this->postJson(route('ai.chat'), ['message' => 'What are total customer dues?'])->assertOk();
        $this->assertSame('unsupported', $unsupported->json('answer_status'));
        $this->assertStringNotContainsString('50,000', (string) $unsupported->json('message'));
    }

    public function test_e06_interrupted_sensitive_stream_leaks_zero_bytes_and_revocation_hides_replay(): void
    {
        $threadId = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        ErpCopilot::fake([
            function () {
                throw new \RuntimeException('Sensitive stream dropped after ₹999,999.00');
            },
        ])->preventStrayPrompts();

        $sse = $this->postJson(route('ai.chat.stream'), [
            'thread_id' => $threadId,
            'message' => 'Show total customer outstanding balance right now',
        ])->assertOk();
        $body = $sse->streamedContent();
        $this->assertStringNotContainsString('999,999', $body);
        $this->assertStringContainsString('event: error', $body);
        $this->assertSame(1, substr_count($body, 'event: error'));
        $this->assertSame(0, substr_count($body, 'event: complete'));
        $this->assertSame(0, DB::table('agent_conversation_messages')->where('conversation_id', $threadId)->count());

        // Seed a verified turn and confirm revocation hides replay
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid(),
            'conversation_id' => $threadId,
            'agent' => 'erp_copilot',
            'status' => 'completed',
            'role' => 'assistant',
            'content' => 'Customer Outstanding Summary ₹45,000.25',
            'attachments' => '[]',
            'steps' => '[]',
            'usage' => '[]',
            'meta' => json_encode([
                'answer_status' => 'verified',
                'facts' => [['tool' => 'receivables.outstanding.v1', 'data' => ['total_outstanding' => '45000.25']]],
                'verified_facts' => [['fact_id' => 'F1', 'source_tool' => 'receivables.outstanding.v1', 'exact_value' => '45000.25']],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        $viewerRole = max(3, (int) DB::table('roles')->max('id') + 1);
        DB::table('roles')->insert(['id' => $viewerRole, 'name' => 'P02 Inv Only', 'guard_name' => 'web', 'is_active' => true]);
        foreach (['ai.use', 'products-index'] as $perm) {
            $permId = DB::table('permissions')->where('name', $perm)->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $perm, 'guard_name' => 'web']);
            DB::table('role_has_permissions')->insert(['role_id' => $viewerRole, 'permission_id' => $permId]);
        }
        DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->admin->id)
            ->update(['role_id_override' => $viewerRole]);

        $replay = $this->getJson(route('ai.threads.show', $threadId))->assertOk();
        $this->assertStringNotContainsString('45,000.25', (string) $replay->json('messages.0.content'));
        $this->assertSame([], $replay->json('messages.0.facts'));
    }

    private function createCustomerWithOpening(string $name, float $amount): Customer
    {
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'customer_group_id' => $this->groupId,
            'name' => $name,
            'phone_number' => '92000' . random_int(10000, 99999),
            'is_active' => true,
        ]);
        app(PartyOpeningBalanceService::class)->post($customer, $amount, $this->context());

        return $customer;
    }

    private function context(): CompanyContext
    {
        return new CompanyContext($this->company->id, $this->branchId, $this->fyId);
    }

    private function workspaceSession(): array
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
            'usage' => ['input_tokens' => 120, 'output_tokens' => 25],
        ];
    }

    private function sseStream(array $frames): string
    {
        return implode('', array_map(
            static fn (array $frame): string => 'data: ' . json_encode($frame, JSON_THROW_ON_ERROR) . "\n\n",
            $frames
        )) . "data: [DONE]\n\n";
    }
}

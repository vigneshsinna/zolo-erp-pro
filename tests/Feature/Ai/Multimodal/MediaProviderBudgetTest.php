<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Multimodal;

use App\Ai\Multimodal\Services\MediaProcessingOrchestrator;
use App\Ai\Multimodal\Services\MediaProcessingTaskService;
use App\Ai\Multimodal\Services\MediaTaskRecoveryService;
use App\Ai\Services\AiFeatureGate;
use App\Models\Accounting\FiscalYear;
use App\Models\AiMediaAsset;
use App\Models\AiMediaProcessingTask;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

final class MediaProviderBudgetTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('ai_private');
        RateLimiter::clear('ai:rpm:nvidia');
        config()->set('erp_ai.enabled', true);
        config()->set('erp_ai.provider', 'nvidia');
        config()->set('erp_ai.model', 'nvidia/nemotron-3.5-lightning-30b-a3b');
        config()->set('ai.providers.nvidia.key', 'nvapi-budget-test-key');
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.provider', 'nvidia');
        config()->set('ai_multimodal.model', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning');
        config()->set('ai_multimodal.storage_disk', 'ai_private');
        config()->set('ai_multimodal.async.enabled', true);
        config()->set('ai_multimodal.async.queue_connection', 'ai_media_database');
        config()->set('ai_multimodal.async.queue_name', 'ai-perception');
        config()->set('ai_multimodal.async.provider_immediate_retries', 0);
        config()->set('queue.connections.ai_media_database.driver', 'database');
        config()->set('queue.connections.ai_media_database.retry_after', 240);

        $this->company = Company::create([
            'legal_name' => 'Budget Co ' . uniqid(),
            'trade_name' => 'Budget Co',
            'code' => 'BGT-' . strtoupper(substr(uniqid(), -5)),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '33',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'M-' . uniqid(), 'is_active' => true])->id;
        $this->fyId = FiscalYear::create([
            'company_id' => $this->company->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ])->id;

        $this->admin = User::create([
            'name' => 'Budget Admin',
            'email' => 'budget_' . uniqid() . '@example.com',
            'phone' => '9833300001',
            'password' => bcrypt('secret'),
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

        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false, [
            'multimodal_enabled' => true,
            'daily_token_limit' => 200000,
        ]);
    }

    private function validPngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFUlEQVQImWP8//8/AzbAhFV00EoAAFbUAw00q2Z5AAAAAElFTkSuQmCC');
    }

    private function sess(): array
    {
        return ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('imageBudgets')]
    public function test_queued_image_timeout_respects_worker_and_task_deadlines(int $job, int $lease, int $remaining, int $expected): void
    {
        $this->freezeSecond();
        config()->set([
            'ai_multimodal.timeout_seconds' => 75,
            'ai_multimodal.async.image_timeout_seconds' => 150,
            'ai_multimodal.async.job_timeout_seconds' => $job,
            'ai_multimodal.async.lease_ttl_seconds' => $lease,
        ]);
        $timeouts = [];
        Http::fake(function ($request, $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];
            return Http::response([], 401);
        });
        $res = $this->actingAs($this->admin)->withSession($this->sess())
            ->post('/ai/media/processing-tasks', [
                'file' => UploadedFile::fake()->createWithContent('bill.png', $this->validPngBytes()),
                'client_request_id' => (string) Str::uuid(),
            ], ['Accept' => 'application/json']);
        $res->assertStatus(202);
        $id = $res->json('processing_task_id');
        AiMediaProcessingTask::query()->whereKey($id)->update(['deadline_at' => now('UTC')->addSeconds($remaining)]);
        $claimed = app(MediaProcessingTaskService::class)->claimLease($id, 'worker-1');
        app(MediaProcessingOrchestrator::class)->process($claimed);
        $this->assertSame([$expected], $timeouts);
    }

    public static function imageBudgets(): array
    {
        return [
            'single bill' => [180, 210, 600, 150],
            'short worker' => [100, 210, 600, 85],
            'short lease' => [180, 90, 600, 75],
            'near task deadline' => [180, 210, 40, 40],
        ];
    }

    public function test_lab_register_keeps_unnumbered_and_repeated_orders_separate_for_review(): void
    {
        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id, 'profile_key' => 'opticals',
            'subtype' => 'lens_manufacturing', 'settings_json' => json_encode(['rx_lab' => true]),
            'updated_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sheet = [
            'document_type' => 'lab_slip', 'date' => '2026-12-14',
            'orders' => [
                ['no' => '01', 'customer' => 'Shop A', 'RE' => ['-025', null, null, '175'], 'customer_id' => 99],
                ['customer' => 'Shop A', 'type' => 'Progressive', 'LE' => ['+200', null, null, null]],
                ['no' => '02', 'customer' => 'Shop B', 'type' => 'Bifocal'],
            ],
        ];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($sheet)], 'finish_reason' => 'stop']]])]);
        $res = $this->actingAs($this->admin)->withSession($this->sess())->post('/ai/media/processing-tasks', [
            'file' => UploadedFile::fake()->createWithContent('orders.png', $this->validPngBytes()),
            'client_request_id' => (string) Str::uuid(),
        ], ['Accept' => 'application/json']);
        $res->assertStatus(202);
        $service = app(MediaProcessingTaskService::class);
        $task = $service->claimLease($res->json('processing_task_id'), 'worker-1');
        app(MediaProcessingOrchestrator::class)->process($task);
        $task->refresh();
        $this->assertSame('review_ready', $task->state, (string) $task->error_message);
        $this->assertNull($task->proposal_id);
        $principal = app(\App\Ai\Services\AiPrincipalFactory::class)->createForUser(
            $this->admin->id, $this->company->id, $this->branchId, $this->fyId
        );
        $result = $service->presentSnapshot($principal, $task)['result'];
        $this->assertSame('readonly_summary', $result['status']);
        $this->assertFalse($result['extraction']['normalized_input']['is_actionable']);
        $this->assertSame('query_readonly', $result['extraction']['normalized_input']['intent_key']);
        $orders = $result['extraction']['extracted']['optical_orders'];
        $this->assertCount(3, $orders);
        $this->assertArrayNotHasKey('customer_id', $orders[0]);
        $this->assertSame('-025', $orders[0]['RE'][0]);
        $this->assertNull($orders[1]['no']);
        $this->assertSame('+200', $orders[1]['LE'][0]);
        Http::assertSentCount(1);
    }

    private function guidedRegister(bool $missingPower = false): AiMediaProcessingTask
    {
        config([
            'erp_ai.guided_workflows' => true, 'erp_ai.conversation_enabled' => true,
            'erp_ai.guided_companies' => [(string) $this->company->id],
            'ai_actions.foundation_enabled' => true, 'ai_business_knowledge.opticals_enabled' => true,
            'ai_multimodal.allow_direct_sales_invoice' => true, 'compliance.enabled' => false,
        ]);
        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id, 'profile_key' => 'opticals', 'subtype' => 'lens_manufacturing',
            'settings_json' => '{}', 'updated_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $orders = [];
        foreach (range(1, 10) as $i) {
            $orders[] = ['customer' => in_array($i, [2, 7]) ? 'Nila Optical' : 'Shop '.$i,
                'no' => $i < 9 ? (string) $i : null, 'type' => 'KBF', 'finish' => 'HMC',
                'qty' => '1', 'RE' => ['-2.00', '-0.50', '90', null]];
        }
        if ($missingPower) {
            $orders[1]['RE'][0] = null;
        }
        $sheet = ['document_type' => 'lab_slip', 'orders' => $orders];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($sheet)], 'finish_reason' => 'stop']]])]);
        $res = $this->actingAs($this->admin)->withSession($this->sess())->post('/ai/media/processing-tasks', [
            'file' => UploadedFile::fake()->createWithContent('batch.png', $this->validPngBytes()),
            'companion_text' => 'Process these orders', 'client_request_id' => (string) Str::uuid(),
        ], ['Accept' => 'application/json'])->assertStatus(202);
        $task = app(MediaProcessingTaskService::class)->claimLease($res->json('processing_task_id'), 'worker-1');
        app(MediaProcessingOrchestrator::class)->process($task);
        return $task->refresh();
    }

    public function test_guided_register_persists_ten_distinct_rows_across_worker_replay(): void
    {
        $task = $this->guidedRegister();
        $this->assertSame('review_ready', $task->state, (string) $task->error_message);
        $intake = $task->result_ref_json['intake'];
        $this->assertSame($task->extraction_id, $intake['source']);
        $this->assertCount(10, array_unique(array_column($intake['rows'], 'id')));
        app(MediaProcessingOrchestrator::class)->process($task);
        $this->assertEquals($intake, $task->refresh()->result_ref_json['intake']);
        foreach (['customers', 'sales', 'ai_action_proposals', 'optical_rx_jobs'] as $table) {
            $this->assertDatabaseMissing($table, ['company_id' => $this->company->id]);
        }
        Http::assertSentCount(1);
    }

    public function test_guided_master_receipt_resumes_every_linked_row_once(): void
    {
        $task = $this->guidedRegister();
        config(['ai_actions.execution_enabled' => true]);
        $group = DB::table('customer_groups')->insertGetId(['company_id' => $this->company->id, 'name' => 'Retail', 'percentage' => 0, 'is_active' => true]);
        $principal = app(\App\Ai\Services\AiPrincipalFactory::class)->createForUser(
            $this->admin->id, $this->company->id, $this->branchId, $this->fyId
        );
        $dependencies = app(\App\Ai\Planning\BatchDependencies::class);
        $proposal = DB::transaction(function () use ($dependencies, $principal, $task, $group) {
            $locked = $dependencies->locked($principal, $task->id);
            $intake = $locked->result_ref_json['intake'];
            $key = 'customer-'.hash('sha256', 'nila optical');
            $this->assertCount(2, $intake['dependencies'][$key]['members']);
            $intake['dependencies'][$key]['confirmed'] = true;
            $dependencies->propose($principal, $locked, $intake, $key, [
                'name' => 'Nila Optical', 'customer_group_id' => $group, 'state' => '', 'phone_number' => '9000000001',
            ]);
            $dependencies->save($locked, $intake);
            return $intake['waiting'][0];
        });
        $dependencies->resume($principal, $task->id);
        $this->assertDatabaseMissing('customers', ['company_id' => $this->company->id]);
        app(\App\Ai\Services\ActionApprovalService::class)->approve($principal, $proposal, 1);
        $receipt = app(\App\Ai\Services\ApprovedActionExecutor::class)->execute($principal, $proposal, 1);
        $id = $receipt['receipt']['resource_id'];
        $intake = $task->refresh()->result_ref_json['intake'];
        $this->assertSame([], $intake['waiting']);
        $this->assertSame([$id, $id], array_column($intake['rows'], 'customer_id'));
        foreach ([1, 6] as $i) {
            $this->assertSame($id, $intake['rows']['row-'.$i]['customer_id']);
        }
        $version = $task->state_version;
        $dependencies->resume($principal, $task->id);
        $this->assertSame($version, $task->refresh()->state_version);
        $this->assertDatabaseMissing('sales', ['company_id' => $this->company->id]);
    }

    public function test_guided_conversation_asks_once_and_rejects_stale_and_unrelated_answers(): void
    {
        $task = $this->guidedRegister();
        DB::table('customer_groups')->insert(['company_id' => $this->company->id, 'name' => 'Retail', 'percentage' => 0, 'is_active' => true]);
        $url = '/ai/media/processing-tasks/'.$task->id.'/conversation';
        $view = $this->postJson($url)->assertOk()->assertJsonPath('question.type', 'shared')->json();
        $reply = ['revision' => $view['revision'], 'question_id' => $view['question']['id']];
        $this->postJson($url, $reply + ['answer' => 'post everything'])->assertUnprocessable();
        $next = $this->postJson($url, $reply + ['answer' => 'same customer'])->assertOk()
            ->assertJsonPath('question.type', 'masters')->assertJsonCount(9, 'missing')->json();
        $this->postJson($url, $reply + ['answer' => 'yes'])->assertConflict();
        $pending = $this->postJson($url, ['revision' => $next['revision'], 'question_id' => $next['question']['id'], 'answer' => 'Yes'])
            ->assertOk()->assertJsonPath('question.type', 'customer_details')->assertJsonCount(0, 'masters')->json();
        config(['erp_ai.quick_customer_companies' => [(string) $this->company->id]]);
        $pending = $this->postJson($url)->assertOk()->json();
        $pending = $this->postJson($url, ['revision' => $pending['revision'], 'question_id' => $pending['question']['id'],
            'answer' => 'stage minimal drafts now, complete later'])->assertOk()->assertJsonCount(9, 'masters')->json();
        $this->assertDatabaseMissing('customers', ['company_id' => $this->company->id]);
        $proposal = collect($pending['masters'])->firstWhere('preview.name', 'Nila Optical');
        $this->assertEqualsCanonicalizing([2, 7], $proposal['orders']);
        config(['ai_actions.execution_enabled' => true, 'ai_infrastructure.async_execution_enabled' => false]);
        $this->postJson('/ai/proposals/'.$proposal['id'].'/approve', ['expected_version' => 1])
            ->assertOk()->assertJsonPath('status', 'completed');
        $id = DB::table('customers')->where('company_id', $this->company->id)->sole()->id;
        $intake = $task->refresh()->result_ref_json['intake'];
        $this->assertCount(8, $intake['waiting']);
        $this->assertSame([$id, $id], array_column($intake['rows'], 'customer_id'));
        $this->postJson($url)->assertOk()->assertJsonPath('resolved', 2)->assertJsonPath('stage', 'customer_approval')->assertJsonPath('question', null)
            ->assertJsonPath('rows.row-1.customer_id', $id)->assertJsonPath('rows.row-6.customer_id', $id);
        config(['erp_ai.guided_companies' => []]);
        $this->postJson($url)->assertForbidden();
    }

    public function test_guided_lab_checks_resume_without_selecting_customer_or_repeating_confirmed_details(): void
    {
        $task = $this->guidedRegister(missingPower: true);
        config(['ai_business_knowledge.opticals_lab_enabled' => true]);
        $company = ['company_id' => $this->company->id, 'is_active' => true];
        \App\Models\Warehouse::forceCreate($company + ['branch_id' => $this->branchId, 'name' => 'Main', 'address' => 'Main']);
        $customer = \App\Models\Customer::forceCreate($company + ['name' => 'Nila Optical', 'phone_number' => '1234567890',
            'customer_group_id' => DB::table('customer_groups')->insertGetId(['company_id' => $this->company->id, 'name' => 'Retail', 'percentage' => 0, 'is_active' => true])]);
        $url = '/ai/media/processing-tasks/'.$task->id.'/conversation';
        $turn = fn ($view, $answer) => $this->postJson($url, ['answer' => $answer, 'revision' => $view['revision'],
            'question_id' => $view['question']['id']])->assertOk()->json();
        $view = $turn($this->postJson($url)->assertOk()->json(), 'Yes');
        $this->assertSame('extraction', $view['stage']);
        $this->assertSame('RE.sph', $view['question']['field']);
        $this->postJson($url, ['answer' => '2.00', 'revision' => $view['revision'],
            'question_id' => $view['question']['id']])->assertUnprocessable();
        $view = $turn($view, '-2.00');
        $this->assertSame(2, $view['resolved']);
        $view = $turn($view, 'defer');
        $view = $turn($view, 'stock');
        $view = $turn($view, now()->toDateString());
        $this->assertSame('RE.route', $view['question']['field']);
        $view = $turn($view, 'internal_lab');
        $this->assertSame('stock', $view['route']);
        $this->assertSame('internal_lab', $view['rows']['row-1']['route']);
        $this->assertSame('RE.product_id', $view['question']['field']);
        $view = $turn($view, 'custom');
        $this->assertSame('RE.qty', $view['question']['field']);
        $view = $turn($view, '1');
        $this->assertSame('row-6', $view['question']['key']);
        $this->assertSame($customer->id, $view['checks']['row-1']['input']['customer_id']);
        $this->assertSame('Nila Optical', $view['checks']['row-1']['preview']['customer_name']);
        $check = $view['checks']['row-1'];
        $prepare = ['mode' => 'prepare', 'confirmed' => true, 'check' => $check['check']] + $check['input'];
        $prepareUrl = '/ai/media/processing-tasks/'.$task->id.'/orders/1';
        $proposal = $this->postJson($prepareUrl, $prepare)->assertOk()->json('proposal.id');
        $this->postJson($prepareUrl, $prepare)->assertOk()->assertJsonPath('proposal.id', $proposal);
        $this->assertDatabaseMissing('optical_rx_jobs', ['company_id' => $this->company->id]);
        config(['ai_actions.execution_enabled' => true, 'ai_infrastructure.async_execution_enabled' => false]);
        $this->postJson('/ai/proposals/'.$proposal.'/approve', ['expected_version' => 1])->assertOk()
            ->assertJsonPath('status', 'completed');
        $result = $this->postJson($url)->assertOk()->assertJsonPath('transactions.row-1.receipt.erp_resource_type', 'optical_rx_batch')->json();
        $this->postJson($url, ['command' => 'cancel', 'revision' => $result['revision']])->assertOk()
            ->assertJsonPath('cancelled', true)->assertJsonPath('question', null)
            ->assertJsonPath('transactions.row-1.status', 'completed');
        $this->postJson($prepareUrl, $prepare)->assertConflict();
        $this->assertSame(1, DB::table('optical_rx_jobs')->where('company_id', $this->company->id)->count());
        $this->assertDatabaseMissing('sales', ['company_id' => $this->company->id]);
        Http::assertSentCount(1);
    }

    public function test_optical_orders_prepare_independently_and_recheck_stock_and_rates(): void
    {
        config()->set([
            'ai_actions.foundation_enabled' => true, 'ai_business_knowledge.opticals_enabled' => true,
            'ai_multimodal.allow_direct_sales_invoice' => true, 'compliance.enabled' => false,
        ]);
        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id, 'profile_key' => 'opticals', 'subtype' => 'lens_manufacturing',
            'settings_json' => '{}', 'updated_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = ['customer' => 'T Optix', 'type' => 'Hand code', 'qty' => '2pr', 'finish' => '65 thin', 'RE' => ['-2.00', '-0.50', '90', null]];
        $sheet = ['document_type' => 'lab_slip', 'orders' => [$order, $order, $order]];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($sheet)], 'finish_reason' => 'stop']]])]);
        $res = $this->actingAs($this->admin)->withSession($this->sess())->post('/ai/media/processing-tasks', [
            'file' => UploadedFile::fake()->createWithContent('batch.png', $this->validPngBytes()),
            'client_request_id' => (string) Str::uuid(),
        ], ['Accept' => 'application/json']);
        $res->assertStatus(202);
        $service = app(MediaProcessingTaskService::class);
        $task = $service->claimLease($res->json('processing_task_id'), 'worker-1');
        app(MediaProcessingOrchestrator::class)->process($task);
        $task->refresh();
        $this->assertSame('review_ready', $task->state);
        $url = '/ai/media/processing-tasks/'.$task->id.'/orders/';
        $company = ['company_id' => $this->company->id, 'is_active' => true];
        $context = new \App\Services\Platform\CompanyContext($this->company->id, $this->branchId, $this->fyId);
        $wh = \App\Models\Warehouse::forceCreate($company + ['branch_id' => $this->branchId, 'name' => 'Local', 'address' => 'Local']);
        $customer = \App\Models\Customer::forceCreate($company + ['customer_group_id' => DB::table('customer_groups')->insertGetId(['company_id' => $this->company->id, 'name' => 'Retail', 'percentage' => 0, 'is_active' => true]), 'name' => 'Test Optics', 'phone_number' => '9999991234']);
        $unit = \App\Models\Unit::forceCreate($company + ['unit_name' => 'Piece', 'unit_code' => 'PC'.uniqid()]);
        $category = \App\Models\Category::forceCreate($company + ['name' => 'Lens']);
        $product = \App\Models\Product::forceCreate($company + [
            'name' => 'Stock lens', 'code' => 'TT'.uniqid(), 'type' => 'standard', 'barcode_symbology' => 'C128',
            'unit_id' => $unit->id, 'sale_unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'category_id' => $category->id, 'price' => 450, 'cost' => 250, 'qty' => 0, 'alert_quantity' => 0,
        ]);
        $spec = ['sph' => '-2.00', 'cyl' => '-0.50', 'axis' => '90'];
        $lens = app(\App\Services\Optical\OpticalCatalogService::class)->registerIdentity($context, $product, $spec + ['lens_family' => 'KBF', 'lr' => 'R']);
        $input = [
            'mode' => 'check', 'customer' => 'Test Optics', 'remember' => true, 'extraction_id' => $task->extraction_id, 'date' => now()->toDateString(),
            'customer_id' => $customer->id, 'warehouse_id' => $wh->id,
            'eyes' => ['RE' => $spec + ['identity' => $lens->id, 'qty' => '1', 'query' => 'KBF']],
        ];
        $this->postJson($url.'0', ['extraction_id' => (string) Str::uuid()] + $input)->assertStatus(409);
        $this->postJson($url.'0', ['mode' => 'prepare'] + $input)->assertUnprocessable();
        config(['ai_business_knowledge.opticals_enabled' => false]);
        $this->postJson($url.'0', $input)->assertForbidden();
        config(['ai_business_knowledge.opticals_enabled' => true]);
        $wrong = $input;
        $wrong['eyes']['RE']['sph'] = '+2.00';
        $this->postJson($url.'0', $wrong)->assertOk()->assertJsonCount(0, 'choices.RE');

        $missing = $this->postJson($url.'0', $input)->assertOk()->json();
        $this->assertStringContainsString('Insufficient stock', implode(' ', $missing['questions']));
        app(\App\Services\Inventory\InventoryMovementService::class)->receive(new \App\Services\Inventory\StockMovementCommand(
            date: now()->toDateString(), lines: [new \App\Services\Inventory\StockLine(
                productId: $product->id, qty: 10, warehouseId: $wh->id, unitCost: 250, uomId: $unit->id,
            )], warehouseId: $wh->id, sourceType: 'opening_balance', sourceId: 1,
            idempotencyKey: 'open-'.uniqid(), userId: $this->admin->id, context: $context,
        ));
        $product->forceFill(['price' => 0])->save();
        $unpriced = $this->postJson($url.'0', $input)->assertOk()->json();
        $this->assertStringContainsString('No selling price', implode(' ', $unpriced['questions']));
        $agreed = $input;
        $agreed['eyes']['RE']['rate'] = '425';
        $this->assertSame(425.0, (float) $this->postJson($url.'0', $agreed)->assertOk()->json('preview.totals.grand_total'));
        $product->forceFill(['price' => 450])->save();
        $check = $this->postJson($url.'0', $input)->assertOk()->json();
        $this->assertSame([], $check['questions']);
        $this->assertEquals(2, $check['hints']['pairs']);
        $this->assertSame('65', $check['hints']['diameter']);
        $this->assertSame(450.0, (float) $check['preview']['totals']['grand_total']);
        $prepare = ['mode' => 'prepare', 'confirmed' => true, 'check' => $check['check']] + $input;
        $first = $this->postJson($url.'0', $prepare)->assertOk()->json('proposal.id');
        $this->assertNotEmpty($first);
        $this->postJson($url.'0', $prepare)->assertJsonPath('proposal.id', $first);
        $second = $this->postJson($url.'1', $input)->assertOk()->json();
        $product->forceFill(['price' => 470])->save();

        $this->postJson($url.'1', ['check' => $second['check']] + $prepare)->assertStatus(409);
        $second = $this->postJson($url.'1', $input)->assertOk()->json();
        $other = $this->postJson($url.'1', ['check' => $second['check']] + $prepare)->assertOk()->json('proposal.id');
        $this->assertNotSame($first, $other);
        $this->assertSame(2, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->where('status', 'pending')->count());
        $this->assertSame(0, DB::table('sales')->where('company_id', $this->company->id)->count());
        $this->postJson('/ai/proposals/'.$first.'/approve', ['expected_version' => 1])->assertUnprocessable();
        config(['ai_actions.execution_enabled' => false]);
        $this->postJson('/ai/proposals/'.$other.'/approve', ['expected_version' => 1])->assertOk();
        $this->assertDatabaseHas('ai_action_proposals', ['id' => $other, 'status' => 'approved']);
        $this->assertDatabaseHas('ai_action_proposals', ['id' => $first, 'status' => 'pending']);

        $alias = $input;
        unset($alias['customer'], $alias['eyes']['RE']['query']);
        $this->postJson($url.'2', $alias)->assertOk()->assertJsonPath('customers.0.prior_match', true)
            ->assertJsonPath('choices.RE.0.id', $lens->id);
        $plan = DB::table('discount_plans')->insertGetId($company + ['name' => 'Dealer']);
        $discount = DB::table('discounts')->insertGetId($company + [
            'name' => 'Dealer', 'applicable_for' => 'All', 'type' => 'percentage', 'value' => 10,
            'valid_from' => now()->subDay(), 'valid_till' => now()->addDay(), 'days' => now()->format('D'),
            'minimum_qty' => 1, 'maximum_qty' => 10,
        ]);
        $link = ['company_id' => $this->company->id, 'discount_plan_id' => $plan];
        DB::table('discount_plan_customers')->insert($link + ['customer_id' => $customer->id]);
        DB::table('discount_plan_discounts')->insert($link + ['discount_id' => $discount]);
        $this->postJson($url.'2', $input)->assertOk()->assertJsonMissingPath('preview')
            ->assertJsonPath('prices.RE.plan-'.$discount.'.amount', '423');
        $half = $input;
        $half['eyes']['RE']['qty'] = '0.5';
        $this->postJson($url.'2', $half)->assertOk()->assertJsonMissingPath('prices.RE.plan-'.$discount);
        $input['eyes']['RE']['price_source'] = 'plan-'.$discount;
        $this->assertEquals(423, $this->postJson($url.'2', $input)->assertOk()->json('preview.totals.grand_total'));

        $lab = ['route' => 'internal_lab', 'eyes' => [
            'RE' => $spec + ['query' => 'Custom', 'finish' => 'HMC', 'qty' => '1'],
            'LE' => $spec + ['query' => 'Custom', 'finish' => 'UC', 'qty' => '1'],
        ]] + $input;
        config(['ai_business_knowledge.opticals_lab_enabled' => false]);
        $this->postJson($url.'2', $lab)->assertForbidden();
        config(['ai_business_knowledge.opticals_lab_enabled' => true]);
        $preview = $this->postJson($url.'2', $lab)->assertOk()->assertJsonCount(2, 'preview.items')->json();
        $job = $this->postJson($url.'2', ['mode' => 'prepare', 'confirmed' => true, 'check' => $preview['check']] + $lab)
            ->assertOk()->json('proposal.id');
        $this->assertDatabaseCount('optical_rx_jobs', 0);
        $this->postJson('/ai/proposals/'.$job.'/approve', ['expected_version' => 1])->assertOk();
        config(['ai_actions.execution_enabled' => true]);
        $actor = app(\App\Ai\Services\AiPrincipalFactory::class)->createForUser($this->admin->id, $this->company->id, $this->branchId, $this->fyId);
        $executor = app(\App\Ai\Services\ApprovedActionExecutor::class);
        $executor->execute($actor, $job, 1);
        $executor->execute($actor, $job, 1);
        $this->assertDatabaseCount('optical_rx_jobs', 2);
        $this->assertDatabaseCount('optical_rx_batches', 1);
        $snapshot = $service->presentSnapshot($actor, $task->fresh())['result'];
        $this->assertSame('Completed', $snapshot['order_states']['row-2']);
        $this->assertSame('Approved', $snapshot['order_states']['row-1']);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_A15_A16_provider_429_schedules_delayed_retry_without_immediate_retry_storm(): void
    {
        $calls = 0;
        Http::fake([
            'integrate.api.nvidia.com/*' => function () use (&$calls) {
                $calls++;
                return Http::response(['error' => 'too_many_requests'], 429, ['Retry-After' => '45']);
            },
        ]);

        $file = UploadedFile::fake()->createWithContent('rate.png', $this->validPngBytes());
        $res = $this->actingAs($this->admin)->withSession($this->sess())
            ->post('/ai/media/processing-tasks', ['file' => $file, 'client_request_id' => (string) Str::uuid()], ['Accept' => 'application/json']);
        $res->assertStatus(202);
        $taskId = $res->json('processing_task_id');

        $tasks = app(MediaProcessingTaskService::class);
        $claimed = $tasks->claimLease($taskId, 'worker-1');
        app(MediaProcessingOrchestrator::class)->process($claimed);

        $this->assertSame(1, $calls, 'Worker immediate retries = 0 must not storm provider on 429.');
        $task = AiMediaProcessingTask::query()->findOrFail($taskId);
        $this->assertSame('retry_scheduled', $task->state);
        $this->assertSame(1, $task->rate_limit_deferrals);
        $this->assertNotNull($task->next_retry_at);
        $this->assertSame('retry_wait', $task->stages_json['extract']['state'] ?? null);
    }

    public function test_A17_A18_terminal_ssl_and_401_do_not_retry_and_preprocessing_metrics_are_recorded(): void
    {
        Http::fake([
            'integrate.api.nvidia.com/*' => function () {
                throw new ConnectionException('cURL error 60: SSL certificate problem');
            },
        ]);

        $file = UploadedFile::fake()->createWithContent('ssl.png', $this->validPngBytes());
        $res = $this->actingAs($this->admin)->withSession($this->sess())
            ->post('/ai/media/processing-tasks', ['file' => $file, 'client_request_id' => (string) Str::uuid()], ['Accept' => 'application/json']);
        $taskId = $res->json('processing_task_id');

        $claimed = app(MediaProcessingTaskService::class)->claimLease($taskId, 'worker-1');
        app(MediaProcessingOrchestrator::class)->process($claimed);

        $task = AiMediaProcessingTask::query()->findOrFail($taskId);
        $this->assertSame('failed', $task->state);
        $this->assertSame('PROVIDER_SSL_ERROR', $task->error_code);
        $this->assertFalse($task->is_retryable);

        $asset = AiMediaAsset::query()->findOrFail($task->media_id);
        $this->assertSame('lossless_png', $asset->preprocessing_metrics_json['format_strategy'] ?? null);
        $this->assertGreaterThan(0, (int) ($asset->preprocessing_metrics_json['encoding_ms'] ?? 0));
    }

    public function test_A19_expired_deadline_transitions_task_safely_and_reports_worker_health(): void
    {
        Http::fake();
        $file = UploadedFile::fake()->createWithContent('deadline.png', $this->validPngBytes());
        $res = $this->actingAs($this->admin)->withSession($this->sess())
            ->post('/ai/media/processing-tasks', ['file' => $file, 'client_request_id' => (string) Str::uuid()], ['Accept' => 'application/json']);
        $taskId = $res->json('processing_task_id');

        AiMediaProcessingTask::query()->where('id', $taskId)->update(['deadline_at' => now('UTC')->subMinutes(5)]);
        $summary = app(MediaTaskRecoveryService::class)->reconcile();

        $this->assertGreaterThanOrEqual(1, $summary['expired']);
        $task = AiMediaProcessingTask::query()->findOrFail($taskId);
        $this->assertSame('expired', $task->state);
        $this->assertTrue($task->is_retryable);
        Http::assertNothingSent();

        $poll = $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/ai/media/processing-tasks/{$taskId}");
        $poll->assertStatus(200);
        $this->assertArrayHasKey('worker_health', $poll->json());
    }
}

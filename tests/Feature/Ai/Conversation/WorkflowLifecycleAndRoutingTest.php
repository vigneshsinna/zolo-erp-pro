<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Conversation;

use App\Ai\Conversation\ActiveWorkflowTaskResolver;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\AiFeatureGate;
use App\Models\AiMediaAsset;
use App\Models\AiMediaExtraction;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 03 acceptance tests covering workflow lifecycle consistency and
 * routing precedence (W01–W07).
 */
final class WorkflowLifecycleAndRoutingTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private Company $otherCompany;
    private int $branchId;
    private int $branch2Id;
    private int $fyId;
    private int $fy2Id;
    private User $admin;
    private User $otherUser;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->company = Company::create([
            'legal_name' => 'P03 Textile Co',
            'code' => 'P03-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->branch2Id = $this->company->branches()->create(['name' => 'Annex', 'code' => 'ANX', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->fy2Id = $this->company->fiscalYears()->create([
            'name' => 'FY 2025-26', 'start_date' => '2025-04-01', 'end_date' => '2026-03-31', 'status' => 'open',
        ])->id;

        $this->otherCompany = Company::create([
            'legal_name' => 'P03 Foreign Co',
            'code' => 'P03F-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $otherBranch = $this->otherCompany->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->otherCompany->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ]);

        $this->admin = User::create([
            'name' => 'P03 Admin', 'email' => Str::uuid() . '@p03.test', 'phone' => '9300000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId],
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branch2Id],
        ]);

        $this->otherUser = User::create([
            'name' => 'P03 Other', 'email' => Str::uuid() . '@p03.test', 'phone' => '9300000002',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->otherCompany->users()->attach($this->otherUser->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->otherCompany->id, 'user_id' => $this->otherUser->id, 'branch_id' => $otherBranch,
        ]);

        $unit = Unit::forceCreate([
            'company_id' => $this->company->id, 'unit_code' => 'M' . strtoupper(Str::random(5)), 'unit_name' => 'Meter', 'is_active' => true,
        ]);
        $category = Category::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P03 Fabric', 'is_active' => true,
        ]);
        $warehouse = Warehouse::forceCreate([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'name' => 'P03 WH', 'address' => 'Erode', 'is_active' => true,
        ]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P03 Yarn Roll', 'code' => 'SKU-P03-' . strtoupper(Str::random(4)),
            'type' => 'standard', 'barcode_symbology' => 'code128', 'category_id' => $category->id,
            'cost' => 100, 'price' => 150, 'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'sale_unit_id' => $unit->id, 'is_active' => true, 'alert_quantity' => 50, 'qty' => 10,
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $this->product->id, 'warehouse_id' => $warehouse->id, 'qty' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.conversation_enabled' => true,
            'ai_actions.foundation_enabled' => true,
            'ai_multimodal.enabled' => true,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
        DB::table('ai_feature_settings')->where('company_id', $this->company->id)->update(['multimodal_enabled' => true]);

        $this->actingAs($this->admin)->withSession($this->sessionVars());
    }

    public function test_w01_show_low_stock_during_active_po_runs_deterministic_read_with_zero_model_calls(): void
    {
        [$threadId, $task] = $this->startPoDraft();
        $beforeSlots = DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('slots_json');
        $beforeRev = (int) DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('revision');

        // Without client_turn_id AND with client_turn_id
        foreach ([null, (string) Str::uuid()] as $turnId) {
            $payload = ['thread_id' => $threadId, 'message' => 'Show low stock'];
            if ($turnId !== null) {
                $payload['client_turn_id'] = $turnId;
            }
            $res = $this->postJson(route('ai.chat'), $payload)->assertOk();
            $res->assertJsonPath('interaction_type', 'deterministic_erp');
            $res->assertJsonPath('facts.0.tool', 'inventory.stock_summary.v1');
        }

        Http::assertNothingSent();
        $this->assertSame(0, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('request_count'));
        $this->assertSame(0, (int) DB::table('ai_model_invocations')->where('company_id', $this->company->id)->count());
        $this->assertSame($beforeRev, (int) DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('revision'));
        $this->assertSame($beforeSlots, DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('slots_json'));
    }

    public function test_w02_expired_cancelled_and_completed_tasks_do_not_restrict_fresh_copilot_turn(): void
    {
        $threadId = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $resolver = app(ActiveWorkflowTaskResolver::class);
        $principal = $this->principal();

        foreach ([
            ['status' => 'expired', 'expires_at' => now('UTC')->subMinutes(5)],
            ['status' => 'cancelled', 'expires_at' => now('UTC')->addHour()],
            ['status' => 'completed', 'expires_at' => now('UTC')->addHour()],
            ['status' => 'collecting', 'expires_at' => now('UTC')->subSecond()],
        ] as $row) {
            $this->insertTask($threadId, $row['status'], $row['expires_at']);
        }

        $this->assertFalse($resolver->hasActiveTask($principal, $threadId));
        $this->assertSame([], DB::transaction(fn () => $resolver->resolve($principal, $threadId)));

        // Active collecting task DOES restrict
        $this->insertTask($threadId, 'collecting', now('UTC')->addHour());
        $this->assertTrue($resolver->hasActiveTask($principal, $threadId));
    }

    public function test_w03_proposal_linked_to_invalid_terminal_state_matches_resolver_and_has_active_task(): void
    {
        $threadId = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $resolver = app(ActiveWorkflowTaskResolver::class);
        $principal = $this->principal();

        foreach (['cancelled', 'rejected', 'executed'] as $terminalStatus) {
            $proposalId = (string) Str::uuid();
            DB::table('ai_action_proposals')->insert([
                'id' => $proposalId,
                'actor_id' => $this->admin->id,
                'company_id' => $this->company->id,
                'branch_id' => $this->branchId,
                'financial_year_id' => $this->fyId,
                'thread_id' => $threadId,
                'action_type' => 'purchase_order.create.v1',
                'action_key' => 'purchase_order.create.v1',
                'action_title' => 'Purchase Order',
                'risk_tier' => 'medium',
                'version' => 1,
                'payload_json' => '{}',
                'preview_json' => '{}',
                'payload_hash' => hash('sha256', $proposalId),
                'source_state_hash' => hash('sha256', $proposalId . '_src'),
                'status' => $terminalStatus,
                'expires_at' => now('UTC')->addHour(),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->insertTask($threadId, 'proposal_created', now('UTC')->addHour(), $proposalId);

            $this->assertFalse($resolver->hasActiveTask($principal, $threadId), "Terminal proposal [{$terminalStatus}] must not stay active.");
            $this->assertSame([], DB::transaction(fn () => $resolver->resolve($principal, $threadId)));
        }

        // Pending proposal keeps task active in both paths
        $pendingId = (string) Str::uuid();
        DB::table('ai_action_proposals')->insert([
            'id' => $pendingId,
            'actor_id' => $this->admin->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'thread_id' => $threadId,
            'action_type' => 'purchase_order.create.v1',
            'action_key' => 'purchase_order.create.v1',
            'action_title' => 'Purchase Order',
            'risk_tier' => 'medium',
            'version' => 1,
            'payload_json' => '{}',
            'preview_json' => '{}',
            'payload_hash' => hash('sha256', $pendingId),
            'source_state_hash' => hash('sha256', $pendingId . '_src'),
            'status' => 'pending',
            'expires_at' => now('UTC')->addHour(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->insertTask($threadId, 'proposal_created', now('UTC')->addHour(), $pendingId);

        $this->assertTrue($resolver->hasActiveTask($principal, $threadId));
        $this->assertCount(1, DB::transaction(fn () => $resolver->resolve($principal, $threadId)));
    }

    public function test_w04_choice_reply_with_stale_revision_returns_409_and_does_not_patch(): void
    {
        Supplier::create([
            'company_id' => $this->company->id, 'name' => 'P03 Choice Supplier', 'phone_number' => '9300000099', 'is_active' => true,
        ]);
        [$threadId, $task] = $this->startPoDraft();
        $beforeSlots = DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('slots_json');
        $choice = collect($task['choices'] ?? [])->firstWhere('entity_type', 'supplier');
        $this->assertNotNull($choice);

        // Bump task revision so the client holds a stale expected_task_revision
        DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->increment('revision');

        $this->postJson(route('ai.chat'), [
            'thread_id' => $threadId,
            'active_task_id' => $task['task_id'],
            'expected_task_revision' => $task['task_revision'], // stale
            'client_turn_id' => (string) Str::uuid(),
            'message' => 'Select option',
            'choice_set_id' => $task['choice_set_id'],
            'choice_id' => $choice['choice_id'],
        ])->assertConflict();

        $this->assertSame($beforeSlots, DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('slots_json'));
        $this->assertSame($task['task_revision'] + 1, (int) DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('revision'));
    }

    public function test_w05_typed_product_lookup_vs_supplier_photo_preserve_context_rules(): void
    {
        // 1. Typed SKU lookup runs deterministically even inside an active PO thread
        [$threadId] = $this->startPoDraft();
        $skuRes = $this->postJson(route('ai.chat'), [
            'thread_id' => $threadId,
            'message' => $this->product->code,
        ])->assertOk();
        $skuRes->assertJsonPath('interaction_type', 'deterministic_erp');
        $skuRes->assertJsonPath('facts.0.tool', 'inventory.stock_summary.v1');
        Http::assertNothingSent();

        // 2. Supplier photo with mismatched extraction revision fails closed with 409
        $supplierThread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $supplierTask = $this->postJson(route('ai.chat'), [
            'thread_id' => $supplierThread,
            'message' => 'Create a supplier',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk()->json('workflow');

        $asset = AiMediaAsset::forceCreate([
            'id' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'actor_id' => $this->admin->id,
            'thread_id' => $supplierThread,
            'workflow_task_id' => $supplierTask['task_id'],
            'source_kind' => 'image',
            'original_file_name_sanitized' => 'card.png',
            'original_mime' => 'image/png',
            'canonical_mime' => 'image/png',
            'size_bytes' => 128,
            'sha256' => hash('sha256', 'fixture-card'),
            'private_disk' => 'ai_private',
            'private_key' => 'fixture/card.png',
            'state' => 'extracted',
            'expires_at' => now('UTC')->addHour(),
        ]);
        AiMediaExtraction::forceCreate([
            'id' => (string) Str::uuid(),
            'media_id' => $asset->id,
            'company_id' => $this->company->id,
            'revision' => 2,
            'model_provider' => 'fixture',
            'model_key' => 'fixture',
            'prompt_version' => 'v1',
            'extraction_schema_version' => 'v1',
            'extracted_json' => ['supplier_name' => 'Card Supplier Co'],
            'confirmation_status' => 'confirmed',
            'confirmed_by' => $this->admin->id,
            'confirmed_at' => now('UTC'),
        ]);

        // Stale revision -> 409 SUPPLIER_PHOTO_CHANGED
        $this->postJson(route('ai.chat'), [
            'thread_id' => $supplierThread,
            'active_task_id' => $supplierTask['task_id'],
            'expected_task_revision' => $supplierTask['task_revision'],
            'client_turn_id' => (string) Str::uuid(),
            'message' => 'Use confirmed supplier photo',
            'media_ids' => [$asset->id],
            'supplier_photo_revision' => 1,
        ])->assertConflict()->assertJsonPath('error_code', 'SUPPLIER_PHOTO_CHANGED');

        // Matching revision -> updates supplier draft in workflow with zero model calls
        $this->postJson(route('ai.chat'), [
            'thread_id' => $supplierThread,
            'active_task_id' => $supplierTask['task_id'],
            'expected_task_revision' => $supplierTask['task_revision'],
            'client_turn_id' => (string) Str::uuid(),
            'message' => 'Use confirmed supplier photo',
            'media_ids' => [$asset->id],
            'supplier_photo_revision' => 2,
        ])->assertOk()->assertJsonPath('interaction_type', 'workflow_continuation');
        Http::assertNothingSent();
    }

    public function test_w06_two_active_drafts_and_ambiguous_correction_asks_which_draft_without_mutation(): void
    {
        [$threadId, $task1] = $this->startPoDraft();
        $row = (array) DB::table('ai_workflow_tasks')->where('id', $task1['task_id'])->first();
        $task2Id = (string) Str::uuid();
        $row['id'] = $task2Id;
        DB::table('ai_workflow_tasks')->insert($row);

        $before1 = DB::table('ai_workflow_tasks')->where('id', $task1['task_id'])->value('slots_json');
        $before2 = DB::table('ai_workflow_tasks')->where('id', $task2Id)->value('slots_json');

        $res = $this->postJson(route('ai.chat'), [
            'thread_id' => $threadId,
            'message' => 'Change quantity to 10',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();

        $res->assertJsonPath('workflow.status', 'needs_input');
        $res->assertJsonCount(2, 'workflow.tasks');
        $this->assertStringContainsString('Which draft', (string) $res->json('message'));
        $this->assertSame($before1, DB::table('ai_workflow_tasks')->where('id', $task1['task_id'])->value('slots_json'));
        $this->assertSame($before2, DB::table('ai_workflow_tasks')->where('id', $task2Id)->value('slots_json'));
        Http::assertNothingSent();
    }

    public function test_w07_wrong_actor_tenant_branch_or_fy_cannot_access_or_mutate_task(): void
    {
        [$threadId, $task] = $this->startPoDraft();
        $beforeRev = (int) DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('revision');
        $resolver = app(ActiveWorkflowTaskResolver::class);

        $wrongScopes = [
            'branch' => new AiPrincipal($this->admin->id, $this->company->id, $this->branch2Id, $this->fyId),
            'fy' => new AiPrincipal($this->admin->id, $this->company->id, $this->branchId, $this->fy2Id),
            'company' => new AiPrincipal($this->otherUser->id, $this->otherCompany->id, $this->branchId, $this->fyId),
            'actor' => new AiPrincipal($this->otherUser->id, $this->company->id, $this->branchId, $this->fyId),
        ];

        foreach ($wrongScopes as $label => $foreignPrincipal) {
            $this->assertFalse($resolver->hasActiveTask($foreignPrincipal, $threadId), "Scope [{$label}] must not see foreign task.");
            $this->assertSame([], DB::transaction(fn () => $resolver->resolve($foreignPrincipal, $threadId)));
        }

        // Cross-branch HTTP request cannot read/mutate task in branch 1
        $this->withSession(['company_id' => $this->company->id, 'branch_id' => $this->branch2Id, 'financial_year_id' => $this->fyId])
            ->postJson(route('ai.chat'), [
                'thread_id' => $threadId,
                'active_task_id' => $task['task_id'],
                'expected_task_revision' => $task['task_revision'],
                'client_turn_id' => (string) Str::uuid(),
                'message' => 'Continue',
            ])->assertNotFound();

        $this->assertSame($beforeRev, (int) DB::table('ai_workflow_tasks')->where('id', $task['task_id'])->value('revision'));
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function startPoDraft(): array
    {
        $threadId = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $workflow = $this->postJson(route('ai.chat'), [
            'thread_id' => $threadId,
            'message' => 'Create a purchase order',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk()->json('workflow');

        return [$threadId, $workflow];
    }

    private function insertTask(string $threadId, string $status, mixed $expiresAt, ?string $linkedProposalId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('ai_workflow_tasks')->insert([
            'id' => $id,
            'thread_id' => $threadId,
            'actor_id' => $this->admin->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'mode' => 'company',
            'action_key' => 'purchase_order.create.v1',
            'status' => $status,
            'revision' => 1,
            'slots_json' => '{}',
            'resolution_json' => '{}',
            'issues_json' => '[]',
            'linked_proposal_id' => $linkedProposalId,
            'expires_at' => $expiresAt,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        return $id;
    }

    private function principal(): AiPrincipal
    {
        return new AiPrincipal($this->admin->id, $this->company->id, $this->branchId, $this->fyId);
    }

    private function sessionVars(): array
    {
        return ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
    }
}

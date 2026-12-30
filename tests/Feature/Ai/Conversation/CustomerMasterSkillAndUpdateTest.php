<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Conversation;

use App\Ai\Adapters\CustomerUpdatePreviewAdapter;
use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Multimodal\Services\MediaProcessingOrchestrator;
use App\Ai\Multimodal\Services\MediaProcessingTaskService;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Skills\CustomerMasterSkill;
use App\Ai\Skills\RuntimeSkillRegistry;
use App\Models\AiMediaProcessingTask;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Services\Platform\CompanyContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

final class CustomerMasterSkillAndUpdateTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private $branch;
    private $fy;
    private User $admin;
    private User $noEditUser;
    private int $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('ai_private');
        Storage::fake('local');

        $this->company = Company::create([
            'legal_name' => 'Lenz Skill Test Pvt Ltd',
            'code' => 'LST-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $this->branch = $this->company->branches()->create([
            'name' => 'Main Branch',
            'code' => 'MAIN',
            'is_active' => true,
        ]);
        $this->fy = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ]);
        $this->groupId = (int) DB::table('customer_groups')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'General',
            'percentage' => '0',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id,
            'profile_key' => 'opticals',
            'subtype' => 'lens_manufacturing',
            'settings_json' => '{}',
            'updated_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->admin = $this->makeUser(['ai.use', 'ai.action.approve', 'customers-index', 'customers-add', 'customers-edit', 'sales-add', 'sales-index', 'products-index', 'warehouse'], true);
        $this->noEditUser = $this->makeUser(['ai.use', 'customers-index', 'customers-add'], false);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.read_only' => false,
            'erp_ai.conversation_enabled' => true,
            'erp_ai.guided_workflows' => true,
            'erp_ai.guided_companies' => [(string) $this->company->id],
            'ai_actions.foundation_enabled' => true,
            'ai_actions.execution_enabled' => true,
            'ai_business_knowledge.enabled' => true,
            'ai_business_knowledge.semantic_enabled' => true,
            'ai_business_knowledge.planner_enabled' => true,
            'ai_business_knowledge.opticals_enabled' => true,
            'ai_multimodal.enabled' => true,
            'ai_multimodal.provider' => 'nvidia',
            'ai_multimodal.model' => 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning',
            'ai_multimodal.allow_direct_sales_invoice' => true,
            'ai_multimodal.async.enabled' => true,
            'ai_multimodal.async.queue_connection' => 'ai_media_database',
            'ai_multimodal.async.queue_name' => 'ai-perception',
            'ai_multimodal.async.provider_immediate_retries' => 0,
            'queue.connections.ai_media_database.driver' => 'database',
            'queue.connections.ai_media_database.retry_after' => 240,
            'ai_multimodal.storage.disk' => 'ai_private',
            'ai.providers.nvidia.key' => 'nvapi-skill-test-key',
        ]);

        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false, [
            'multimodal_enabled' => true,
            'daily_token_limit' => 500000,
        ]);
        Http::preventStrayRequests();
    }

    private function makeUser(array $perms, bool $isAdmin = true): User
    {
        $role = Role::firstOrCreate(['name' => 'Role-' . Str::random(8), 'guard_name' => 'web', 'is_active' => true]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
            $role->givePermissionTo($p);
        }

        $user = User::create([
            'name' => 'Skill User ' . Str::random(4),
            'email' => 'skill-' . Str::uuid() . '@example.test',
            'phone' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('secret123'),
            'role_id' => $isAdmin ? 1 : $role->id,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->company->users()->attach($user->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'branch_id' => $this->branch->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function sess(): array
    {
        return [
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'financial_year_id' => $this->fy->id,
        ];
    }

    private function validPngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function fakeDialogue(array $turns): void
    {
        $responses = [];
        foreach ($turns as $turn) {
            $ops = [];
            foreach ($turn as $field => $value) {
                $ops[] = ['type' => $field === 'stage' ? 'stage_proposal' : 'update_draft_fields',
                    'field' => $field === 'stage' ? '' : $field, 'row' => 0, 'value' => $value];
            }
            $responses[] = ['intent' => 'draft', 'target' => 'tasks1', 'language' => 'en', 'question' => '', 'operations' => $ops];
        }
        \App\Ai\Conversation\WorkflowDialogueAgent::fake($responses);
    }

    public function test_customer_master_skill_and_update_capability_are_registered_in_catalog(): void
    {
        $skill = app(RuntimeSkillRegistry::class)->get(CustomerMasterSkill::SKILL_ID);
        $this->assertSame(['setup.customer.create.v1', 'setup.customer.update.v1'], $skill->candidateKeys);
        $this->assertSame(['prepare'], $skill->operations);

        $desc = app(CapabilityCatalog::class)->find('setup.customer.update.v1', 'prepare');
        $this->assertNotNull($desc);
        $this->assertTrue($desc->requiresHumanApproval);
        $this->assertContains('customers-edit', $desc->permissions);
    }

    public function test_customer_creation_interview_collects_all_erp_sections_and_persists_them(): void
    {
        $this->actingAs($this->admin)->withSession($this->sess());
        $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');

        $t1 = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'Create a customer named Lensmax Peroorkada',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();
        $t1->assertJsonPath('workflow.skill.id', CustomerMasterSkill::SKILL_ID);
        $this->assertStringContainsString('customer group', strtolower($t1->json('workflow.message')));
        $this->fakeDialogue([
            ['customer_group_id' => 'General', 'phone_number' => '9876543210', 'wa_number' => '9876543211', 'email' => 'shop@lensmax.test'],
            ['address' => 'MG Road', 'city' => 'Trivandrum', 'state' => 'Kerala', 'postal_code' => '695005'],
            ['credit_limit' => '50000', 'credit_days' => '30', 'search_alias' => 'LMAX-PRK'],
        ]);

        $t2 = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'General group, phone 9876543210, whatsapp 9876543211, email shop@lensmax.test',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();
        $t2->assertJsonPath('workflow.can_prepare_proposal', true);

        $t3 = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'address MG Road, city Trivandrum, state Kerala, postal code 695005, unregistered',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();
        $t3->assertJsonPath('workflow.can_prepare_proposal', true);

        $t4 = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'credit limit 50000, credit days 30, search alias LMAX-PRK',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();
        $t4->assertJsonPath('workflow.can_prepare_proposal', true);

        $preview = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'preview customer',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();
        $preview->assertJsonPath('workflow.status', 'proposal_created');
        $proposalId = $preview->json('workflow.proposal_id');

        $this->assertDatabaseMissing('customers', ['company_id' => $this->company->id, 'name' => 'Lensmax Peroorkada']);

        $this->postJson(route('api.v1.ai.proposals.approve', $proposalId), ['expected_version' => 1])
            ->assertOk()->assertJsonPath('status', 'completed');

        $customer = Customer::where('company_id', $this->company->id)->where('name', 'Lensmax Peroorkada')->first();
        $this->assertNotNull($customer);
        $this->assertSame('9876543210', $customer->phone_number);
        $this->assertSame('9876543211', $customer->wa_number);
        $this->assertSame('shop@lensmax.test', $customer->email);
        $this->assertSame('MG Road', $customer->address);
        $this->assertSame('Trivandrum', $customer->city);
        $this->assertSame('Kerala', $customer->state);
        $this->assertSame('695005', $customer->postal_code);
        $this->assertEquals(50000.0, (float) $customer->credit_limit);
        $this->assertSame(30, (int) $customer->credit_days);
        $this->assertSame('LMAX-PRK', $customer->search_alias);
        Http::assertNothingSent();
    }

    public function test_pending_batch_customer_rename_via_chat_and_complete_details_via_update_master(): void
    {
        $this->actingAs($this->admin)->withSession($this->sess());
        $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');

        $sheet = ['document_type' => 'lab_slip', 'orders' => [
            ['customer' => 'lensman peroorkada', 'no' => '1', 'type' => 'KBF', 'finish' => 'HMC', 'qty' => '1', 'RE' => ['-2.00', '-0.50', '90', null]],
        ]];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($sheet)], 'finish_reason' => 'stop']]])]);

        $res = $this->post('/ai/media/processing-tasks', [
            'file' => UploadedFile::fake()->createWithContent('batch.png', $this->validPngBytes()),
            'thread_id' => $thread,
            'companion_text' => 'Process these orders',
            'client_request_id' => (string) Str::uuid(),
        ], ['Accept' => 'application/json']);
        $this->assertSame(202, $res->status(), $res->getContent());

        $task = app(MediaProcessingTaskService::class)->claimLease($res->json('processing_task_id'), 'worker-cust');
        app(MediaProcessingOrchestrator::class)->process($task);
        $task->refresh();

        $view = $this->postJson("/ai/media/processing-tasks/{$task->id}/conversation", [])->assertOk()->json();
        $staged = $this->postJson("/ai/media/processing-tasks/{$task->id}/conversation", [
            'answer' => 'Yes',
            'revision' => $view['revision'],
            'question_id' => $view['question']['id'],
        ])->assertOk()->json();
        $this->assertEmpty($staged['masters']);
        $this->assertEqualsCanonicalizing([
            'phone_number', 'wa_number', 'email', 'tax_no',
            'address', 'city', 'state', 'postal_code', 'credit_limit', 'credit_days',
        ], $staged['missing_customers'][0]['readiness']['missing_required']);
        $depKey = $staged['missing_customers'][0]['key'];
        $staged = $this->postJson("/ai/media/processing-tasks/{$task->id}/conversation", [
            'command' => 'update_master',
            'revision' => $staged['revision'],
            'dependency_key' => $depKey,
            'fields' => [
                'phone_number' => '9876543210',
                'wa_number' => '9876543210',
                'email' => 'lensman@example.test',
                'gst_registration_type' => 'unregistered',
                'address' => '12 Main Road',
                'city' => 'Trivandrum',
                'state' => 'Kerala',
                'postal_code' => '695005',
                'country' => 'India',
                'credit_limit' => '0',
                'credit_days' => '0',
            ],
        ])->assertOk()->json();
        $oldProposalId = $staged['masters'][0]['id'];
        $depKey = $staged['masters'][0]['dependency_key'];
        $this->assertSame('9876543210', $staged['masters'][0]['preview']['phone_number']);
        \App\Ai\Conversation\WorkflowDialogueAgent::fake([[
            'intent' => 'draft', 'target' => 'batches1', 'question' => '', 'language' => 'en',
            'operations' => [['type' => 'update_draft_fields', 'field' => 'name', 'value' => 'Lensmax peroorkada', 'row' => 1]],
        ]]);

        // Natural chat rename inside same thread replaces stale pending proposal without ERP write.
        $chatRes = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'customer name is wrong for lensman peroorkada, it should be changed to Lensmax peroorkada',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk()->json();

        $this->assertSame($task->id, $chatRes['workflow']['batch_task_id']);
        $this->assertSame('cancelled', DB::table('ai_action_proposals')->where('id', $oldProposalId)->value('status'));
        $this->assertDatabaseMissing('customers', ['company_id' => $this->company->id, 'name' => 'Lensmax peroorkada']);

        // The existing scoped update command remains compatible with conversational corrections.
        $afterChat = $this->postJson("/ai/media/processing-tasks/{$task->id}/conversation", [])->assertOk()->json();
        $completed = $this->postJson("/ai/media/processing-tasks/{$task->id}/conversation", [
            'command' => 'update_master',
            'revision' => $afterChat['revision'],
            'dependency_key' => $depKey,
            'fields' => [
                'phone_number' => '9876500111',
                'city' => 'Trivandrum',
                'state' => 'Kerala',
                'credit_days' => '15',
            ],
        ])->assertOk()->json();

        $master = collect($completed['masters'])->firstWhere('dependency_key', $depKey);
        $this->assertSame('Lensmax peroorkada', $master['preview']['name']);
        $this->assertSame('9876500111', $master['preview']['phone_number']);
        $this->assertSame(15, $master['preview']['credit_days']);

        $this->postJson(route('api.v1.ai.proposals.approve', $master['id']), ['expected_version' => 1])
            ->assertOk()->assertJsonPath('status', 'completed');

        $created = Customer::where('company_id', $this->company->id)->where('name', 'Lensmax peroorkada')->first();
        $this->assertNotNull($created);
        $this->assertSame('9876500111', $created->phone_number);
        $this->assertSame('Trivandrum', $created->city);
        $this->assertSame(15, (int) $created->credit_days);
    }

    public function test_existing_customer_rename_and_completion_via_chat_uses_governed_update_action(): void
    {
        $customer = Customer::forceCreate([
            'company_id' => $this->company->id,
            'customer_group_id' => $this->groupId,
            'name' => 'lensman peroorkada',
            'phone_number' => '',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->withSession($this->sess());
        $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');

        $res = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'customer name is wrong for lensman peroorkada, it should be changed to Lensmax peroorkada',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();

        $res->assertJsonPath('workflow.action_key', 'setup.customer.update.v1');
        $res->assertJsonPath('workflow.status', 'proposal_created');
        $this->assertStringContainsString('Phone Number', $res->json('workflow.message'));
        $firstProposalId = $res->json('workflow.proposal_id');

        // Zero DB write before explicit approval.
        $this->assertSame('lensman peroorkada', $customer->fresh()->name);

        // User adds missing contact & location details before approving; stale proposal is rejected.
        $this->fakeDialogue([['phone_number' => '9876543210', 'city' => 'Trivandrum', 'state' => 'Kerala', 'stage' => '']]);
        $enriched = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'phone 9876543210, city Trivandrum, state Kerala, prepare for review',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();
        $enriched->assertJsonPath('workflow.status', 'proposal_created');
        $secondProposalId = $enriched->json('workflow.proposal_id');
        $this->assertSame($firstProposalId, $secondProposalId);
        $this->assertSame(2, $enriched->json('workflow.version'));
        $this->postJson(route('api.v1.ai.proposals.approve', $firstProposalId), ['expected_version' => 1])->assertStatus(422);

        $this->postJson(route('api.v1.ai.proposals.approve', $secondProposalId), ['expected_version' => 2])
            ->assertOk()->assertJsonPath('status', 'completed');

        $customer->refresh();
        $this->assertSame('Lensmax peroorkada', $customer->name);
        $this->assertSame('9876543210', $customer->phone_number);
        $this->assertSame('Trivandrum', $customer->city);
        $this->assertSame('Kerala', $customer->state);
        Http::assertNothingSent();
    }

    public function test_update_customer_enforces_permission_tenant_isolation_duplicate_and_stale_hash(): void
    {
        $foreignCompany = Company::create([
            'legal_name' => 'Other Corp',
            'code' => 'OTH-' . Str::random(5),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $foreignCustomer = Customer::forceCreate([
            'company_id' => $foreignCompany->id,
            'customer_group_id' => $this->groupId,
            'name' => 'Foreign Optical',
            'phone_number' => '',
            'is_active' => true,
        ]);
        $c1 = Customer::forceCreate([
            'company_id' => $this->company->id,
            'customer_group_id' => $this->groupId,
            'name' => 'Existing One',
            'phone_number' => '',
            'is_active' => true,
        ]);
        $c2 = Customer::forceCreate([
            'company_id' => $this->company->id,
            'customer_group_id' => $this->groupId,
            'name' => 'Existing Two',
            'phone_number' => '',
            'is_active' => true,
        ]);

        // 1. User without customers-edit cannot stage setup.customer.update.v1.
        $this->actingAs($this->noEditUser)->withSession($this->sess());
        $this->postJson('/api/v1/ai/proposals', [
            'action_key' => 'setup.customer.update.v1',
            'slots' => ['customer_id' => $c1->id, 'name' => 'Renamed'],
        ], [
            'X-Company-Id' => (string) $this->company->id,
            'X-Branch-Id' => (string) $this->branch->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ])->assertStatus(403);

        // 2. Cross-company customer_id rejected 422.
        $this->actingAs($this->admin)->withSession($this->sess());
        $headers = [
            'X-Company-Id' => (string) $this->company->id,
            'X-Branch-Id' => (string) $this->branch->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ];
        $this->postJson('/api/v1/ai/proposals', [
            'action_key' => 'setup.customer.update.v1',
            'slots' => ['customer_id' => $foreignCustomer->id, 'name' => 'Hijacked'],
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['customer_id']);

        // 3. Duplicate active customer name collision rejected 422.
        $this->postJson('/api/v1/ai/proposals', [
            'action_key' => 'setup.customer.update.v1',
            'slots' => ['customer_id' => $c1->id, 'name' => $c2->name],
        ], $headers)->assertStatus(422)->assertJsonValidationErrors(['name']);

        // 4. Stale sourceStateHash fails closed on execution.
        $prop = $this->postJson('/api/v1/ai/proposals', [
            'action_key' => 'setup.customer.update.v1',
            'slots' => ['customer_id' => $c1->id, 'phone_number' => '9999988888'],
        ], $headers)->assertCreated()->json('proposal.id');

        $c1->update(['phone_number' => '7777766666']);
        $this->assertNotSame(
            DB::table('ai_action_proposals')->where('id', $prop)->value('source_state_hash'),
            CustomerUpdatePreviewAdapter::computeSourceStateHash(
                new CompanyContext($this->company->id, $this->branch->id, $this->fy->id),
                $c1->fresh()
            )
        );
        $this->postJson("/api/v1/ai/proposals/{$prop}/approve", ['expected_version' => 1], $headers)
            ->assertStatus(422);
        $this->assertSame('7777766666', $c1->fresh()->phone_number);
    }

    public function test_gemini_dialogue_options_polite_rename_and_linked_batch_customer_pivot(): void
    {
        config(['ai_multimodal.gemini.thinking_level' => 'minimal']);
        $agent = new \App\Ai\Conversation\WorkflowDialogueAgent(
            new \App\Ai\DTOs\AiPrincipal($this->admin->id, $this->company->id, $this->branch->id, $this->fy->id),
            new \App\Ai\Planning\AgentBudget(),
        );
        $this->assertSame(
            ['thinking_level' => 'low', 'temperature' => 0.0],
            $agent->providerOptions(\Laravel\Ai\Enums\Lab::Gemini)
        );
        $this->assertSame([], $agent->providerOptions(\Laravel\Ai\Enums\Lab::OpenAI));

        $parsed = app(CustomerMasterSkill::class)->parseCorrectionIntent(
            'Can you change the customer name of lensman peroorkada to lensmax peroorkada?'
        );
        $this->assertNotNull($parsed);
        $this->assertSame('lensman peroorkada', $parsed['target_name']);
        $this->assertSame(['name' => 'lensmax peroorkada'], $parsed['changes']);

        $customer = Customer::forceCreate([
            'company_id' => $this->company->id,
            'customer_group_id' => $this->groupId,
            'name' => 'lensman peroorkada',
            'phone_number' => '9876543210',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->withSession($this->sess());
        $thread = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');

        $sheet = ['document_type' => 'lab_slip', 'orders' => [
            ['customer' => 'lensman peroorkada', 'no' => '1', 'type' => 'KBF', 'finish' => 'HMC', 'qty' => '1', 'RE' => ['-2.00', '-0.50', '90', null]],
        ]];
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($sheet)], 'finish_reason' => 'stop']]])]);

        $res = $this->post('/ai/media/processing-tasks', [
            'file' => UploadedFile::fake()->createWithContent('linked.png', $this->validPngBytes()),
            'thread_id' => $thread,
            'companion_text' => 'Process these orders',
            'client_request_id' => (string) Str::uuid(),
        ], ['Accept' => 'application/json'])->assertStatus(202);

        $task = app(MediaProcessingTaskService::class)->claimLease($res->json('processing_task_id'), 'worker-linked');
        app(MediaProcessingOrchestrator::class)->process($task);
        $task->refresh();

        // Trigger auto-match binding so row 1 is linked to existing Customer #id.
        $view = $this->postJson("/ai/media/processing-tasks/{$task->id}/conversation", [])->assertOk()->json();
        $this->assertSame($customer->id, $view['rows']['row-0']['customer_id']);

        \App\Ai\Conversation\WorkflowDialogueAgent::fake([])->preventStrayPrompts();

        $chat = $this->postJson(route('ai.chat'), [
            'thread_id' => $thread,
            'message' => 'Can you change the customer name of lensman peroorkada to lensmax peroorkada?',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertOk();

        $chat->assertJsonPath('workflow.action_key', 'setup.customer.update.v1')
            ->assertJsonPath('workflow.status', 'proposal_created');
        $this->assertStringContainsString('lensmax peroorkada', $chat->json('message'));
        $this->assertDatabaseHas('ai_action_proposals', ['id' => $chat->json('workflow.proposal_id'),
            'action_key' => 'setup.customer.update.v1', 'status' => 'pending']);
        $this->assertSame('lensman peroorkada', $customer->fresh()->name);
    }
}

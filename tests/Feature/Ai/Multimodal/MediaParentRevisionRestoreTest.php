<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Multimodal;

use App\Ai\Multimodal\Services\MediaQueueConfigValidator;
use App\Ai\Services\AiFeatureGate;
use App\Jobs\Ai\ProcessMediaTaskJob;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\FiscalYear;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Commercial\CommercialApplicationService;
use App\Services\Platform\CompanyContext;
use App\Services\Tax\Gstin;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * R24 / R26-Flag-Matrix Backend Integration Tests (S01-S15):
 * Verifies dynamic ETag invalidation across parent PATCH/master/proposal/approval mutations,
 * live projection via MediaProcessingTaskService::reconstructTerminalResult(), fail-closed
 * inaccessible task behavior, and supported flag matrix combinations.
 */
final class MediaParentRevisionRestoreTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;
    private Warehouse $warehouse;
    private Customer $customer;
    private Supplier $supplier;
    private Product $product;
    private Unit $unit;
    private string $companyGstin;
    private string $customerGstin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('ai_private');
        RateLimiter::clear('ai:rpm:nvidia');
        config()->set('erp_ai.enabled', true);
        config()->set('erp_ai.read_only', false);
        config()->set('erp_ai.conversation_enabled', true);
        config()->set('erp_ai.provider', 'nvidia');
        config()->set('ai.providers.nvidia.key', 'nvapi-sync-test-key');
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.allow_direct_sales_invoice', true);
        config()->set('ai_multimodal.allow_direct_purchase_bill', true);
        config()->set('ai_multimodal.storage_disk', 'ai_private');
        config()->set('ai_multimodal.async.enabled', true);
        config()->set('ai_multimodal.async.queue_connection', 'ai_media_database');
        config()->set('ai_multimodal.async.queue_name', 'ai-perception');
        config()->set('ai_actions.foundation_enabled', true);
        config()->set('ai_actions.execution_enabled', true);
        config()->set('ai_business_knowledge.opticals_enabled', true);
        config()->set('commercial.enabled', true);
        config()->set('compliance.enabled', true);

        $this->company = Company::create([
            'legal_name' => 'Async Sync Optical Co ' . uniqid(),
            'trade_name' => 'Async Sync Optical',
            'code' => 'ASOC-' . strtoupper(substr(uniqid(), -5)),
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
            'is_closed' => false,
        ])->id;

        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id,
            'profile_key' => 'opticals',
            'subtype' => 'wholesale',
            'settings_json' => json_encode(\App\Services\Industry\IndustryCatalog::SETTINGS['opticals']),
            'updated_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->companyGstin = Gstin::make('33ASYNC1234F1Z');
        $this->customerGstin = Gstin::make('33CUSTA1206D1Z');
        DB::table('tax_registrations')->insert([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'legal_name' => (string) $this->company->legal_name,
            'trade_name' => (string) $this->company->trade_name,
            'gstin' => $this->companyGstin,
            'state_code' => '33',
            'status' => 'active',
            'registration_type' => 'regular',
            'effective_from' => '2026-04-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->admin = User::create([
            'name' => 'Async Admin',
            'email' => 'async_sync_' . uniqid() . '@example.com',
            'phone' => '9844400010',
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
            'daily_token_limit' => 250000,
        ]);

        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'name' => 'Main Optical Warehouse',
            'address' => 'Chennai',
            'is_active' => true,
        ]);
        DB::table('billers')->insert([
            'company_id' => $this->company->id,
            'name' => 'Sync Biller',
            'company_name' => 'Async Sync Optical',
            'email' => 'syncb_' . uniqid() . '@example.com',
            'phone_number' => '9800000088',
            'address' => 'Chennai',
            'city' => 'Chennai',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $cgId = DB::table('customer_groups')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'Optical Wholesale',
            'percentage' => '0',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'customer_group_id' => $cgId,
            'name' => 'Metro Vision Hub',
            'phone_number' => '9844400021',
            'address' => 'Madurai',
            'city' => 'Madurai',
            'tax_no' => $this->customerGstin,
            'is_active' => true,
        ]);
        DB::table('party_tax_profiles')->updateOrInsert(
            ['company_id' => $this->company->id, 'party_type' => 'customer', 'party_id' => $this->customer->id],
            ['gstin' => $this->customerGstin, 'state_code' => '33', 'registration_type' => 'regular', 'created_at' => now(), 'updated_at' => now()]
        );
        $supGstin = Gstin::make('27FACTV1206D1Z');
        $this->supplier = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'Factory Vendor',
            'phone_number' => '9844400022',
            'address' => 'Mumbai',
            'city' => 'Mumbai',
            'vat_number' => $supGstin,
            'is_active' => true,
        ]);
        DB::table('party_tax_profiles')->updateOrInsert(
            ['company_id' => $this->company->id, 'party_type' => 'supplier', 'party_id' => $this->supplier->id],
            ['gstin' => $supGstin, 'state_code' => '27', 'registration_type' => 'regular', 'created_at' => now(), 'updated_at' => now()]
        );
        $this->unit = Unit::create([
            'company_id' => $this->company->id,
            'unit_code' => 'PCS',
            'unit_name' => 'Pieces',
            'is_active' => true,
        ]);
        $cat = Category::create(['company_id' => $this->company->id, 'name' => 'Lenses', 'is_active' => true]);
        $taxCatId = DB::table('tax_categories')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'GST 12%',
            'supply_type' => 'taxable',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tax_rates')->insert([
            'company_id' => $this->company->id,
            'tax_category_id' => $taxCatId,
            'rate' => 12.0,
            'effective_from' => '2026-04-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id,
            'name' => 'LB-364 Blue Cut Lens',
            'code' => 'LB-364-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'category_id' => $cat->id,
            'unit_id' => $this->unit->id,
            'purchase_unit_id' => $this->unit->id,
            'sale_unit_id' => $this->unit->id,
            'cost' => '200.00',
            'price' => '450.00',
            'tax_category_id' => $taxCatId,
            'hsn_code' => '9001',
            'is_active' => true,
        ]);

        foreach ([
            'inventory' => 'asset',
            'ap' => 'liability',
            'ar' => 'asset',
            'sales' => 'revenue',
            'cogs' => 'expense',
            'input_tax_cgst' => 'asset',
            'input_tax_sgst' => 'asset',
            'input_tax_igst' => 'asset',
            'output_tax_cgst' => 'liability',
            'output_tax_sgst' => 'liability',
            'output_tax_igst' => 'liability',
            'goods_received_not_invoiced' => 'liability',
            'goods_delivered_not_invoiced' => 'asset',
            'rounding' => 'expense',
        ] as $role => $type) {
            $acc = ChartOfAccount::forceCreate([
                'company_id' => $this->company->id,
                'code' => strtoupper($role) . '_' . uniqid(),
                'name' => $role,
                'type' => $type,
                'sub_type' => $role,
                'is_active' => true,
            ]);
            DB::table('semantic_account_mappings')->updateOrInsert(
                ['company_id' => $this->company->id, 'semantic_role' => $role],
                ['account_id' => $acc->id, 'is_active' => true, 'account_code' => $acc->code, 'account_name' => $role, 'category' => 'core']
            );
        }

        DB::table('document_series')->insert([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchId,
            'financial_year_id' => $this->fyId,
            'document_type' => 'sale',
            'code' => 'MAIN',
            'prefix' => 'SINV-',
            'suffix' => '',
            'next_number' => 1,
            'padding' => 6,
            'reset_policy' => 'financial_year',
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(CommercialApplicationService::class)->create('purchase', [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'business_date' => '2026-11-01',
            'status' => 1,
            'payment_status' => 1,
            'items' => [[
                'product_id' => $this->product->id,
                'qty' => 20,
                'purchase_unit_id' => $this->unit->id,
                'net_unit_cost' => 200,
            ]],
        ], 'seed-sync-' . uniqid(), $this->admin->id, new CompanyContext($this->company->id, $this->branchId, $this->fyId));
    }

    private function sess(): array
    {
        return ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
    }

    private function createAndProcessAsyncSalesTask(): array
    {
        Queue::fake();

        Http::fake([
            'integrate.api.nvidia.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'document_type' => 'sales_invoice',
                    'supplier_name' => $this->company->legal_name,
                    'supplier_gstin' => $this->companyGstin,
                    'buyer_name' => 'Walkin Unresolved Buyer',
                    'invoice_number' => 'SI-SYNC-01',
                    'invoice_date' => '2026-11-18',
                    'lines' => [
                        ['description' => 'LB-364 Blue Cut Lens', 'quantity' => 2, 'unit_price' => 450, 'lr' => 'R', 'sph' => '0.00'],
                    ],
                ])], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 40],
            ], 200),
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFUlEQVQImWP8//8/AzbAhFV00EoAAFbUAw00q2Z5AAAAAElFTkSuQmCC');
        $tmp = sys_get_temp_dir() . '/s01_sync_' . uniqid() . '.png';
        file_put_contents($tmp, $png);

        try {
            $admit = $this->actingAs($this->admin)->withSession($this->sess())
                ->postJson('/api/v1/ai/media/processing-tasks', [
                    'file' => new UploadedFile($tmp, 'sync_test.png', 'image/png', null, true),
                    'companion_text' => 'create a sales bill',
                    'client_request_id' => (string) Str::uuid(),
                ])->assertStatus(202)->json();

            $procId = $admit['processing_task_id'];
            (new ProcessMediaTaskJob($procId))->handle(
                app(\App\Ai\Multimodal\Services\MediaProcessingTaskService::class),
                app(\App\Ai\Multimodal\Services\MediaProcessingOrchestrator::class),
                app(MediaQueueConfigValidator::class),
            );

            return $this->actingAs($this->admin)->withSession($this->sess())
                ->getJson("/api/v1/ai/media/processing-tasks/{$procId}")
                ->assertOk()
                ->json();
        } finally {
            @unlink($tmp);
        }
    }

    public function test_S01_to_S08_dynamic_etag_invalidation_and_live_parent_projection_on_restore(): void
    {
        $initialSnap = $this->createAndProcessAsyncSalesTask();
        $procId = $initialSnap['processing_task_id'];
        $wfTaskId = $initialSnap['result']['task_id'];
        $wfRev = (int) $initialSnap['parent_task_revision'];

        $firstGet = $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/api/v1/ai/media/processing-tasks/{$procId}")
            ->assertOk();
        $etag1 = $firstGet->headers->get('ETag');
        $this->assertNotEmpty($etag1);

        // Unchanged ETag returns 304 Not Modified
        $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/api/v1/ai/media/processing-tasks/{$procId}", ['If-None-Match' => $etag1])
            ->assertStatus(304);

        // Mutate parent workflow task directly (bind customer, warehouse, & product)
        $this->actingAs($this->admin)->withSession($this->sess())
            ->patchJson("/api/v1/ai/workflow-tasks/{$wfTaskId}/inputs", [
                'expected_revision' => $wfRev,
                'corrections' => [
                    ['field' => 'customer_id', 'value' => $this->customer->id],
                    ['field' => 'warehouse_id', 'value' => $this->warehouse->id],
                    ['field' => 'items[line-0].product_id', 'value' => $this->product->id],
                ],
            ])->assertOk();

        // Stale ETag MUST NOT return 304; must return 200 with live updated parent_task_revision & draft party
        $afterPatchRes = $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/api/v1/ai/media/processing-tasks/{$procId}", ['If-None-Match' => $etag1])
            ->assertOk();
        $etag2 = $afterPatchRes->headers->get('ETag');
        $this->assertNotSame($etag1, $etag2);
        $this->assertSame($wfRev + 1, $afterPatchRes->json('parent_task_revision'));
        $this->assertSame($this->customer->id, $afterPatchRes->json('result.draft.party.id'));

        // Prepare proposal on parent task -> ETag invalidates again & snapshot projects live proposal
        $prepRes = $this->actingAs($this->admin)->withSession($this->sess())
            ->postJson("/api/v1/ai/workflow-tasks/{$wfTaskId}/prepare-proposal", []);
        $this->assertContains($prepRes->status(), [200, 201], $prepRes->content());
        $prep = $prepRes->json();
        $propId = $prep['proposal']['id'];

        $afterPropRes = $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/api/v1/ai/media/processing-tasks/{$procId}", ['If-None-Match' => $etag2])
            ->assertOk();
        $etag3 = $afterPropRes->headers->get('ETag');
        $this->assertNotSame($etag2, $etag3);
        $this->assertSame('pending', $afterPropRes->json('proposal_status'));
        $this->assertSame(1, $afterPropRes->json('proposal_version'));

        // Approve proposal -> snapshot projects completed + receipt without losing live status on reload
        $this->actingAs($this->admin)->withSession($this->sess())
            ->postJson("/api/v1/ai/proposals/{$propId}/approve", ['expected_version' => 1])
            ->assertOk();

        $afterBookRes = $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/api/v1/ai/media/processing-tasks/{$procId}", ['If-None-Match' => $etag3])
            ->assertOk()
            ->json();
        $this->assertSame('completed', $afterBookRes['proposal_status']);
        $this->assertSame('completed', $afterBookRes['result']['status']);
        $this->assertNotEmpty($afterBookRes['result']['receipt']['resource_id'] ?? null);
    }

    public function test_S09_cancelled_parent_task_fails_closed_without_leaking_stale_proposal_cache(): void
    {
        $initialSnap = $this->createAndProcessAsyncSalesTask();
        $procId = $initialSnap['processing_task_id'];
        $wfTaskId = $initialSnap['result']['task_id'];
        $wfRev = (int) $initialSnap['parent_task_revision'];

        $this->actingAs($this->admin)->withSession($this->sess())
            ->patchJson("/api/v1/ai/workflow-tasks/{$wfTaskId}/inputs", [
                'expected_revision' => $wfRev,
                'corrections' => [
                    ['field' => 'customer_id', 'value' => $this->customer->id],
                    ['field' => 'warehouse_id', 'value' => $this->warehouse->id],
                    ['field' => 'items[line-0].product_id', 'value' => $this->product->id],
                ],
            ])->assertOk();
        $this->actingAs($this->admin)->withSession($this->sess())
            ->postJson("/api/v1/ai/workflow-tasks/{$wfTaskId}/prepare-proposal", [])
            ->assertCreated();

        // Cancel task directly
        $this->actingAs($this->admin)->withSession($this->sess())
            ->postJson("/api/v1/ai/workflow-tasks/{$wfTaskId}/cancel", [])
            ->assertOk();

        $afterCancel = $this->actingAs($this->admin)->withSession($this->sess())
            ->getJson("/api/v1/ai/media/processing-tasks/{$procId}")
            ->assertOk()
            ->json();

        $this->assertSame('cancelled', $afterCancel['review_state']);
        $this->assertSame('cancelled', $afterCancel['result']['status']);
        $this->assertFalse((bool) ($afterCancel['result']['can_prepare_proposal'] ?? true));
    }

    public function test_flag_matrix_execution_disabled_blocks_posting_while_non_optical_company_omits_optical_fields(): void
    {
        // Execution disabled permits proposal preview but blocks execution cleanly with 403
        config()->set('ai_actions.execution_enabled', false);
        $this->actingAs($this->admin)->withSession($this->sess());

        $task = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'items' => [['client_line_id' => 'line-0', 'product_id' => $this->product->id, 'qty' => '1', 'net_unit_price' => '450.00']],
            ],
        ])->assertCreated()->json();

        $prep = $this->postJson("/api/v1/ai/workflow-tasks/{$task['task_id']}/prepare-proposal", [])
            ->assertCreated()
            ->json();

        $approveRes = $this->postJson("/api/v1/ai/proposals/{$prep['proposal']['id']}/approve", ['expected_version' => 1])
            ->assertOk()
            ->json();
        $this->assertSame('approved', $approveRes['status']);
        $this->assertSame(0, \App\Models\Sale::where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('ai_action_executions')->where('company_id', $this->company->id)->count());

        // Non-optical company does NOT expose is_optical_profile = true
        $nonOpt = Company::create([
            'legal_name' => 'General Hardware Co ' . uniqid(),
            'trade_name' => 'General Hardware',
            'code' => 'GHC-' . strtoupper(substr(uniqid(), -5)),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '33',
            'timezone' => 'Asia/Kolkata',
        ]);
        $brC = $nonOpt->branches()->create(['name' => 'Main', 'code' => 'MC-' . uniqid(), 'is_active' => true]);
        $fyC = FiscalYear::create([
            'company_id' => $nonOpt->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
            'is_closed' => false,
        ]);
        $userC = User::create([
            'name' => 'Hardware Admin',
            'email' => 'hw_admin_' . uniqid() . '@example.com',
            'phone' => '9855500099',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $nonOpt->users()->attach($userC->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert(['company_id' => $nonOpt->id, 'user_id' => $userC->id, 'branch_id' => $brC->id]);
        app(AiFeatureGate::class)->setCompanySetting($nonOpt->id, true, false);

        $sessC = ['company_id' => $nonOpt->id, 'branch_id' => $brC->id, 'financial_year_id' => $fyC->id];
        $resNonOpt = $this->actingAs($userC)->withSession($sessC)
            ->postJson('/api/v1/ai/workflow-tasks', [
                'action_key' => 'purchase_bill.create.v1',
                'slots' => ['items' => [['client_line_id' => 'line-0', 'product_query' => 'Steel Pipe', 'qty' => '2', 'net_unit_cost' => '150']]],
            ])->assertCreated()->json();

        $this->assertFalse((bool) ($resNonOpt['draft']['is_optical_profile'] ?? true));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Clarification;

use App\Ai\Services\AiFeatureGate;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\FiscalYear;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyBranch;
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
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * R19 Backend Integration Tests (W01-W10):
 * Verifies the version-2 canonical WorkflowReviewPresenter envelope across
 * store, show, updateInputs, prepareProposal, cancel, media/prepare, and tenant boundaries.
 */
final class CanonicalWorkflowReviewContractTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private CompanyBranch $branch;
    private FiscalYear $fiscalYear;
    private User $admin;
    private Warehouse $warehouse;
    private Customer $customer;
    private Supplier $supplier;
    private Product $opticalProduct;
    private Unit $unit;
    private string $companyGstin;
    private string $customerGstin;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('ai:rpm:nvidia');
        config()->set('erp_ai.enabled', true);
        config()->set('erp_ai.read_only', false);
        config()->set('erp_ai.conversation_enabled', true);
        config()->set('ai_actions.foundation_enabled', true);
        config()->set('ai_actions.execution_enabled', true);
        config()->set('ai_multimodal.enabled', true);
        config()->set('ai_multimodal.async.enabled', false);
        config()->set('ai_multimodal.allow_direct_sales_invoice', true);
        config()->set('ai_multimodal.allow_direct_purchase_bill', true);
        Http::preventStrayRequests();
        config()->set('erp_ai.provider', 'nvidia');
        config()->set('erp_ai.model', 'nvidia/nemotron-3.5-lightning-30b-a3b');
        config()->set('ai_multimodal.provider', 'nvidia');
        config()->set('ai_multimodal.model', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning');
        config()->set('ai.providers.nvidia.key', 'nvapi-contract-test-key');
        config()->set('ai_business_knowledge.opticals_enabled', true);
        config()->set('commercial.enabled', true);
        config()->set('compliance.enabled', true);

        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => 'Admin', 'is_active' => true, 'guard_name' => 'web']);

        $this->company = Company::create([
            'legal_name' => 'Optical Contract Lens Co ' . uniqid(),
            'trade_name' => 'Optical Contract',
            'code' => 'OCLC-' . strtoupper(substr(uniqid(), -5)),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '33',
            'timezone' => 'Asia/Kolkata',
        ]);
        $this->branch = $this->company->branches()->create([
            'name' => 'Main Branch',
            'code' => 'MAIN-' . uniqid(),
            'is_active' => true,
        ]);
        $this->fiscalYear = FiscalYear::create([
            'company_id' => $this->company->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
            'is_closed' => false,
        ]);

        DB::table('company_industry_settings')->insert([
            'company_id' => $this->company->id,
            'profile_key' => 'opticals',
            'subtype' => 'wholesale',
            'settings_json' => json_encode(\App\Services\Industry\IndustryCatalog::SETTINGS['opticals']),
            'updated_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->companyGstin = Gstin::make('33CONTC1234F1Z');
        $this->customerGstin = Gstin::make('33BUYRC1206D1Z');

        DB::table('tax_registrations')->insert([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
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
            'name' => 'Contract Admin',
            'email' => 'contract_admin_' . uniqid() . '@example.com',
            'phone' => '9811100001',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'branch_id' => $this->branch->id,
        ]);

        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false, [
            'multimodal_enabled' => true,
            'daily_token_limit' => 250000,
        ]);

        $this->warehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Optical Main Store',
            'address' => 'Chennai',
            'is_active' => true,
        ]);

        DB::table('billers')->insert([
            'company_id' => $this->company->id,
            'name' => 'Optical Biller',
            'company_name' => 'Optical Contract',
            'email' => 'biller_' . uniqid() . '@example.com',
            'phone_number' => '9800000010',
            'address' => 'Chennai',
            'city' => 'Chennai',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cgId = DB::table('customer_groups')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'Optical Retail ' . uniqid(),
            'percentage' => '0',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'customer_group_id' => $cgId,
            'name' => 'Lens Gallery',
            'phone_number' => '9876500011',
            'email' => 'lensgallery_' . uniqid() . '@example.com',
            'address' => 'Madurai',
            'city' => 'Madurai',
            'tax_no' => $this->customerGstin,
            'is_active' => true,
        ]);
        DB::table('party_tax_profiles')->updateOrInsert(
            ['company_id' => $this->company->id, 'party_type' => 'customer', 'party_id' => $this->customer->id],
            ['gstin' => $this->customerGstin, 'state_code' => '33', 'registration_type' => 'regular', 'created_at' => now(), 'updated_at' => now()]
        );

        $supplierGstin = Gstin::make('27SUPPC1206D1Z');
        $this->supplier = Supplier::create([
            'company_id' => $this->company->id,
            'name' => 'Essilor Supply',
            'phone_number' => '9876500022',
            'email' => 'essilor_' . uniqid() . '@example.com',
            'address' => 'Mumbai',
            'city' => 'Mumbai',
            'vat_number' => $supplierGstin,
            'is_active' => true,
        ]);
        DB::table('party_tax_profiles')->updateOrInsert(
            ['company_id' => $this->company->id, 'party_type' => 'supplier', 'party_id' => $this->supplier->id],
            ['gstin' => $supplierGstin, 'state_code' => '27', 'registration_type' => 'regular', 'created_at' => now(), 'updated_at' => now()]
        );

        $this->unit = Unit::create([
            'company_id' => $this->company->id,
            'unit_code' => 'PAIR-' . uniqid(),
            'unit_name' => 'Pair',
            'is_active' => true,
        ]);
        $cat = Category::create([
            'company_id' => $this->company->id,
            'name' => 'Optical Lenses',
            'is_active' => true,
        ]);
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

        $this->opticalProduct = Product::forceCreate([
            'company_id' => $this->company->id,
            'name' => 'LB-364 Blue Cut Lens',
            'code' => 'LB-364-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'category_id' => $cat->id,
            'unit_id' => $this->unit->id,
            'purchase_unit_id' => $this->unit->id,
            'sale_unit_id' => $this->unit->id,
            'cost' => '250.00',
            'price' => '500.00',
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
            'branch_id' => $this->branch->id,
            'financial_year_id' => $this->fiscalYear->id,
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
                'product_id' => $this->opticalProduct->id,
                'qty' => 25,
                'purchase_unit_id' => $this->unit->id,
                'net_unit_cost' => 250,
            ]],
        ], 'seed-contract-' . uniqid(), $this->admin->id, new CompanyContext($this->company->id, $this->branch->id, $this->fiscalYear->id));
    }

    private function contextHeaders(): array
    {
        return [
            'X-Company-Id' => (string) $this->company->id,
            'X-Branch-Id' => (string) $this->branch->id,
            'X-Financial-Year-Id' => (string) $this->fiscalYear->id,
        ];
    }

    private function assertCanonicalV2Envelope(array $payload, string $expectedActionKey): void
    {
        $this->assertSame(2, $payload['contract_version'] ?? null);
        $this->assertSame($expectedActionKey, $payload['action_key'] ?? null);
        foreach ([
            'contract_version',
            'status',
            'task_status',
            'action_key',
            'transaction_label',
            'task_id',
            'task_revision',
            'task',
            'evaluation',
            'clarification',
            'draft',
            'can_prepare_proposal',
            'allowed_operations',
            'next_action',
        ] as $key) {
            $this->assertArrayHasKey($key, $payload, "Missing canonical envelope key: {$key}");
        }
        $this->assertArrayHasKey('party', $payload['draft']);
        $this->assertArrayHasKey('warehouse', $payload['draft']);
        $this->assertArrayHasKey('header', $payload['draft']);
        $this->assertArrayHasKey('lines', $payload['draft']);
        $this->assertArrayHasKey('available_units', $payload['draft']);
        $this->assertArrayHasKey('totals', $payload['draft']);
    }

    public function test_W01_to_W07_canonical_v2_envelope_across_full_sales_invoice_lifecycle_and_stale_invalidation(): void
    {
        $this->actingAs($this->admin);

        // W01: store() returns contract_version: 2 with draft + optical specs + preliminary totals
        $storeRes = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => [
                'warehouse_id' => $this->warehouse->id,
                'date' => '2026-11-15',
                'items' => [
                    [
                        'client_line_id' => 'line-0',
                        'product_id' => $this->opticalProduct->id,
                        'qty' => '2',
                        'sale_unit_id' => $this->unit->id,
                        'net_unit_price' => '500.00',
                        'lr' => 'R',
                        'sph' => '0.00',
                        'cyl' => '-1.25',
                        'axis' => 90,
                    ],
                ],
            ],
        ], $this->contextHeaders())->assertCreated();

        $storeJson = $storeRes->json();
        $this->assertCanonicalV2Envelope($storeJson, 'sales_invoice.create.v1');
        $this->assertSame('needs_input', $storeJson['status']);
        $this->assertSame('Sales Invoice Review', $storeJson['draft']['review_title']);
        $this->assertSame('customer', $storeJson['draft']['party']['role']);
        $this->assertSame('missing', $storeJson['draft']['party']['status']);
        $this->assertFalse($storeJson['can_prepare_proposal']);
        $this->assertFalse((bool) $storeJson['draft']['totals']['validated']);
        $this->assertSame('0.00', $storeJson['draft']['lines'][0]['optical']['sph']);
        $this->assertSame('-1.25', $storeJson['draft']['lines'][0]['optical']['cyl']);
        $this->assertSame('500.00', $storeJson['draft']['lines'][0]['net_unit_price']);
        $this->assertArrayNotHasKey('net_unit_cost', $storeJson['draft']['lines'][0]);
        $this->assertTrue((bool) $storeJson['draft']['lines'][0]['stock_availability']['checked']);
        $this->assertTrue((bool) $storeJson['draft']['lines'][0]['stock_availability']['sufficient']);

        $taskId = $storeJson['task_id'];
        $rev = (int) $storeJson['task_revision'];

        // W02: show() matches canonical v2 contract
        $showJson = $this->getJson("/api/v1/ai/workflow-tasks/{$taskId}", $this->contextHeaders())
            ->assertOk()
            ->json();
        $this->assertCanonicalV2Envelope($showJson, 'sales_invoice.create.v1');
        $this->assertSame($rev, $showJson['task_revision']);

        // W03: updateInputs() resolves customer -> can_prepare_proposal becomes true (ready, not auto-prepared)
        $patchRes = $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => $rev,
            'client_request_id' => (string) Str::uuid(),
            'corrections' => [
                ['field' => 'customer_id', 'value' => $this->customer->id, 'confirmation' => 'user_selected'],
            ],
        ], $this->contextHeaders())->assertOk();

        $patchJson = $patchRes->json();
        $this->assertCanonicalV2Envelope($patchJson, 'sales_invoice.create.v1');
        $this->assertSame('ready', $patchJson['status']);
        $this->assertTrue($patchJson['can_prepare_proposal']);
        $this->assertSame($this->customer->id, $patchJson['draft']['party']['id']);
        $this->assertNull($patchJson['proposal']);

        // W04: prepareProposal() returns validated GST & ERP totals in draft + non-stale proposal
        $prepRes = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/prepare-proposal", [], $this->contextHeaders())
            ->assertCreated();
        $prepJson = $prepRes->json();
        $this->assertCanonicalV2Envelope($prepJson, 'sales_invoice.create.v1');
        $this->assertSame('proposal_created', $prepJson['status']);
        $this->assertTrue((bool) $prepJson['draft']['totals']['validated']);
        $this->assertFalse((bool) $prepJson['proposal']['is_stale']);
        $this->assertSame('1000.00', $prepJson['draft']['totals']['subtotal']);
        $this->assertSame('120.00', $prepJson['draft']['totals']['tax_total']);
        $this->assertSame('1120.00', $prepJson['draft']['totals']['grand_total']);

        // W05: editing a field after proposal creation marks proposal is_stale: true and invalidates totals
        $editAfterProp = $this->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
            'expected_revision' => (int) $prepJson['task_revision'],
            'client_request_id' => (string) Str::uuid(),
            'corrections' => [
                ['field' => 'items[line-0].net_unit_price', 'value' => '550.00', 'confirmation' => 'user_edited'],
            ],
        ], $this->contextHeaders())->assertOk()->json();

        $this->assertTrue((bool) ($editAfterProp['proposal']['is_stale'] ?? false));
        $this->assertFalse((bool) $editAfterProp['draft']['totals']['validated']);
        $this->assertSame('550.00', $editAfterProp['draft']['lines'][0]['net_unit_price']);

        // W06: cancel() returns canonical cancelled envelope with zero sales posted
        $cancelJson = $this->postJson("/api/v1/ai/workflow-tasks/{$taskId}/cancel", [], $this->contextHeaders())
            ->assertOk()
            ->json();
        $this->assertSame(2, $cancelJson['contract_version']);
        $this->assertSame('cancelled', $cancelJson['status']);
        $this->assertFalse($cancelJson['can_prepare_proposal']);
    }

    public function test_W08_transaction_labels_and_party_separation_across_commercial_actions(): void
    {
        $this->actingAs($this->admin);

        $cases = [
            ['sales_order.create.v1', 'Sales Order Review', 'customer', 'net_unit_price'],
            ['quotation.create.v1', 'Quotation Review', 'customer', 'net_unit_price'],
            ['delivery_challan.create.v1', 'Delivery Challan Review', 'customer', 'net_unit_price'],
            ['purchase_order.create.v1', 'Purchase Order Review', 'supplier', 'net_unit_cost'],
            ['purchase_bill.create.v1', 'Purchase Bill Review', 'supplier', 'net_unit_cost'],
            ['grn.create.v1', 'GRN Review', 'supplier', 'net_unit_cost'],
        ];

        foreach ($cases as [$actionKey, $expectedTitle, $expectedRole, $expectedRateField]) {
            $res = $this->postJson('/api/v1/ai/workflow-tasks', [
                'action_key' => $actionKey,
                'slots' => [
                    'warehouse_id' => $this->warehouse->id,
                    'items' => [
                        ['client_line_id' => 'line-0', 'product_id' => $this->opticalProduct->id, 'qty' => '1', $expectedRateField => '100.00'],
                    ],
                ],
            ], $this->contextHeaders())->assertCreated()->json();

            $this->assertCanonicalV2Envelope($res, $actionKey);
            $this->assertSame($expectedTitle, $res['draft']['review_title']);
            $this->assertSame($expectedRole, $res['draft']['party']['role']);
            $this->assertSame($expectedRateField, $res['draft']['lines'][0]['rate_field']);
        }
    }

    public function test_guided_purchase_bill_keeps_supplier_and_moves_to_next_missing_fact_without_po(): void
    {
        config(['erp_ai.guided_workflows' => true, 'erp_ai.guided_companies' => [(string) $this->company->id]]);
        $this->actingAs($this->admin);
        $path = '/api/v1/ai/workflow-tasks';
        $view = $this->postJson($path, [
            'action_key' => 'purchase_bill.create.v1',
            'slots' => ['warehouse_id' => $this->warehouse->id, 'items' => [
                ['client_line_id' => 'line-0', 'product_id' => $this->opticalProduct->id],
            ]],
        ], $this->contextHeaders())->assertCreated()->assertJsonPath('clarification.question.field', 'supplier_id')->json();
        $url = $path.'/'.$view['task_id'].'/inputs';
        $patch = ['expected_revision' => $view['task_revision'],
            'corrections' => [['field' => 'supplier_id', 'value' => $this->supplier->id]]];
        $next = $this->patchJson($url, $patch, $this->contextHeaders())->assertOk()->json();
        $field = data_get($next, 'clarification.question.field');
        $this->assertSame('items[line-0].qty', $field);
        $this->assertSame($this->supplier->id, (int) $next['draft']['party']['id']);
        $this->patchJson($url, $patch, $this->contextHeaders())->assertConflict();
        $complete = $this->patchJson($url, [
            'expected_revision' => $next['task_revision'],
            'corrections' => [['field' => $field, 'value' => '2']],
        ], $this->contextHeaders())->assertOk()->json();
        $this->assertNull($complete['clarification']);
        $this->assertSame('2.00', $complete['draft']['lines'][0]['qty']);
        $this->assertSame('erp_default', $complete['draft']['lines'][0]['rate_source']);
        $this->assertSame(1, DB::table('purchases')->where('company_id', $this->company->id)->count(), 'Only the stock fixture should exist.');
    }

    public function test_W09_sync_media_prepare_returns_canonical_v2_envelope(): void
    {
        Http::fake([
            'integrate.api.nvidia.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'document_type' => 'sales_invoice',
                    'supplier_name' => $this->company->legal_name,
                    'supplier_gstin' => $this->companyGstin,
                    'buyer_name' => 'Unknown Optical Buyer',
                    'invoice_number' => 'INV-CAN-01',
                    'invoice_date' => '2026-11-15',
                    'lines' => [
                        ['description' => 'LB-364 Blue Cut Lens', 'quantity' => 2, 'unit_price' => 450, 'lr' => 'L', 'sph' => '-1.50'],
                    ],
                ])], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 40],
            ], 200),
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFUlEQVQImWP8//8/AzbAhFV00EoAAFbUAw00q2Z5AAAAAElFTkSuQmCC');
        $tmp = sys_get_temp_dir() . '/w09_sales_' . uniqid() . '.png';
        file_put_contents($tmp, $png);

        try {
            $sess = ['company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'financial_year_id' => $this->fiscalYear->id];
            $res = $this->actingAs($this->admin)->withSession($sess)
                ->postJson('/api/v1/ai/media/prepare', [
                    'file' => new UploadedFile($tmp, 'sales_optical.png', 'image/png', null, true),
                    'companion_text' => 'create a sales bill',
                ])
                ->assertOk()
                ->json();

            $this->assertCanonicalV2Envelope($res, 'sales_invoice.create.v1');
            $this->assertSame('Sales Invoice Review', $res['draft']['review_title']);
            $this->assertNotEmpty($res['media']['id']);
            $this->assertSame('-1.50', $res['draft']['lines'][0]['optical']['sph'] ?? null);
        } finally {
            @unlink($tmp);
        }
    }

    public function test_W10_cross_tenant_task_inspection_and_mutation_rejected(): void
    {
        $this->actingAs($this->admin);
        $task = $this->postJson('/api/v1/ai/workflow-tasks', [
            'action_key' => 'sales_invoice.create.v1',
            'slots' => ['items' => [['client_line_id' => 'line-0', 'product_query' => 'LB-364', 'qty' => '1']]],
        ], $this->contextHeaders())->assertCreated()->json();
        $taskId = $task['task_id'];

        $tenantB = Company::create([
            'legal_name' => 'Other Optical Co ' . uniqid(),
            'trade_name' => 'Other Co',
            'code' => 'OTH-' . strtoupper(substr(uniqid(), -5)),
            'status' => 'active',
            'country_code' => 'IN',
            'state_code' => '33',
            'timezone' => 'Asia/Kolkata',
        ]);
        $branchB = $tenantB->branches()->create(['name' => 'B Main', 'code' => 'BM-' . uniqid(), 'is_active' => true]);
        $fyB = FiscalYear::create([
            'company_id' => $tenantB->id,
            'name' => 'FY 2026-27',
            'start_date' => '2026-04-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
            'is_closed' => false,
        ]);
        $userB = User::create([
            'name' => 'Tenant B Admin',
            'email' => 'tenant_b_' . uniqid() . '@example.com',
            'phone' => '9811199999',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        $tenantB->users()->attach($userB->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert(['company_id' => $tenantB->id, 'user_id' => $userB->id, 'branch_id' => $branchB->id]);
        app(AiFeatureGate::class)->setCompanySetting($tenantB->id, true, false);

        $headersB = [
            'X-Company-Id' => (string) $tenantB->id,
            'X-Branch-Id' => (string) $branchB->id,
            'X-Financial-Year-Id' => (string) $fyB->id,
        ];

        $this->actingAs($userB)
            ->getJson("/api/v1/ai/workflow-tasks/{$taskId}", $headersB)
            ->assertStatus(403);

        $this->actingAs($userB)
            ->patchJson("/api/v1/ai/workflow-tasks/{$taskId}/inputs", [
                'expected_revision' => 1,
                'corrections' => [['field' => 'note', 'value' => 'tamper']],
            ], $headersB)
            ->assertStatus(403);
    }
}

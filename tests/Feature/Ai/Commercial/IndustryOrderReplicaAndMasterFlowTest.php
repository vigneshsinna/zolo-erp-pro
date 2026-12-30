<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Commercial;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Orders\OrderEngine;
use App\Ai\Orders\WhatsAppReplicaStore;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\IndustryOrder;
use App\Models\Inventory\ProductUomConversion;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Industry\IndustryProfileService;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\StockLine;
use App\Services\Inventory\StockMovementCommand;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

final class IndustryOrderReplicaAndMasterFlowTest extends TestCase
{
    use UsesAiMysql;

    private AiPrincipal $actor;
    private OrderEngine $engine;
    private CompanyContext $context;
    private int $warehouse;
    private int $categoryId;
    private int $taxCategoryId;
    private int $unitPcsId;
    private int $customerGroupId;
    private string $channel = '999001';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('ai_private');
        Http::preventStrayRequests();

        $company = Company::where('code', 'ZTEX')->firstOrFail();
        $cid = $company->id;
        $branch = $company->branches()->firstOrFail()->id;
        $year = $company->fiscalYears()->where('status', 'open')->firstOrFail()->id;
        $this->context = new CompanyContext($cid, $branch, $year);
        $this->warehouse = Warehouse::where('company_id', $cid)->where('branch_id', $branch)->firstOrFail()->id;

        config([
            'erp_ai.enabled' => true, 'erp_ai.read_only' => false,
            'ai_actions.foundation_enabled' => true, 'ai_actions.execution_enabled' => true,
            'commercial.enabled' => true, 'compliance.enabled' => true,
            'app.erp_optional_activation_ready' => true,
            'ai_multimodal.enabled' => true, 'ai_multimodal.provider' => 'gemini',
            'ai_multimodal.model' => 'gemini-4-hydrogen', 'ai.providers.gemini.key' => 'test',
            'industry_orders.enabled' => true,
            'industry_orders.transport' => 'replica',
            'industry_orders.auto_send_on_approve' => true,
            'industry_orders.allow_unknown_customers' => true,
            'industry_orders.replica_disk' => 'ai_private',
            'industry_orders.app_secret' => 'replica-test-secret',
            'industry_orders.verify_token' => 'replica-verify',
            'industry_orders.access_token' => 'replica-token',
            'industry_orders.channels' => [$this->channel => [
                'company_id' => $cid, 'branch_id' => $branch, 'warehouse_id' => $this->warehouse,
            ]],
        ]);

        $user = User::forceCreate([
            'name' => 'Replica tester', 'email' => uniqid().'@example.test',
            'password' => bcrypt('test'), 'phone' => '9000000199', 'role_id' => 1,
            'is_active' => true, 'is_deleted' => false,
        ]);
        $company->users()->attach($user->id);
        DB::table('company_user_branches')->insert(['company_id' => $cid, 'branch_id' => $branch, 'user_id' => $user->id]);
        $this->actingAs($user);
        $this->withSession(['company_id' => $cid, 'branch_id' => $branch, 'financial_year_id' => $year]);

        app(AiFeatureGate::class)->setCompanySetting($cid, true, false);
        app(AiFeatureGate::class)->setCompanyMultimodal($cid, true);
        app(IndustryProfileService::class)->installDefaults('fmcg', $this->context, $user->id);
        foreach (['communications.whatsapp', 'inventory.batch_expiry'] as $key) {
            $capId = DB::table('capabilities')->where('key', $key)->value('id');
            DB::table('company_capabilities')->updateOrInsert(['company_id' => $cid, 'capability_id' => $capId], ['enabled' => true]);
        }

        $this->actor = app(AiPrincipalFactory::class)->createForUser($user->id, $cid, $branch, $year);
        $this->engine = app(OrderEngine::class);
        $this->customerGroupId = (int) DB::table('customer_groups')->where('company_id', $cid)->value('id');
        $this->unitPcsId = (int) Unit::where('company_id', $cid)->where('unit_code', 'PCS')->firstOrFail()->id;
        $this->categoryId = (int) DB::table('categories')->where('company_id', $cid)->value('id');
        $this->taxCategoryId = (int) DB::table('tax_categories')->insertGetId([
            'company_id' => $cid, 'supply_type' => 'taxable', 'name' => 'Replica GST 5%',
        ]);
        DB::table('tax_rates')->insert([
            'company_id' => $cid, 'tax_category_id' => $this->taxCategoryId, 'rate' => 5, 'effective_from' => '2020-01-01',
        ]);
        DB::table('hsn_sac_codes')->insert([
            'company_id' => $cid, 'code' => '0910', 'kind' => 'hsn', 'description' => 'Turmeric spices',
        ]);
    }

    public function test_missing_customer_and_product_creation_auto_send_pdf_and_delivery_status(): void
    {
        $store = app(WhatsAppReplicaStore::class);
        $in = $store->receiveCustomerMessage(
            $this->channel,
            '919840222334',
            'text',
            'Please bill 5 packs Turmeric Powder 100g on credit.'
        );

        $order = IndustryOrder::sole();
        $this->assertSame('needs_customer', $order->status);
        $this->assertNull($order->customer_id);
        $this->assertSame('missing_customer', $order->missing_masters['reason']);

        // Gate 1a: Create missing customer via proposal + approval
        $custProposal = $this->engine->prepareCustomer($this->actor, $order->id, [
            'name' => 'Kaveri Super Market',
            'customer_group_id' => $this->customerGroupId,
            'phone_number' => '+919840222334',
            'email' => 'kaveri@example.test',
            'address' => '18 Pondy Bazaar',
            'city' => 'Chennai',
            'state' => 'Tamil Nadu',
            'postal_code' => '600017',
            'country' => 'India',
            'gst_registration_type' => 'unregistered',
            'credit_limit' => '25000',
            'credit_days' => 15,
        ]);
        $this->engine->approveCustomer($this->actor, $order->id, $custProposal['id']);

        $order->refresh();
        $this->assertSame('new', $order->status);
        $this->assertNotNull($order->customer_id);
        $this->assertSame('Kaveri Super Market', Customer::find($order->customer_id)->name);

        // Read order with AI (mocked Gemini)
        $lines = [['product' => 'Turmeric Powder 100g', 'quantity' => 5, 'unit' => 'pc', 'pack_size' => null]];
        Http::fake(['*/interactions' => Http::response([
            'status' => 'completed',
            'output_text' => json_encode(['payment' => 'credit', 'items' => $lines]),
            'usage' => ['total_input_tokens' => 40, 'total_output_tokens' => 30],
        ])]);
        $this->engine->read($this->actor, $order->id);
        $this->assertSame('extracted', $order->refresh()->status);

        // Missing product detected cleanly
        $missing = $this->engine->recordMissingProducts($this->actor, $order->id, $lines);
        $this->assertNotNull($missing);
        $this->assertSame('Turmeric Powder 100g', $missing[0]['product']);

        // Gate 1b: Create missing product via proposal + approval
        $prodProposal = $this->engine->prepareProduct($this->actor, $order->id, [
            'line_index' => 0,
            'name' => 'Turmeric Powder 100g',
            'code' => 'TURM100',
            'unit_id' => $this->unitPcsId,
            'category_id' => $this->categoryId,
            'tax_category_id' => $this->taxCategoryId,
            'hsn_code' => '0910',
            'cost' => '18',
            'price' => '28',
        ]);
        $created = $this->engine->approveProduct($this->actor, $order->id, $prodProposal['id']);
        $this->assertSame('TURM100', $created['code']);

        $product = Product::findOrFail($created['id']);
        // Receive opening stock before billing
        app(InventoryMovementService::class)->receive(new StockMovementCommand(
            date: now()->toDateString(),
            lines: [new StockLine($product->id, 50, unitCost: 18, uomId: $this->unitPcsId)],
            warehouseId: $this->warehouse,
            context: $this->context,
            userId: $this->actor->actorId,
        ));

        // Review stock, credit and GST
        $this->engine->review($this->actor, $order->id, $lines);
        $order->refresh();
        $this->assertSame('reviewed', $order->status);
        $this->assertEquals(147, $order->review['preview']['totals']['grand_total']); // 5 * 28 = 140 + 5% GST (7) = 147

        // Gate 2: Approve, post & auto-send PDF to replica
        $this->engine->approve($this->actor, $order->id, $order->review_token);
        $order->refresh();
        $this->assertSame('accepted', $order->status);
        $this->assertNotNull($order->sale_id);
        $this->assertEquals(45, app(InventoryAvailabilityService::class)->forProduct($product->id, $this->warehouse)['available']);

        $journal = DB::table('journal_entries')->where('reference_type', 'sale')->where('reference_id', $order->sale_id)->sole();
        $this->assertEquals($journal->total_debit, $journal->total_credit);
        $this->assertDatabaseHas('account_open_items', [
            'journal_entry_id' => $journal->id, 'party_id' => $order->customer_id, 'open_amount' => 147,
        ]);

        // Verify replica received the outbound PDF and status webhooks update both sides
        $threads = $store->listThreads($this->channel);
        $msgs = $threads['919840222334'];
        $this->assertCount(2, $msgs);
        $this->assertSame('out', $msgs[1]['direction']);
        $this->assertSame('document', $msgs[1]['type']);
        [$pdfBytes, $mime] = $store->readAnyMedia($this->channel, $msgs[1]['media_id']);
        $this->assertSame('application/pdf', $mime);
        $this->assertStringStartsWith('%PDF-', $pdfBytes);

        $store->simulateStatus($this->channel, $msgs[1]['wamid'], 'delivered');
        $this->assertSame('delivered', $order->refresh()->status);
        $store->simulateStatus($this->channel, $msgs[1]['wamid'], 'read');
        $this->assertSame('read', $order->refresh()->status);
        $this->assertSame('read', $store->listThreads($this->channel)['919840222334'][1]['status']);
        $this->assertSame($in['wamid'], $msgs[0]['wamid']);
    }

    public function test_replica_rejects_production_environment(): void
    {
        $this->app['env'] = 'production';
        $this->assertFalse(WhatsAppReplicaStore::enabled());
        $this->get(route('ai.orders.replica'))->assertNotFound();
    }
}

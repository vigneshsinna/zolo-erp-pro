<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Commercial;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Orders\BillReply;
use App\Ai\Orders\OrderEngine;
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
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

final class IndustryOrderTest extends TestCase
{
    use UsesAiMysql;

    private AiPrincipal $actor;
    private OrderEngine $engine;
    private Customer $customer;
    private Product $product;
    private int $warehouse;
    private array $items = [['product' => 'Pepsi 500 ml', 'quantity' => 2, 'unit' => 'case', 'pack_size' => 24]];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $company = Company::where('code', 'ZTEX')->firstOrFail();
        $cid = $company->id;
        $branch = $company->branches()->firstOrFail()->id;
        $year = $company->fiscalYears()->where('status', 'open')->firstOrFail()->id;
        $context = new CompanyContext($cid, $branch, $year);
        $this->warehouse = Warehouse::where('company_id', $cid)->where('branch_id', $branch)->firstOrFail()->id;
        config([
            'erp_ai.enabled' => true, 'erp_ai.read_only' => false, 'ai_actions.foundation_enabled' => true,
            'ai_actions.execution_enabled' => true, 'commercial.enabled' => true, 'compliance.enabled' => true,
            'app.erp_optional_activation_ready' => true,
            'ai_multimodal.enabled' => true, 'ai_multimodal.provider' => 'gemini',
            'ai_multimodal.model' => 'gemini-4-hydrogen', 'ai.providers.gemini.key' => 'test',
            'industry_orders.enabled' => true, 'industry_orders.app_secret' => 'test-signature',
            'industry_orders.transport' => 'meta',
            'industry_orders.auto_send_on_approve' => false,
            'industry_orders.allow_unknown_customers' => false,
            'industry_orders.access_token' => 'demo', 'industry_orders.verify_token' => 'challenge',
            'industry_orders.channels' => ['654321' => ['company_id' => $cid, 'branch_id' => $branch, 'warehouse_id' => $this->warehouse]],
        ]);
        $user = User::forceCreate(['name' => 'Order tester', 'email' => uniqid().'@example.test',
            'password' => bcrypt('test'), 'phone' => '9000000102', 'role_id' => 1, 'is_active' => true, 'is_deleted' => false]);
        $company->users()->attach($user->id);
        DB::table('company_user_branches')->insert(['company_id' => $cid, 'branch_id' => $branch, 'user_id' => $user->id]);
        $this->actingAs($user);
        $this->withSession(['company_id' => $cid, 'branch_id' => $branch, 'financial_year_id' => $year]);
        app(AiFeatureGate::class)->setCompanySetting($cid, true, false);
        app(AiFeatureGate::class)->setCompanyMultimodal($cid, true);
        app(IndustryProfileService::class)->installDefaults('fmcg', $context, $user->id);
        foreach (['communications.whatsapp', 'inventory.batch_expiry'] as $key) {
            $capability = DB::table('capabilities')->where('key', $key)->value('id');
            DB::table('company_capabilities')->updateOrInsert(['company_id' => $cid, 'capability_id' => $capability], ['enabled' => true]);
        }
        Warehouse::whereKey($this->warehouse)->update(['name' => 'Main Depot']);
        $this->actor = app(AiPrincipalFactory::class)->createForUser($user->id, $cid, $branch, $year);
        $this->engine = app(OrderEngine::class);
        $this->customer = Customer::where('company_id', $cid)->firstOrFail();
        $this->customer->forceFill(['name' => 'Meena Stores', 'wa_number' => '+919000001234', 'is_active' => true,
            'credit_limit' => 1500, 'credit_days' => 7])->save();
        DB::table('party_tax_profiles')->updateOrInsert(['company_id' => $cid, 'party_id' => $this->customer->id,
            'party_type' => 'customer'], ['registration_type' => 'unregistered', 'gstin' => null, 'state_code' => '33']);
        // Synthetic tax fixture. No consumer product tax rate is hard-coded in the skill.
        $category = DB::table('tax_categories')->insertGetId(['company_id' => $cid, 'supply_type' => 'taxable', 'name' => 'Test GST']);
        DB::table('tax_rates')->insert(['company_id' => $cid, 'tax_category_id' => $category, 'rate' => 10, 'effective_from' => '2020-01-01']);
        DB::table('hsn_sac_codes')->insert(['company_id' => $cid, 'code' => '2202', 'kind' => 'hsn', 'description' => 'Demo beverage']);
        $unit = Unit::where('company_id', $cid)->where('unit_code', 'PCS')->firstOrFail()->id;
        $this->product = Product::where('company_id', $cid)->where('type', 'standard')->firstOrFail()->replicate(['code', 'name']);
        $this->product->forceFill(['name' => 'Pepsi 500 ml', 'code' => uniqid('TEST'), 'is_active' => true,
            'unit_id' => $unit, 'sale_unit_id' => $unit, 'purchase_unit_id' => $unit, 'is_batch' => false, 'is_imei' => false,
            'is_variant' => false, 'promotion' => false, 'is_diffPrice' => false, 'qty' => 0, 'price' => 20, 'cost' => 14,
            'tax_id' => null, 'tax_method' => 1, 'tax_category_id' => $category, 'hsn_code' => '2202'])->save();
        ProductUomConversion::create(['company_id' => $cid, 'product_id' => $this->product->id, 'factor' => 24,
            'from_uom_id' => Unit::where('company_id', $cid)->where('unit_code', 'CASE')->firstOrFail()->id, 'to_uom_id' => $unit]);
        app(InventoryMovementService::class)->receive(new StockMovementCommand(
            date: now()->toDateString(), lines: [new StockLine($this->product->id, 60, unitCost: 14, uomId: $unit)],
            warehouseId: $this->warehouse, context: $context, userId: $user->id,
        ));
    }

    private function webhook(array $events, string $secret = 'test-signature', string $channel = '654321'): \Illuminate\Testing\TestResponse
    {
        $data = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [[
            'field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => $channel]] + $events,
        ]]]]];
        $body = json_encode($data, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/orders/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    private function message(): array
    {
        return ['messages' => [['type' => 'text', 'id' => 'wamid.test', 'timestamp' => time(), 'from' => '919000001234',
            'text' => ['body' => 'Pepsi 500 ml 2 cases of 24. Send the bill on credit.']]]];
    }

    private function read(?string $text = null): IndustryOrder
    {
        $message = $this->message();
        if ($text !== null) $message['messages'][0]['text']['body'] = $text;
        $this->webhook($message)->assertOk();
        $this->webhook($message)->assertOk();
        $order = IndustryOrder::sole();
        Http::fake(['*/interactions' => Http::response(['status' => 'completed',
            'output_text' => json_encode(['payment' => 'credit', 'items' => $this->items]),
            'usage' => ['total_input_tokens' => 80, 'total_output_tokens' => 50]])]);
        $this->engine->read($this->actor, $order->id);
        $this->assertSame($this->items, $order->refresh()->extraction['items']);

        return $order;
    }

    private function stock(): float
    {
        return app(InventoryAvailabilityService::class)->forProduct($this->product->id, $this->warehouse)['available'];
    }

    public function test_gst_sale_posts_once_and_returns_only_the_customer_bill(): void
    {
        $this->withoutExceptionHandling();
        $order = $this->read();
        $this->post(route('ai.orders.update', [$order->id, 'review']), ['items' => $order->extraction['items']])->assertRedirect();
        $this->get(route('ai.orders.index'))->assertOk()->assertSee('Meena Stores')->assertSee('Approve and post');
        $review = $order->refresh()->review;
        $this->assertEquals(96, $review['preview']['totals']['tax_total']);
        $this->assertEquals(1056, $review['preview']['totals']['grand_total']);
        $this->assertEquals(60, $this->stock());
        $this->assertNull($order->sale_id);
        $token = $order->review_token;
        $this->engine->approve($this->actor, $order->id, $token);
        $this->assertEquals(12, $this->stock());
        $this->assertSame('posted', $order->refresh()->status);
        $journal = DB::table('journal_entries')->where('reference_type', 'sale')->where('reference_id', $order->sale_id)->sole();
        $this->assertEquals(1728, $journal->total_debit);
        $this->assertEquals($journal->total_debit, $journal->total_credit);
        $snapshot = app(\App\Services\Documents\DocumentRenderingService::class)->dto('sale', $order->sale_id,
            new CompanyContext($this->actor->companyId, $this->actor->branchId, $this->actor->financialYearId));
        $this->assertEquals(48, $snapshot['lines'][0]['cgst']);
        $this->assertEquals(48, $snapshot['lines'][0]['sgst']);
        $this->assertEquals(0, $snapshot['lines'][0]['igst']);
        $this->assertDatabaseHas('account_open_items', ['journal_entry_id' => $journal->id, 'party_id' => $this->customer->id, 'open_amount' => 1056]);
        try {
            $this->engine->approve($this->actor, $order->id, $token);
            $this->fail('Replayed approval.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertEquals(12, $this->stock());
        Http::fake(['*/654321/media' => Http::response(['id' => 'media1']),
            '*/654321/messages' => Http::response(['messages' => [['id' => 'reply1']]])]);
        app(BillReply::class)->send($this->actor, $order->id);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/media') && str_contains($r->body(), '%PDF-'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && $r['to'] === '919000001234' && $r['document']['id'] === 'media1');
        $this->assertSame('accepted', $order->refresh()->status);
        $this->webhook(['statuses' => [['id' => 'reply1', 'recipient_id' => '919000001234', 'status' => 'delivered']]])->assertOk();
        $this->assertSame('delivered', $order->refresh()->status);
    }

    public function test_mixed_order_uses_earliest_unexpired_chocolate_batches(): void
    {
        $actor = $this->actor;
        $context = new CompanyContext($actor->companyId, $actor->branchId, $actor->financialYearId);
        $chocolate = $this->product->replicate(['code', 'name']);
        $chocolate->forceFill(['name' => 'Milk chocolate 40 g', 'code' => uniqid('CH'), 'qty' => 0, 'is_batch' => true])->save();
        $soap = $this->product->replicate(['code', 'name']);
        $soap->forceFill(['name' => 'Lime soap 75 g', 'code' => uniqid('LS'), 'qty' => 0])->save();
        foreach ([[$soap, 10, null], [$chocolate, 8, 30], [$chocolate, 3, 10]] as [$product, $qty, $days]) {
            $batch = $days ? ['batch_no' => 'CH'.$days, 'expired_date' => now()->addDays($days)->toDateString()] : null;
            app(InventoryMovementService::class)->receive(new StockMovementCommand(
                date: now()->toDateString(), lines: [new StockLine($product->id, $qty, unitCost: 14, batch: $batch)],
                warehouseId: $this->warehouse, context: $context, userId: $actor->actorId,
            ));
        }
        $this->items[] = ['product' => $chocolate->name, 'quantity' => 6, 'unit' => 'bar'];
        $this->items[] = ['product' => $soap->name, 'quantity' => 4, 'unit' => 'pc'];
        $order = $this->read('Please bill 2 cases of 24 Pepsi 500 ml, 6 bars Milk chocolate 40 g and 4 Lime soap 75 g on credit.');
        $this->engine->review($actor, $order->id, $this->items);
        $this->assertSame(['CH10', 'CH30'], array_column($order->refresh()->review['stock'][1]['batches'], 'batch_no'));
        $this->assertEquals(1276, $order->review['preview']['totals']['grand_total']);
        $this->get(route('ai.orders.index'))->assertOk()->assertSee('CH10')->assertSee('CH30');
        $this->engine->approve($actor, $order->id, $order->review_token);
        $this->assertSame('posted', $order->refresh()->status);
        $this->assertEquals(12, $this->stock());
        $this->assertEquals(6, app(InventoryAvailabilityService::class)->forProduct($soap->id, $this->warehouse)['available']);
        foreach ($order->review['stock'][1]['batches'] as $i => $batch) {
            $this->assertEquals($i ? 5 : 0, app(InventoryAvailabilityService::class)
                ->forProduct($chocolate->id, $this->warehouse, null, $batch['product_batch_id'])['available']);
        }
    }

    public function test_signed_mapping_and_profile_boundaries(): void
    {
        $this->get('/api/v1/orders/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=challenge&hub.challenge=123')->assertOk()->assertContent('123');
        $this->webhook($this->message(), 'bad')->assertForbidden();
        $this->webhook($this->message(), channel: '654322')->assertOk();
        $unknown = $this->message();
        $unknown['messages'][0]['from'] = '919000009999';
        $this->webhook($unknown)->assertOk();
        $this->assertSame(0, IndustryOrder::count());
        config(['industry_orders.enabled' => false]);
        $this->webhook($this->message())->assertForbidden();
        $this->get(route('ai.orders.index'))->assertForbidden();
        config(['industry_orders.enabled' => true]);
        DB::table('company_industry_settings')->where('company_id', $this->actor->companyId)
            ->update(['profile_key' => 'opticals', 'subtype' => 'lens_manufacturing']);
        $this->webhook($this->message())->assertOk();
        $this->assertSame(0, IndustryOrder::count());
        $this->get(route('ai.orders.index'))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_stock_credit_pack_size_and_price_changes_block_before_posting(): void
    {
        $order = $this->read();
        $count = fn () => array_map(fn ($table) => DB::table($table)->where('company_id', $this->actor->companyId)->count(),
            ['ai_action_proposals', 'sales', 'stock_movements', 'account_open_items', 'journal_entries']);
        $before = $count();
        $review = fn ($items) => $this->engine->review($this->actor, $order->id, $items);
        $blocked = function ($operation, $reason) {
            try {
                $operation();
                $this->fail('Expected validation failure.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        };
        $blocked(fn () => $review([['quantity' => 3] + $this->items[0]]), 'Only 60 available');
        $blocked(fn () => $review([['pack_size' => 12] + $this->items[0]]), 'Pack size');
        $blocked(fn () => $review([['product' => 'Pepsi'] + $this->items[0]]), 'exact active product');
        $blocked(fn () => $review([['net_unit_price' => 1] + $this->items[0]]), 'array');
        $category = $this->product->tax_category_id;
        $this->product->forceFill(['tax_category_id' => null])->save();
        $blocked(fn () => $review($this->items), 'GST setup');
        $this->product->forceFill(['tax_category_id' => $category])->save();
        $this->customer->update(['credit_limit' => 1000]);
        $blocked(fn () => $review($this->items), 'Credit limit exceeded');
        $this->assertSame('extracted', $order->refresh()->status);
        $this->customer->update(['credit_limit' => 1500]);
        $review($this->items);
        $token = $order->refresh()->review_token;
        $this->product->update(['price' => 21]);
        $blocked(fn () => $this->engine->approve($this->actor, $order->id, $token), 'ERP data changed');
        $this->assertSame($before, $count());
        $this->assertEquals(60, $this->stock());
    }

    public function test_photo_review_combines_repeated_skus_and_rechecks_recipient(): void
    {
        $message = $this->message();
        $message['messages'][0]['type'] = 'image';
        $message['messages'][0]['image'] = ['id' => '99881'];
        $this->webhook($message)->assertOk();
        $order = IndustryOrder::sole();
        $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/Z7sAAAAASUVORK5CYII=');
        $items = [...$this->items, ...$this->items];
        Http::fake([
            '*/99881*' => Http::response(['file_size' => strlen($data), 'url' => 'https://lookaside.fbsbx.com/order']),
            'https://lookaside.fbsbx.com/order' => Http::response($data),
            '*/interactions' => Http::response(['status' => 'completed', 'output_text' => json_encode(['payment' => 'credit', 'items' => $items])]),
        ]);
        config(['industry_orders.daily_reads' => 0]);
        $this->post(route('ai.orders.update', [$order->id, 'read']))->assertSessionHasErrors('order');
        Http::assertNothingSent();
        $this->assertSame('new', $order->refresh()->status);
        config(['industry_orders.daily_reads' => 100]);
        $this->post(route('ai.orders.update', [$order->id, 'read']))->assertSessionHasNoErrors();
        $this->assertSame($items, $order->refresh()->extraction['items']);
        $this->post(route('ai.orders.update', [$order->id, 'review']), compact('items'))->assertSessionHasErrors('items');
        $this->assertSame('extracted', $order->refresh()->status);
        $this->customer->update(['wa_number' => '+919000000001']);
        $this->post(route('ai.orders.update', [$order->id, 'review']), compact('items'))->assertForbidden();
        $this->assertEquals(60, $this->stock());
    }

    public function test_voice_order_with_customer_alias_interstate_gst_and_uncertain_send(): void
    {
        $actor = $this->actor;
        $context = new CompanyContext($actor->companyId, $actor->branchId, $actor->financialYearId);
        DB::table('party_tax_profiles')->where('company_id', $actor->companyId)->where('party_type', 'customer')
            ->where('party_id', $this->customer->id)->update(['state_code' => '32']);
        app(\App\Services\Commercial\ProductAliasService::class)->create(['product_id' => $this->product->id,
            'party_type' => 'customer', 'party_id' => $this->customer->id, 'name' => 'Cola half litre'], $context, $actor->actorId);
        $message = $this->message();
        $message['messages'][0]['type'] = 'audio';
        $message['messages'][0]['audio'] = ['id' => '11667'];
        $this->webhook($message)->assertOk();
        $order = IndustryOrder::sole();
        $pcm = str_repeat(pack('v*', 4000, 0, 61536, 0), 4000);
        $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            .'data'.pack('V', strlen($pcm)).$pcm;
        $items = [['product' => 'Cola half litre'] + $this->items[0]];
        Http::fake([
            '*/11667*' => Http::response(['file_size' => strlen($wav), 'url' => 'https://lookaside.fbsbx.com/voice']),
            'https://lookaside.fbsbx.com/voice' => Http::response($wav),
            '*/interactions' => Http::response(['status' => 'completed', 'output_text' => json_encode(['payment' => 'credit', 'items' => $items])]),
            '*/654321/media' => Http::response(['id' => 'media2']),
            '*/654321/messages' => Http::response([], 503),
        ]);
        $this->engine->read($actor, $order->id);
        $this->engine->review($actor, $order->id, $order->refresh()->extraction['items']);
        $first = $order->refresh()->review_token;
        $this->engine->edit($actor, $order->id, $first);
        $this->engine->review($actor, $order->id, $items);
        $this->assertNotSame($first, $order->refresh()->review_token);
        $this->post(route('ai.orders.update', [$order->id, 'approve']), ['review_token' => $first])->assertStatus(409);
        $this->post(route('ai.orders.update', [$order->id, 'approve']), ['review_token' => $order->review_token])->assertSessionHasNoErrors();
        $this->assertSame('posted', $order->refresh()->status);
        $doc = app(\App\Services\Documents\DocumentRenderingService::class)->dto('sale', $order->sale_id, $context);
        $this->assertEquals(96, $doc['lines'][0]['igst']);
        $this->assertEquals(0, $doc['lines'][0]['cgst']);
        $this->assertEquals(0, $doc['lines'][0]['sgst']);
        $send = route('ai.orders.update', [$order->id, 'send']);
        $this->post($send)->assertSessionHasErrors('send');
        $this->assertSame('unknown', $order->refresh()->status);
        $this->post($send)->assertNotFound();
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/messages')));
        $this->assertEquals(12, $this->stock());
    }
}

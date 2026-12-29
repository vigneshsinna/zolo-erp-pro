<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OpticalWhatsappWebhookController;
use App\Http\Controllers\OpticalOrderSheetController;
use App\Models\OpticalIntakeItem;
use App\Models\User;
use App\Services\Optical\OpticalOrderIntakeExtractor;
use App\Services\Optical\OpticalRegisterRules;
use App\Services\Platform\CompanyContext;
use App\Support\Database\SchemaCache;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CompanyContextTestCase;

class OpticalOrderIntakeAutomationTest extends CompanyContextTestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('commercial.enabled', true);
        Storage::fake('ai_private');

        if (!Schema::hasTable('company_industry_settings')) {
            Schema::create('company_industry_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();
                $table->string('profile_key', 60);
                $table->string('subtype', 60)->nullable();
                $table->json('settings_json')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('title');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('product_types')) {
            Schema::create('product_types', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('name');
                $table->timestamps();
            });
        }

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'is_active')) $table->boolean('is_active')->default(true);
            if (!Schema::hasColumn('customers', 'city')) $table->string('city')->nullable();
            if (!Schema::hasColumn('customers', 'phone_number')) $table->string('phone_number')->nullable();
            if (!Schema::hasColumn('customers', 'wa_number')) $table->string('wa_number')->nullable();
        });

        (require database_path('migrations/2026_12_22_000001_create_optical_intake_queue_table.php'))->up();
        app(SchemaCache::class)->flush();

        $this->operator = User::findOrFail(1);

        DB::table('company_industry_settings')->updateOrInsert(
            ['company_id' => $this->company->id],
            ['profile_key' => 'opticals', 'subtype' => 'optical_lab', 'settings_json' => json_encode([])]
        );
        DB::table('company_industry_settings')->updateOrInsert(
            ['company_id' => $this->other->id],
            ['profile_key' => 'textile', 'subtype' => 'trading', 'settings_json' => json_encode([])]
        );
        DB::table('customers')->insert([
            'id' => 11, 'company_id' => $this->company->id, 'name' => 'Lensmart', 'city' => 'Peroorkada',
            'phone_number' => '9876543210', 'wa_number' => '919876543210', 'is_active' => true,
        ]);
        DB::table('brands')->insert([
            'id' => 1, 'company_id' => $this->company->id, 'title' => 'GKB', 'is_active' => true,
        ]);
        DB::table('product_types')->insert([
            'id' => 1, 'company_id' => $this->company->id, 'name' => 'KBF-HMC',
        ]);
    }

    public function test_gemini_extractor_normalizes_rx_and_flags_missing_axis(): void
    {
        config()->set('optical_intake.gemini.api_key', 'test-gemini-key');
        config()->set('optical_intake.nvidia.api_key', null);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1/interactions' => Http::response([
                'output_text' => json_encode([
                    'transcript' => 'Lensmart Peroorkada KBF HMC GKB',
                    'overall_confidence' => 0.92,
                    'orders' => [
                        [
                            'sheet_ord_no' => '01',
                            'customer_text' => 'Lensmart Peroorkada',
                            'brand_text' => 'GKB',
                            'type_text' => 'KBF-HMC',
                            'src_unc' => '65 thin',
                            'dia' => '65',
                            'is_pair' => false,
                            'rate' => 450,
                            'customer_order_no' => '6670',
                            'remark' => 'Urgent',
                            'confidence' => 0.92,
                            'uncertain_fields' => [],
                            'eyes' => [
                                're' => ['sph' => '', 'cyl' => '', 'axis' => '', 'addition' => ''],
                                'le' => ['sph' => '-2.00', 'cyl' => '-1.00', 'axis' => '', 'addition' => '3.00'],
                            ],
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
            ], 200),
        ]);

        $ctx = new CompanyContext($this->company->id, $this->branch->id, $this->year->id);
        $res = app(OpticalOrderIntakeExtractor::class)->extractFromBinary(
            context: $ctx,
            binary: 'fake-jpeg-bytes',
            mime: 'image/jpeg',
            mediaKind: 'image',
            requestedProvider: 'gemini',
        );

        Http::assertSent(function ($req): bool {
            return $req->hasHeader('x-goog-api-key', 'test-gemini-key')
                && $req->hasHeader('Api-Revision', '2026-05-20')
                && ($req['model'] ?? '') === 'gemini-4-hydrogen';
        });

        $this->assertSame('gemini', $res['provider']);
        $this->assertCount(1, $res['rows']);
        $row = $res['rows'][0];
        $this->assertSame('11', $row['customer_id']);
        $this->assertSame('1', $row['brand_id']);
        $this->assertSame('1', $row['product_type_id']);
        $this->assertFalse($row['is_pair']);
        $this->assertSame('-2.00', $row['eyes']['le']['sph']);
        $this->assertSame('+3.00', $row['eyes']['le']['addition']);
        $this->assertSame('65', $row['dia']);
        $this->assertContains('le.axis', $row['uncertain_fields']);
    }

    public function test_only_exact_matches_preselect_ids_and_sender_conflicts_need_confirmation(): void
    {
        config()->set('optical_intake.gemini.api_key', 'test-gemini-key');
        DB::table('product_types')->insert(['id' => 2, 'company_id' => $this->company->id, 'name' => 'Progressive']);
        DB::table('customers')->insert([
            'id' => 12, 'company_id' => $this->company->id, 'name' => 'Other shop', 'is_active' => true,
        ]);
        Http::fake(['*' => Http::response(['output_text' => json_encode(['orders' => [
            ['customer_text' => 'Lensmarrt Peroorkada', 'type_text' => 'Progresive', 'brand_text' => 'GK'],
            ['customer_text' => 'Lensmart', 'type_text' => 'Prog', 'brand_text' => 'GKB'],
            ['customer_text' => 'Other shop', 'type_text' => 'KBF-HMC'],
        ]])])]);
        $ctx = new CompanyContext($this->company->id, $this->branch->id, $this->year->id);
        $extractor = app(OpticalOrderIntakeExtractor::class);
        $result = $extractor->extractFromBinary($ctx, 'data', 'image/png', 'image', 'gemini');
        [$fuzzy, $exact] = $result['rows'];
        $this->assertSame('', $fuzzy['customer_id']);
        $this->assertSame('', $fuzzy['product_type_id']);
        $this->assertSame('', $fuzzy['brand_id']);
        $this->assertSame('Lensmarrt Peroorkada', $fuzzy['customer_text']);
        $this->assertSame('Progresive', $fuzzy['type_text']);
        $this->assertSame(11, $fuzzy['matches']['customer_id']['candidates'][0]['id']);
        $this->assertSame(2, $fuzzy['matches']['product_type_id']['candidates'][0]['id']);
        $this->assertContains('customer_id', $fuzzy['uncertain_fields']);
        $this->assertContains('product_type_id', $fuzzy['uncertain_fields']);
        $this->assertSame('11', $exact['customer_id']);
        $this->assertSame('2', $exact['product_type_id']);
        $this->assertSame('1', $exact['brand_id']);
        $sent = $extractor->extractFromBinary($ctx, 'data', 'image/png', 'image', 'gemini', '919876543210');
        $this->assertSame('', $sent['rows'][0]['customer_id']);
        $this->assertSame('', $sent['rows'][2]['customer_id']);
        $this->assertCount(2, $sent['rows'][2]['matches']['customer_id']['candidates']);
    }

    public function test_reviewed_type_snapshot_works_without_a_stock_sku_and_can_be_revoked(): void
    {
        $ctx = new CompanyContext($this->company->id, $this->branch->id, $this->year->id);
        Schema::create('ai_action_proposals', function (Blueprint $table) {
            $table->uuid('id');
            $table->integer('company_id');
            $table->integer('branch_id');
            $table->integer('version');
            $table->string('status');
        });
        (require database_path('migrations/2026_12_28_000001_create_optical_register_records.php'))->up();
        (require database_path('migrations/2026_12_28_000002_add_governance_columns_to_optical_register_matches.php'))->up();
        $migration = require database_path('migrations/2026_12_29_000001_snapshot_optical_register_product_type.php');
        $migration->up();
        $scope = ['company_id' => $ctx->companyId, 'branch_id' => $ctx->branchId];
        $proposal = (string) \Illuminate\Support\Str::uuid();
        DB::table('ai_action_proposals')->insert($scope + ['id' => $proposal, 'version' => 1, 'status' => 'approved']);
        $id = DB::table('optical_register_matches')->insertGetId($scope + [
            'proposal_id' => $proposal, 'customer_id' => 11, 'customer_key' => 'old shop',
            'type_key' => 'legacy shorthand', 'product_type_id' => 1,
        ]);
        $rules = app(OpticalRegisterRules::class);
        $resolve = fn () => $rules->resolveType($ctx, 'legacy shorthand', $rules->typePool($ctx));
        $this->assertSame('unmatched', $resolve()['status']);
        DB::table('optical_register_matches')->where('id', $id)->update(['approved_by' => 1, 'approved_at' => now()]);
        $this->assertSame('needs_confirmation', $resolve()['status']);
        $this->assertNull($resolve()['id']);
        $this->assertSame(1, $resolve()['candidates'][0]['id']);
        $this->assertTrue($rules->revokeAlias($ctx, $id, 1, 'Incorrect'));
        $this->assertSame('unmatched', $resolve()['status']);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('optical_register_matches', 'product_type_id'));
    }

    public function test_nvidia_extractor_parses_chat_completions_json(): void
    {
        config()->set('optical_intake.gemini.api_key', null);
        config()->set('optical_intake.nvidia.api_key', 'test-nv-key');

        Http::fake([
            'https://integrate.api.nvidia.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => "```json\n" . json_encode([
                                'transcript' => '',
                                'overall_confidence' => 0.88,
                                'orders' => [
                                    [
                                        'sheet_ord_no' => '02',
                                        'customer_text' => 'Lensmart',
                                        'brand_text' => 'GKB',
                                        'type_text' => 'KBF-HMC',
                                        'is_pair' => true,
                                        'eyes' => [
                                            're' => ['sph' => '+1.00', 'cyl' => '0.00', 'axis' => '', 'addition' => ''],
                                            'le' => ['sph' => '+1.00', 'cyl' => '0.00', 'axis' => '', 'addition' => ''],
                                        ],
                                        'confidence' => 0.88,
                                    ],
                                ],
                            ]) . "\n```",
                        ],
                    ],
                ],
            ], 200),
        ]);

        $ctx = new CompanyContext($this->company->id, $this->branch->id, $this->year->id);
        $res = app(OpticalOrderIntakeExtractor::class)->extractFromBinary(
            context: $ctx,
            binary: 'fake-png',
            mime: 'image/png',
            mediaKind: 'image',
            requestedProvider: 'auto',
        );

        $this->assertSame('nvidia', $res['provider']);
        $this->assertCount(1, $res['rows']);
        $this->assertTrue($res['rows'][0]['is_pair']);
    }

    public function test_whatsapp_webhook_verifies_challenge_rejects_bad_sig_and_ingests_via_n8n(): void
    {
        config()->set('optical_intake.whatsapp.verify_token', 'my-verify-tok');
        config()->set('optical_intake.whatsapp.n8n_secret', 'n8n-secret-123');
        config()->set('optical_intake.whatsapp.app_secret', 'meta-secret-xyz');
        config()->set('optical_intake.whatsapp.default_company_id', $this->company->id);
        config()->set('optical_intake.gemini.api_key', 'test-gemini-key');

        Http::fake([
            'https://generativelanguage.googleapis.com/v1/interactions' => Http::response([
                'output_text' => json_encode([
                    'transcript' => 'One pair GKB KBF',
                    'overall_confidence' => 0.9,
                    'orders' => [
                        [
                            'sheet_ord_no' => '01',
                            'customer_text' => '',
                            'brand_text' => 'GKB',
                            'type_text' => 'KBF-HMC',
                            'is_pair' => true,
                            'eyes' => [
                                're' => ['sph' => '-1.00', 'cyl' => '', 'axis' => '', 'addition' => ''],
                                'le' => ['sph' => '-1.00', 'cyl' => '', 'axis' => '', 'addition' => ''],
                            ],
                            'confidence' => 0.9,
                        ],
                    ],
                ]),
            ], 200),
        ]);

        $controller = app(OpticalWhatsappWebhookController::class);

        // 1. Verify challenge
        $vReq = Request::create('/api/v1/optical/whatsapp/webhook?hub_mode=subscribe&hub_verify_token=my-verify-tok&hub_challenge=abc999', 'GET');
        $vRes = $controller->verify($vReq);
        $this->assertSame(200, $vRes->getStatusCode());
        $this->assertSame('abc999', $vRes->getContent());

        // 2. Reject unsigned POST
        $badReq = Request::create('/api/v1/optical/whatsapp/webhook', 'POST', []);
        $this->assertSame(403, $controller->handle($badReq)->getStatusCode());

        // 3. Reject non-optical company via n8n
        $nonOptReq = Request::create('/api/v1/optical/whatsapp/webhook', 'POST', [
            'company_id' => $this->other->id,
            'media_mime' => 'image/jpeg',
            'media_base64' => base64_encode('img-bytes'),
        ]);
        $nonOptReq->headers->set('X-Zolo-Webhook-Secret', 'n8n-secret-123');
        $this->assertSame(403, $controller->handle($nonOptReq)->getStatusCode());

        // 4. Accept valid n8n forward & match customer by sender_phone
        $okReq = Request::create('/api/v1/optical/whatsapp/webhook', 'POST', [
            'company_id' => $this->company->id,
            'sender_phone' => '919876543210',
            'external_message_id' => 'wamid.test.001',
            'media_mime' => 'image/jpeg',
            'media_base64' => base64_encode('img-bytes'),
            'original_filename' => 'sheet.jpg',
        ]);
        $okReq->headers->set('X-Zolo-Webhook-Secret', 'n8n-secret-123');
        $okRes = $controller->handle($okReq);
        $this->assertSame(200, $okRes->getStatusCode());
        $body = $okRes->getData(true);
        $this->assertTrue($body['ok']);
        $this->assertSame('extracted', $body['status']);
        $this->assertSame(1, $body['row_count']);

        $saved = OpticalIntakeItem::findOrFail($body['intake_id']);
        $this->assertSame(11, (int) $saved->matched_customer_id);
        $this->assertSame('whatsapp', $saved->source);
        Storage::disk('ai_private')->assertExists($saved->media_path);

        // 5. Idempotent replay returns same record
        $dupRes = $controller->handle($okReq);
        $this->assertSame($body['intake_id'], $dupRes->getData(true)['intake_id']);
        $this->assertSame(1, OpticalIntakeItem::count());
    }

    public function test_non_optical_company_blocked_on_intake_queue_endpoint(): void
    {
        $nonOptCtx = new CompanyContext($this->other->id, $this->branch->id, $this->year->id);
        $req = Request::create('/commercial/optical/order-sheet/intake/queue', 'GET');
        $req->setUserResolver(fn () => $this->operator);
        $req->attributes->set(CompanyContext::class, $nonOptCtx);

        $this->expectException(HttpException::class);
        app(OpticalOrderSheetController::class)->intakeQueue($req);
    }
}

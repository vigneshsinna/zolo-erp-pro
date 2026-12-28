<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Commercial;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Ai\Services\PurchasePreparationHandoffService;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 08 acceptance tests covering controlled preparation handoff into
 * existing ActionProposalService and ActionApprovalService (P01–P05).
 */
final class ControlledPreparationHandoffTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;
    private Supplier $supplier;
    private Warehouse $warehouse;
    private Product $product;
    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->company = Company::create([
            'legal_name' => 'P08 Handoff Mills',
            'code' => 'P08-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P08 Admin', 'email' => Str::uuid() . '@p08.test', 'phone' => '9800000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        $this->unit = Unit::forceCreate([
            'company_id' => $this->company->id, 'unit_code' => 'KG' . strtoupper(Str::random(4)), 'unit_name' => 'Kilogram', 'is_active' => true,
        ]);
        $category = Category::forceCreate(['company_id' => $this->company->id, 'name' => 'P08 Yarn', 'is_active' => true]);
        $this->supplier = Supplier::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P08 Yarn Supplier', 'company_name' => 'P08 Yarn Supplier',
            'phone_number' => '9800000099', 'address' => 'Erode', 'city' => 'Erode', 'country' => 'India', 'is_active' => true,
        ]);
        $this->warehouse = Warehouse::forceCreate([
            'company_id' => $this->company->id, 'branch_id' => $this->branchId,
            'name' => 'P08 Main WH', 'address' => 'Erode', 'is_active' => true,
        ]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'P08 Cotton Yarn', 'code' => 'P08-SKU-' . strtoupper(Str::random(4)),
            'type' => 'standard', 'barcode_symbology' => 'code128', 'category_id' => $category->id,
            'cost' => 250, 'price' => 320,
            'unit_id' => $this->unit->id, 'purchase_unit_id' => $this->unit->id, 'sale_unit_id' => $this->unit->id,
            'is_active' => true, 'qty' => 10,
        ]);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.preparation_handoff_enabled' => true,
            'ai_actions.foundation_enabled' => true,
            'ai_actions.execution_enabled' => false,
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function test_initial_chat_enters_governed_purchase_workflow_and_replays_once(bool $cancel): void
    {
        config(['erp_ai.conversation_enabled' => true, 'erp_ai.runtime_skills_enabled' => true,
            'erp_ai.atomic_turn_receipts_enabled' => true, 'erp_ai.turn_orchestrator_enabled' => true]);
        $this->actingAs($this->admin)->withSession(['company_id' => $this->company->id,
            'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId]);
        $payload = ['message' => 'Prepare a purchase order', 'client_turn_id' => (string) Str::uuid()];
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
        $this->postJson(route('ai.chat'), $payload)->assertForbidden();
        $this->assertDatabaseMissing('ai_workflow_tasks', ['company_id' => $this->company->id]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, false);
        $reply = $this->postJson(route('ai.chat'), $payload)->assertOk()
            ->assertJsonPath('skill.id', 'po-prepare')->assertJsonPath('workflow.action_key', 'purchase_order.create.v1');
        $id = $reply->json('workflow.task_id');
        $this->postJson(route('ai.chat'), $payload)->assertOk()->assertJsonPath('workflow.task_id', $id);
        $this->assertSame(1, DB::table('ai_workflow_tasks')->where('company_id', $this->company->id)->count());
        $this->assertDatabaseMissing('ai_action_proposals', ['company_id' => $this->company->id]);
        $this->postJson(route('ai.chat'), ['thread_id' => $reply->json('thread_id'),
            'message' => 'Prepare a purchase order', 'client_turn_id' => (string) Str::uuid()])->assertConflict();
        $corrections = [];
        foreach ($this->validPoSlots() as $field => $value) {
            $corrections[] = ['field' => $field, 'value' => $value, 'confirmation' => 'user_edited'];
        }
        $this->patchJson('/ai/workflow-tasks/'.$id.'/inputs', [
            'expected_revision' => $reply->json('workflow.task_revision'), 'corrections' => $corrections,
        ])->assertOk();
        $this->postJson('/ai/workflow-tasks/'.$id.'/prepare-proposal')->assertCreated();
        $this->postJson('/ai/workflow-tasks/'.$id.'/prepare-proposal')->assertOk();
        $proposal = DB::table('ai_action_proposals')->where('thread_id', $reply->json('thread_id'))->sole();
        $this->assertSame('handoff', $proposal->source_channel);
        $this->assertSame('pending', $proposal->status);
        $approve = '/ai/proposals/'.$proposal->id.'/approve';
        if ($cancel) {
            $this->postJson('/ai/workflow-tasks/'.$id.'/cancel')->assertOk();
        } else {
            $this->postJson($approve, ['expected_version' => 1])->assertOk();
        }
        $this->postJson($approve, ['expected_version' => 1])->assertUnprocessable();
        $this->assertDatabaseHas('ai_action_proposals', ['id' => $proposal->id, 'status' => $cancel ? 'cancelled' : 'approved']);
        $this->assertSame($cancel ? 0 : 1, DB::table('ai_action_approvals')->where('proposal_id', $proposal->id)->count());
        $this->assertDatabaseMissing('purchases', ['company_id' => $this->company->id]);
        Http::assertNothingSent();
    }

    public function test_p01_recommendation_only_creates_zero_drafts_or_proposals(): void
    {
        $service = app(PurchasePreparationHandoffService::class);
        $principal = $this->principal();

        $res = $service->handoffPurchaseOrder(
            $principal,
            'What should we order for low stock yarn?',
            $this->validPoSlots(),
        );

        $this->assertSame('recommendation_only', $res['status']);
        $this->assertNull($res['proposal']);
        $this->assertSame(0, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());

        $this->assertFalse($service->isExplicitPreparationRequest('Do not prepare a purchase order'));
        $this->assertTrue($service->isExplicitPreparationRequest('Please prepare a purchase order'));

        // Deterministic replenishment calculation separates threshold, target, available, pending, MOQ, pack multiple
        $calc = $service->calculateReplenishment([
            'reorder_threshold' => '50',
            'target_stock' => '100',
            'available_stock' => '20',
            'pending_receipts' => '10',
            'moq' => '40',
            'pack_multiple' => '25',
            'lead_time_days' => 7,
        ]);
        $this->assertSame('30.00', $calc['projected_position']);
        $this->assertSame('75.00', $calc['recommended_qty']); // shortfall 70 rounded up to pack multiple 25 -> 75
        $this->assertSame(7, $calc['lead_time_days']);
    }

    public function test_p02_explicit_complete_po_creates_one_reviewable_proposal_and_zero_postings(): void
    {
        $beforePurchases = DB::table('purchases')->where('company_id', $this->company->id)->count();
        $res = app(PurchasePreparationHandoffService::class)->handoffPurchaseOrder(
            $this->principal(),
            'Prepare a purchase order for P08 Cotton Yarn',
            $this->validPoSlots(),
        );

        $this->assertSame('proposal_created', $res['status']);
        $this->assertFalse($res['replayed']);
        $this->assertSame('pending', $res['proposal']['status']);
        $this->assertSame(1, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
        $this->assertSame($beforePurchases, DB::table('purchases')->where('company_id', $this->company->id)->count());
    }

    public function test_p03_mixed_units_and_expired_prices_request_clarification_before_proposal(): void
    {
        $service = app(PurchasePreparationHandoffService::class);
        $principal = $this->principal();

        $mixed = $service->handoffPurchaseOrder($principal, 'Prepare a PO', $this->validPoSlots(), termMetadata: [
            ['product_id' => $this->product->id, 'unit' => 'kg'],
            ['product_id' => $this->product->id, 'unit' => 'bag'],
        ]);
        $this->assertSame('needs_clarification', $mixed['status']);
        $this->assertSame('MIXED_UNITS', $mixed['reason_code']);

        $expired = $service->handoffPurchaseOrder($principal, 'Prepare a PO', $this->validPoSlots(), termMetadata: [
            ['product_id' => $this->product->id, 'unit' => 'kg', 'price_expires_at' => '2020-01-01'],
        ]);
        $this->assertSame('needs_clarification', $expired['status']);
        $this->assertSame('EXPIRED_PRICE', $expired['reason_code']);

        $historical = $service->handoffPurchaseOrder($principal, 'Prepare a PO', $this->validPoSlots(), termMetadata: [
            ['product_id' => $this->product->id, 'unit' => 'kg', 'price_basis' => 'historical', 'historical_confirmed' => false],
        ]);
        $this->assertSame('needs_clarification', $historical['status']);
        $this->assertSame('HISTORICAL_PRICE_CONFIRMATION_REQUIRED', $historical['reason_code']);

        $this->assertSame(0, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
    }

    public function test_p04_replay_after_uncertain_preparation_reuses_existing_proposal_without_duplicate(): void
    {
        $service = app(PurchasePreparationHandoffService::class);
        $principal = $this->principal();

        $first = $service->handoffPurchaseOrder($principal, 'Prepare a purchase order', $this->validPoSlots());
        $second = $service->handoffPurchaseOrder($principal, 'Prepare a purchase order', $this->validPoSlots());

        $this->assertSame('proposal_created', $first['status']);
        $this->assertSame('proposal_reused', $second['status']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['proposal']['id'], $second['proposal']['id']);
        $this->assertSame(1, DB::table('ai_action_proposals')->where('company_id', $this->company->id)->count());
    }

    public function test_read_only_turn_cannot_reuse_a_prior_handoff(): void
    {
        $service = app(PurchasePreparationHandoffService::class);
        $principal = $this->principal();
        $service->handoffPurchaseOrder($principal, 'Prepare a purchase order', $this->validPoSlots());
        $this->expectException(AuthorizationException::class);
        $service->handoffPurchaseOrder(
            $principal->withTurnScope(\App\Ai\DTOs\AiTurnScope::readOnly('sdk')),
            'Prepare a purchase order', $this->validPoSlots(),
        );
    }

    public function test_p05_changed_product_price_or_revoked_role_blocks_stale_confirmation(): void
    {
        $service = app(PurchasePreparationHandoffService::class);
        $principal = $this->principal();
        $created = $service->handoffPurchaseOrder($principal, 'Prepare a purchase order', $this->validPoSlots());
        $proposalId = $created['proposal']['id'];

        // Standard approval must also reject stale handoff proposals.
        DB::table('products')->where('id', $this->product->id)->update(['cost' => 310, 'updated_at' => now()->addSecond()]);
        try {
            app(\App\Ai\Services\ActionApprovalService::class)->approve($principal, $proposalId, 1);
            $this->fail('Expected ValidationException due to changed source price.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('changed since preview', $e->getMessage());
        }

        // Revoked role blocks approval too
        $viewerRole = max(3, (int) DB::table('roles')->max('id') + 1);
        DB::table('roles')->insert(['id' => $viewerRole, 'name' => 'P08 Viewer', 'guard_name' => 'web', 'is_active' => true]);
        DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->admin->id)
            ->update(['role_id_override' => $viewerRole]);
        $this->expectException(AuthorizationException::class);
        $service->approveProposalSafely($principal, $proposalId, 1);
    }

    public function test_phase08_rollback_flag_disables_handoff_while_existing_proposals_remain_pending(): void
    {
        $service = app(PurchasePreparationHandoffService::class);
        $principal = $this->principal();
        $created = $service->handoffPurchaseOrder($principal, 'Prepare a purchase order', $this->validPoSlots());
        $this->assertSame('pending', $created['proposal']['status']);

        config(['erp_ai.preparation_handoff_enabled' => false]);
        $blocked = $service->handoffPurchaseOrder($principal, 'Prepare a purchase order', $this->validPoSlots());
        $this->assertSame('handoff_disabled', $blocked['status']);
        $this->assertSame('pending', DB::table('ai_action_proposals')->where('id', $created['proposal']['id'])->value('status'));
    }

    /** @return array<string, mixed> */
    private function validPoSlots(): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'date' => now()->toDateString(),
            'payment_terms_type' => 'credit',
            'credit_days' => 30,
            'items' => [[
                'product_id' => $this->product->id,
                'qty' => '10',
                'net_unit_cost' => '250.00',
                'purchase_unit_id' => $this->unit->id,
            ]],
        ];
    }

    private function principal(): AiPrincipal
    {
        return app(AiPrincipalFactory::class)->createForUser($this->admin->id, $this->company->id, $this->branchId, $this->fyId);
    }
}

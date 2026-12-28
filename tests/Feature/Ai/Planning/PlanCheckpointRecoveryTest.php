<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Planning\PlanCheckpointService;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 09 acceptance tests covering durable checkpoint leases, crash recovery,
 * existing-effect reconciliation, stale-worker rejection, revocation, and expiry (R01–R04).
 */
final class PlanCheckpointRecoveryTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'legal_name' => 'P09 Recovery Mills',
            'code' => 'P09-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P09 Admin', 'email' => Str::uuid() . '@p09.test', 'phone' => '9900000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        config(['erp_ai.enabled' => true, 'erp_ai.plan_checkpoints_enabled' => true]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
    }

    public function test_r01_crash_before_dispatch_allows_safe_lease_recovery(): void
    {
        $service = app(PlanCheckpointService::class);
        $principal = $this->principal();
        $cp = $service->create($principal, 'inventory-review', 1);

        $first = $service->claimLease($principal, $cp['id'], 'worker-a', leaseSeconds: 60);
        $this->assertSame('claimed', $first['outcome']);

        // Simulate worker-a crashing before dispatch so lease expires
        DB::table('ai_plan_checkpoints')->where('id', $cp['id'])->update(['lease_expires_at' => now('UTC')->subSecond()]);
        $reclaimed = $service->reclaimStaleLeases($this->company->id);
        $this->assertSame(1, $reclaimed);

        $second = $service->claimLease($principal, $cp['id'], 'worker-b', leaseSeconds: 60);
        $this->assertSame('claimed', $second['outcome']);
        $this->assertSame($first['revision'] + 1, $second['revision']);
        $this->assertSame(2, (int) $second['checkpoint']['attempt_count']);
    }

    public function test_r02_crash_after_effect_before_finalization_reconciles_existing_effect_without_repeat(): void
    {
        $service = app(PlanCheckpointService::class);
        $principal = $this->principal();
        $cp = $service->create($principal, 'inventory-review', 1, effectKey: 'eff-' . Str::random(8));
        $claim = $service->claimLease($principal, $cp['id'], 'worker-b', leaseSeconds: 60);

        $reconciled = $service->reconcileExistingEffect(
            $principal,
            $cp['id'],
            'worker-b',
            $claim['revision'],
            static fn (): array => ['receipt_id' => 'rcpt-existing-1', 'source_tool' => 'inventory.stock_summary.v1'],
        );

        $this->assertSame('reconciled_existing', $reconciled['outcome']);
        $this->assertSame('completed', DB::table('ai_plan_checkpoints')->where('id', $cp['id'])->value('status'));
    }

    public function test_r03_two_workers_resume_same_plan_one_owner_and_stale_worker_cannot_finalize(): void
    {
        $service = app(PlanCheckpointService::class);
        $principal = $this->principal();
        $cp = $service->create($principal, 'inventory-review', 1);

        $w1 = $service->claimLease($principal, $cp['id'], 'worker-1', leaseSeconds: 60);
        $w2 = $service->claimLease($principal, $cp['id'], 'worker-2', leaseSeconds: 60);
        $this->assertSame('claimed', $w1['outcome']);
        $this->assertSame('already_leased', $w2['outcome']);

        // Expire worker-1 lease and let worker-2 take over
        DB::table('ai_plan_checkpoints')->where('id', $cp['id'])->update(['lease_expires_at' => now('UTC')->subSecond()]);
        $w2Takeover = $service->claimLease($principal, $cp['id'], 'worker-2', leaseSeconds: 60);
        $this->assertSame('claimed', $w2Takeover['outcome']);

        // Stale worker-1 MUST fail compare-and-set finalization
        $staleOk = $service->finalizeStep($principal, $cp['id'], 'worker-1', $w1['revision'], 'low_stock', ['ok' => true]);
        $this->assertFalse($staleOk);

        // Current owner worker-2 succeeds
        $ownerOk = $service->finalizeStep($principal, $cp['id'], 'worker-2', $w2Takeover['revision'], 'low_stock', ['ok' => true], markCompleted: true);
        $this->assertTrue($ownerOk);
        $this->assertSame('completed', DB::table('ai_plan_checkpoints')->where('id', $cp['id'])->value('status'));
    }

    public function test_r04_revoked_access_expired_and_incompatible_version_pause_or_deny(): void
    {
        $service = app(PlanCheckpointService::class);
        $principal = $this->principal();

        // Incompatible plan version -> paused
        $cpVer = $service->create($principal, 'inventory-review', planVersion: 1);
        $verRes = $service->claimLease($principal, $cpVer['id'], 'w', expectedPlanVersion: 2);
        $this->assertSame('paused', $verRes['outcome']);
        $this->assertSame('INCOMPATIBLE_PLAN_VERSION', $verRes['reason_code']);

        // Expired checkpoint -> expired
        $cpExp = $service->create($principal, 'inventory-review', planVersion: 1);
        DB::table('ai_plan_checkpoints')->where('id', $cpExp['id'])->update(['expires_at' => now('UTC')->subSecond()]);
        $expRes = $service->claimLease($principal, $cpExp['id'], 'w');
        $this->assertSame('expired', $expRes['outcome']);

        // Revoked user -> denied + paused
        $cpRev = $service->create($principal, 'inventory-review', planVersion: 1);
        DB::table('users')->where('id', $this->admin->id)->update(['is_active' => false]);
        $revRes = $service->claimLease($principal, $cpRev['id'], 'w');
        $this->assertSame('denied', $revRes['outcome']);
        $this->assertSame('PERMISSION_REVOKED', $revRes['reason_code']);
    }

    public function test_completed_plan_remains_terminal_and_expired_plan_cannot_finish(): void
    {
        $service = app(PlanCheckpointService::class);
        $principal = $this->principal();
        foreach ([true, false] as $complete) {
            $id = $service->create($principal, 'inventory-review')['id'];
            $claim = $service->claimLease($principal, $id, 'worker');
            $finish = fn () => $service->finalizeStep($principal, $id, 'worker', $claim['revision'], 'stock', [], true);
            if ($complete) {
                $this->assertTrue($finish());
            }
            DB::table('ai_plan_checkpoints')->where('id', $id)->update(['expires_at' => now('UTC')->subSecond()]);
            $this->assertFalse($finish());
            $this->assertSame($complete ? 'terminal' : 'expired', $service->claimLease($principal, $id, 'worker')['outcome']);
        }
    }

    public function test_phase09_rollback_flag_preserves_existing_checkpoints(): void
    {
        $service = app(PlanCheckpointService::class);
        $cp = $service->create($this->principal(), 'inventory-review', 1);
        config(['erp_ai.plan_checkpoints_enabled' => false]);
        $this->assertSame('disabled', $service->claimLease($this->principal(), $cp['id'], 'w')['outcome']);
        $this->assertSame('pending', DB::table('ai_plan_checkpoints')->where('id', $cp['id'])->value('status'));
    }

    private function principal(): AiPrincipal
    {
        return app(AiPrincipalFactory::class)->createForUser($this->admin->id, $this->company->id, $this->branchId, $this->fyId);
    }
}

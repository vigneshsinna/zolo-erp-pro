<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\Contracts\AiPrincipalAuthorizerInterface;
use App\Ai\DTOs\AiPrincipal;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Durable compare-and-set checkpoints and lease recovery for long-running or
 * paused AI plans. Never stores private reasoning, raw prompts, or secrets.
 */
final class PlanCheckpointService
{
    public function __construct(
        private readonly AiPrincipalAuthorizerInterface $authorizer,
    ) {}

    /** @return array<string, mixed> */
    public function create(
        AiPrincipal $principal,
        string $skillId,
        int $planVersion = 1,
        ?string $threadId = null,
        ?string $effectKey = null,
        int $ttlMinutes = 30,
    ): array {
        if (!$this->enabled()) {
            throw new \LogicException('AI plan checkpoints are disabled.');
        }
        $id = (string) Str::uuid();
        $now = now('UTC');

        DB::table('ai_plan_checkpoints')->insert([
            'id' => $id,
            'actor_id' => $principal->actorId,
            'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId,
            'financial_year_id' => $principal->financialYearId,
            'thread_id' => $threadId,
            'skill_id' => $skillId,
            'plan_version' => $planVersion,
            'status' => 'pending',
            'revision' => 1,
            'completed_steps_json' => json_encode([], JSON_THROW_ON_ERROR),
            'evidence_refs_json' => json_encode([], JSON_THROW_ON_ERROR),
            'resume_cursor' => null,
            'effect_key' => $effectKey,
            'lease_owner' => null,
            'lease_expires_at' => null,
            'expires_at' => $now->copy()->addMinutes(max(1, $ttlMinutes)),
            'attempt_count' => 0,
            'last_error_code' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (array) DB::table('ai_plan_checkpoints')->where('id', $id)->first();
    }

    /**
     * Claim a compare-and-set worker lease after rechecking actor permissions,
     * expiry, and plan version compatibility.
     *
     * @return array{outcome: string, reason_code?: string, revision?: int, checkpoint?: array<string, mixed>}
     */
    public function claimLease(
        AiPrincipal $principal,
        string $checkpointId,
        string $workerId,
        int $leaseSeconds = 60,
        int $expectedPlanVersion = 1,
    ): array {
        if (!$this->enabled()) {
            return ['outcome' => 'disabled', 'reason_code' => 'CHECKPOINTS_DISABLED'];
        }

        return DB::transaction(function () use ($principal, $checkpointId, $workerId, $leaseSeconds, $expectedPlanVersion): array {
            $row = DB::table('ai_plan_checkpoints')
                ->where('id', $checkpointId)
                ->where('company_id', $principal->companyId)
                ->where('branch_id', $principal->branchId)
                ->where('financial_year_id', $principal->financialYearId)
                ->where('actor_id', $principal->actorId)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return ['outcome' => 'denied', 'reason_code' => 'CHECKPOINT_NOT_FOUND'];
            }

            if (in_array($row->status, ['completed', 'cancelled'], true)) {
                return ['outcome' => 'terminal', 'reason_code' => 'CHECKPOINT_' . strtoupper((string) $row->status)];
            }

            $now = now('UTC');
            if ((string) $row->expires_at <= $now->toDateTimeString()) {
                DB::table('ai_plan_checkpoints')->where('id', $row->id)->update([
                    'status' => 'expired',
                    'lease_owner' => null,
                    'lease_expires_at' => null,
                    'last_error_code' => 'CHECKPOINT_EXPIRED',
                    'updated_at' => $now,
                ]);

                return ['outcome' => 'expired', 'reason_code' => 'CHECKPOINT_EXPIRED'];
            }

            $refreshed = $this->authorizer->refresh($principal);
            if (!$refreshed->isActive) {
                DB::table('ai_plan_checkpoints')->where('id', $row->id)->update([
                    'status' => 'paused',
                    'lease_owner' => null,
                    'lease_expires_at' => null,
                    'last_error_code' => 'PERMISSION_REVOKED',
                    'updated_at' => $now,
                ]);

                return ['outcome' => 'denied', 'reason_code' => 'PERMISSION_REVOKED'];
            }

            if ((int) $row->plan_version !== $expectedPlanVersion) {
                DB::table('ai_plan_checkpoints')->where('id', $row->id)->update([
                    'status' => 'paused',
                    'lease_owner' => null,
                    'lease_expires_at' => null,
                    'last_error_code' => 'INCOMPATIBLE_PLAN_VERSION',
                    'updated_at' => $now,
                ]);

                return ['outcome' => 'paused', 'reason_code' => 'INCOMPATIBLE_PLAN_VERSION'];
            }

            if ($row->status === 'leased' && $row->lease_expires_at !== null && (string) $row->lease_expires_at > $now->toDateTimeString()) {
                return ['outcome' => 'already_leased', 'reason_code' => 'LEASE_HELD'];
            }

            $newRevision = ((int) $row->revision) + 1;
            DB::table('ai_plan_checkpoints')
                ->where('id', $row->id)
                ->where('revision', (int) $row->revision)
                ->update([
                    'status' => 'leased',
                    'revision' => $newRevision,
                    'lease_owner' => $workerId,
                    'lease_expires_at' => $now->copy()->addSeconds(max(1, $leaseSeconds)),
                    'attempt_count' => ((int) $row->attempt_count) + 1,
                    'last_error_code' => null,
                    'updated_at' => $now,
                ]);

            $updated = (array) DB::table('ai_plan_checkpoints')->where('id', $row->id)->first();

            return [
                'outcome' => 'claimed',
                'revision' => $newRevision,
                'checkpoint' => $updated,
            ];
        }, 3);
    }

    /**
     * Strictly finalize a completed step only if the calling worker still holds
     * the unexpired lease at the exact revision. Stale workers return false.
     *
     * @param array<string, mixed> $evidenceRef
     */
    public function finalizeStep(
        AiPrincipal $principal,
        string $checkpointId,
        string $workerId,
        int $expectedRevision,
        string $stepKey,
        array $evidenceRef,
        bool $markCompleted = false,
    ): bool {
        return DB::transaction(function () use ($principal, $checkpointId, $workerId, $expectedRevision, $stepKey, $evidenceRef, $markCompleted): bool {
            $now = now('UTC');
            $row = DB::table('ai_plan_checkpoints')
                ->where('id', $checkpointId)
                ->where('company_id', $principal->companyId)
                ->where('branch_id', $principal->branchId)
                ->where('financial_year_id', $principal->financialYearId)
                ->where('actor_id', $principal->actorId)
                ->where('lease_owner', $workerId)
                ->where('revision', $expectedRevision)
                ->where('status', 'leased')
                ->where('expires_at', '>', $now)
                ->where('lease_expires_at', '>', $now)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return false;
            }

            $steps = json_decode((string) $row->completed_steps_json, true) ?: [];
            if (!in_array($stepKey, $steps, true)) {
                $steps[] = $stepKey;
            }
            $refs = json_decode((string) $row->evidence_refs_json, true) ?: [];
            $refs[$stepKey] = $evidenceRef;

            DB::table('ai_plan_checkpoints')
                ->where('id', $row->id)
                ->where('revision', $expectedRevision)
                ->update([
                    'status' => $markCompleted ? 'completed' : 'pending',
                    'revision' => $expectedRevision + 1,
                    'completed_steps_json' => json_encode($steps, JSON_THROW_ON_ERROR),
                    'evidence_refs_json' => json_encode($refs, JSON_THROW_ON_ERROR),
                    'resume_cursor' => $markCompleted ? null : $stepKey,
                    'lease_owner' => null,
                    'lease_expires_at' => null,
                    'updated_at' => $now,
                ]);

            return true;
        }, 3);
    }

    /**
     * Check whether a prior crashed attempt already produced its authoritative
     * effect/receipt before repeating work.
     *
     * @param Closure(): ?array<string, mixed> $effectLookup
     * @return array{outcome: string, effect?: array<string, mixed>}
     */
    public function reconcileExistingEffect(
        AiPrincipal $principal,
        string $checkpointId,
        string $workerId,
        int $expectedRevision,
        Closure $effectLookup,
    ): array {
        if (!$this->enabled()) {
            return ['outcome' => 'disabled'];
        }
        $existing = $effectLookup();
        if ($existing !== null) {
            $ok = $this->finalizeStep(
                $principal,
                $checkpointId,
                $workerId,
                $expectedRevision,
                'reconciled_effect',
                $existing,
                markCompleted: true,
            );

            return [
                'outcome' => $ok ? 'reconciled_existing' : 'stale_lease',
                'effect' => $ok ? $existing : null,
            ];
        }

        return ['outcome' => 'no_existing_effect'];
    }

    private function enabled(): bool
    {
        return config('erp_ai.enabled', false) && config('erp_ai.plan_checkpoints_enabled', false);
    }

    public function reclaimStaleLeases(int $companyId): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $now = now('UTC');
        $expired = DB::table('ai_plan_checkpoints')
            ->where('company_id', $companyId)
            ->where('status', 'leased')
            ->where('lease_expires_at', '<=', $now)
            ->where('expires_at', '<=', $now)
            ->update(['status' => 'expired', 'lease_owner' => null, 'lease_expires_at' => null, 'updated_at' => $now]);

        $requeued = DB::table('ai_plan_checkpoints')
            ->where('company_id', $companyId)
            ->where('status', 'leased')
            ->where('lease_expires_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->update(['status' => 'pending', 'lease_owner' => null, 'lease_expires_at' => null, 'updated_at' => $now]);

        return $expired + $requeued;
    }
}

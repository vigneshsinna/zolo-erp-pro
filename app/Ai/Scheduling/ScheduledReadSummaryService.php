<?php

declare(strict_types=1);

namespace App\Ai\Scheduling;

use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Capabilities\CapabilityExposurePolicy;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\AiTurnScope;
use App\Ai\Infrastructure\WorkerActorContext;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\ErpToolExecutor;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in, read-only scheduled summary runner behind AI_SCHEDULED_READ_SUMMARIES_ENABLED.
 * Reuses existing ai_scheduled_rules / ai_schedule_runs tables and WorkerActorContext.
 * Deduplicates each schedule window strictly via unique (rule_id, scheduled_for).
 * Never sends outbound messages, approves, posts, or creates proposals.
 */
final class ScheduledReadSummaryService
{
    public const TOOLS = [
        'inventory_summary' => 'inventory.stock_summary.v1',
        'receivables_summary' => 'receivables.outstanding.v1',
    ];

    public function authorized(AiPrincipal $principal, string $kind): bool
    {
        $key = self::TOOLS[$kind] ?? null;
        $descriptor = $key ? app(CapabilityCatalog::class)->find($key, 'read') : null;
        return $descriptor !== null && app(CapabilityExposurePolicy::class)->authorize(
            $principal->withTurnScope(AiTurnScope::readOnly('automation')), 'automation', $descriptor,
        );
    }

    public function __construct(
        private readonly WorkerActorContext $workerContext,
        private readonly ErpToolExecutor $toolExecutor,
        private readonly AiFeatureGate $featureGate,
    ) {}

    /**
     * @return array{status: string, run_id?: string, error_code?: string, tool_key?: string}
     */
    public function runWindow(int $companyId, string $ruleId, string $scheduledForUtc): array
    {
        if (!config('erp_ai.enabled', false)
            || !config('ai_infrastructure.scheduling.enabled', false)
            || !config('erp_ai.scheduled_read_summaries_enabled', false)
            || !$this->featureGate->isEnabledForCompany($companyId)) {
            return ['status' => 'disabled', 'error_code' => 'AI_SCHEDULE_DISABLED'];
        }

        $rule = DB::table('ai_scheduled_rules')
            ->where('company_id', $companyId)
            ->where('id', $ruleId)
            ->first();

        if (!$rule || !$rule->is_active) {
            return ['status' => 'disabled', 'error_code' => 'AI_SCHEDULE_INACTIVE'];
        }

        if ($rule->expires_at !== null && (string) $rule->expires_at <= now('UTC')->toDateTimeString()) {
            return ['status' => 'expired', 'error_code' => 'AI_SCHEDULE_EXPIRED'];
        }

        if ($rule->prepare_purchase_order || !isset(self::TOOLS[$rule->kind])) {
            return ['status' => 'denied', 'error_code' => 'AI_SCHEDULE_TOOL_FORBIDDEN'];
        }
        $runner = app(ScheduledRuleRunner::class);
        $claimed = $runner->claimDue($companyId, $ruleId, $scheduledForUtc);
        if (!$claimed) {
            $exists = DB::table('ai_schedule_runs')->where('company_id', $companyId)
                ->where('rule_id', $ruleId)->where('scheduled_for', $scheduledForUtc)->exists();
            return ['status' => $exists ? 'duplicate_window' : 'not_due'];
        }
        $runner->run($companyId, $claimed['id']);
        $run = DB::table('ai_schedule_runs')->where('company_id', $companyId)->where('id', $claimed['id'])->first();
        return ['status' => $run->status, 'run_id' => $run->id, 'error_code' => $run->error_code,
            'tool_key' => json_decode($run->result_json ?? '{}', true)['tool_key'] ?? null];
    }

    // Called inside ScheduledRuleRunner's transaction after locking the queued run and rule.
    public function executeClaimed(object $rule, object $run): array
    {
        $companyId = (int) $rule->company_id;
        $runId = $run->id;
        $scheduledForUtc = $run->scheduled_for;
        $toolKey = self::TOOLS[$rule->kind] ?? null;
        $kind = $rule->kind;
        if (!$toolKey || $rule->prepare_purchase_order || $run->actor_id !== $rule->actor_id
            || !config('erp_ai.enabled') || !config('erp_ai.scheduled_read_summaries_enabled')
            || !$this->featureGate->isEnabledForCompany($companyId)) {
            $this->finish($companyId, $runId, 'cancelled', null, 'AI_SCHEDULE_DISABLED');
            return ['status' => 'cancelled'];
        }
        DB::table('ai_schedule_runs')->where('company_id', $companyId)->where('id', $runId)
            ->update(['started_at' => now('UTC')]);

        $reference = new AiPrincipal(
            actorId: (int) $rule->actor_id,
            companyId: $companyId,
            branchId: (int) $rule->branch_id,
            financialYearId: (int) $rule->financial_year_id,
            requestId: $runId,
        );

        try {
            return $this->workerContext->run($reference, function (AiPrincipal $principal) use ($companyId, $runId, $toolKey, $scheduledForUtc, $kind): array {
                $scoped = $principal->withTurnScope(AiTurnScope::readOnly('automation'));
                if (!$scoped->isActive || !$this->authorized($scoped, $kind)) {
                    $this->finish($companyId, $runId, 'failed', null, 'AI_SCHEDULE_PERMISSION_REVOKED');
                    return ['status' => 'failed', 'run_id' => $runId, 'error_code' => 'AI_SCHEDULE_PERMISSION_REVOKED'];
                }

                $input = $toolKey === 'inventory.stock_summary.v1' ? ['below_reorder_only' => true] : [];
                $result = $this->toolExecutor->execute($runId, $scoped, $toolKey, $input);

                if ($result->status !== 'ok') {
                    $code = $result->errorCode ?: 'AI_SCHEDULE_READ_FAILED';
                    $this->finish($companyId, $runId, 'failed', null, $code);
                    return ['status' => 'failed', 'run_id' => $runId, 'error_code' => $code];
                }

                $payload = [
                    'mode' => 'read_only_summary',
                    'tool_key' => $toolKey,
                    'scheduled_for_utc' => $scheduledForUtc,
                    'as_of' => $result->asOf,
                    'reconciled' => $result->reconciled,
                    'row_count' => $result->rowCount,
                    'summary' => array_intersect_key($result->data, array_flip([
                        'below_reorder_count', 'total_outstanding', 'currency', 'total_customers_with_dues',
                    ])),
                    'outbound_sends' => 0,
                    'proposals_created' => 0,
                ];
                $this->finish($companyId, $runId, 'completed', $payload, null);

                return ['status' => 'completed', 'run_id' => $runId, 'tool_key' => $toolKey];
            });
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->finish($companyId, $runId, 'failed', null, 'AI_SCHEDULE_PERMISSION_REVOKED');
            return ['status' => 'failed', 'run_id' => $runId, 'error_code' => 'AI_SCHEDULE_PERMISSION_REVOKED'];
        }
    }

    /** @param ?array<string, mixed> $result */
    private function finish(int $companyId, string $runId, string $status, ?array $result, ?string $errorCode): void
    {
        DB::table('ai_schedule_runs')
            ->where('company_id', $companyId)
            ->where('id', $runId)
            ->update([
                'status' => $status,
                'result_json' => $result !== null ? json_encode($result, JSON_THROW_ON_ERROR) : null,
                'error_code' => $errorCode,
                'completed_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
    }
}

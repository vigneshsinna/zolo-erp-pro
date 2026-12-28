<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\AiTurnScope;
use App\Ai\Evidence\VerifiedFactExtractor;
use App\Ai\Infrastructure\WorkerActorContext;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\ErpToolExecutor;
use App\Ai\Services\VerifiedSummaryBuilder;
use App\Ai\Skills\RuntimeSkillRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Resume only the second read of the versioned inventory plan. No arbitrary inputs or writes. */
final class InventoryPlanRecovery
{
    public function __construct(
        private readonly PlanCheckpointService $checkpoints,
        private readonly WorkerActorContext $actors,
        private readonly RuntimeSkillRegistry $skills,
        private readonly ErpToolExecutor $tools,
    ) {}

    public function enabled(): bool
    {
        return config('erp_ai.enabled') && config('erp_ai.plan_checkpoints_enabled')
            && config('erp_ai.runtime_skills_enabled') && config('erp_ai.agent_planner_enabled')
            && config('erp_ai.agent_max_tool_calls') >= 2 && config('erp_ai.agent_max_plan_steps') >= 2;
    }

    public function pause(AiPrincipal $principal, string $thread): void
    {
        $row = $this->checkpoints->create($principal, 'inventory-review', threadId: $thread,
            effectKey: 'open-po:'.$principal->requestId);
        DB::table('ai_plan_checkpoints')->where('company_id', $principal->companyId)->where('id', $row['id'])->update([
            'completed_steps_json' => json_encode(['low_stock'], JSON_THROW_ON_ERROR),
            'evidence_refs_json' => json_encode(['low_stock' => ['run_id' => $principal->requestId]], JSON_THROW_ON_ERROR),
            'resume_cursor' => 'open_po',
        ]);
    }

    public function resume(int $companyId, string $id): void
    {
        if (!$this->enabled() || !app(AiFeatureGate::class)->isEnabledForCompany($companyId)) {
            return;
        }
        $row = DB::table('ai_plan_checkpoints')->where('company_id', $companyId)->where('id', $id)
            ->where('skill_id', 'inventory-review')->where('resume_cursor', 'open_po')
            ->whereIn('status', ['pending', 'leased'])->first();
        if (!$row || !str_starts_with((string) $row->effect_key, 'open-po:')) {
            return;
        }
        $runId = substr($row->effect_key, 8);
        $principal = new AiPrincipal(actorId: $row->actor_id, companyId: $companyId, branchId: $row->branch_id,
            financialYearId: $row->financial_year_id, requestId: $runId);
        $worker = (string) Str::uuid();
        $lease = $this->checkpoints->claimLease($principal, $id, $worker);
        if ($lease['outcome'] !== 'claimed') {
            return;
        }
        $revision = $lease['revision'];
        try {
            $this->actors->run($principal, function (AiPrincipal $fresh) use ($row, $runId, $worker, $revision): void {
                $principal = $fresh->withTurnScope(AiTurnScope::readOnly('sdk', skillId: 'inventory-review'));
                $allowed = $this->skills->resolveAuthorizedTools($this->skills->get('inventory-review'), $principal);
                $scope = ['company_id' => $row->company_id, 'branch_id' => $row->branch_id, 'financial_year_id' => $row->financial_year_id];
                if (!$principal->isActive || array_diff(['inventory.stock_summary.v1', 'orders.open.v1'], $allowed)
                    || !$this->enabled() || !DB::table('ai_runs')->where($scope)->where('actor_id', $row->actor_id)
                        ->where('thread_id', $row->thread_id)->where('id', $runId)->where('status', 'completed')
                        ->where('model_provider', 'deterministic')->exists()) {
                    throw new AuthorizationException();
                }
                DB::transaction(function () use ($principal, $row, $runId, $worker, $revision, $scope): void {
                    $thread = DB::table('ai_thread_scopes')->where($scope)->where('user_id', $row->actor_id)
                        ->where('id', $row->thread_id)->where('status', 'active')
                        ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
                    if (!(clone $thread)->lockForUpdate()->first()) {
                        throw new AuthorizationException();
                    }
                    $ref = ['run_id' => $runId, 'message_id' => $row->id];
                    // Claim the final step and deliver the message in one transaction.
                    if (!$this->checkpoints->finalizeStep($principal, $row->id, $worker, $revision, 'open_po', $ref, true)) {
                        return;
                    }
                    $messages = DB::table('agent_conversation_messages')->where('conversation_id', $row->thread_id);
                    if ((clone $messages)->where('id', $row->id)->exists()) {
                        return;
                    }
                    if (!(clone $messages)->where('role', 'assistant')->where('meta->paused_run_id', $runId)->exists()
                        || DB::table('ai_tool_invocations')->where('run_id', $runId)->count() !== 1) {
                        throw new AuthorizationException();
                    }
                    $result = $this->tools->execute($runId, $principal, 'orders.open.v1', ['type' => 'purchase']);
                    if ($result->status !== 'ok') {
                        throw new AuthorizationException();
                    }
                    $facts = [['tool' => $result->toolKey, 'data' => $result->data, 'as_of' => $result->asOf,
                        'reconciled' => $result->reconciled]];
                    $warnings = [...$result->warnings, 'Order headers are reported separately from the earlier low-stock check.'];
                    $meta = ['facts' => $facts, 'warnings' => $warnings, 'interaction_type' => 'agent_plan',
                        'answer_status' => $result->reconciled ? 'verified' : 'unreconciled',
                        'verified_facts' => array_map(fn ($f) => $f->toArray(), app(VerifiedFactExtractor::class)->extract($facts, $scope))];
                    DB::table('agent_conversation_messages')->insert([
                        'id' => $row->id, 'conversation_id' => $row->thread_id, 'agent' => 'erp_copilot',
                        'participant_type' => 'agent', 'role' => 'assistant', 'status' => 'completed',
                        'content' => app(VerifiedSummaryBuilder::class)->build($facts, $warnings),
                        'meta' => json_encode($meta, JSON_THROW_ON_ERROR), 'usage' => '[]', 'steps' => '[]',
                        'attachments' => '[]', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $thread->update(['updated_at' => now()]);
                });
            });
        } catch (\Throwable $error) {
            DB::table('ai_plan_checkpoints')->where('id', $id)->where('company_id', $companyId)
                ->where('revision', $revision)->where('lease_owner', $worker)->update([
                    'status' => 'paused', 'lease_owner' => null, 'lease_expires_at' => null,
                    'last_error_code' => $error instanceof AuthorizationException ? 'READ_UNAVAILABLE' : 'RECOVERY_FAILED',
                    'updated_at' => now('UTC'),
                ]);
            if (!$error instanceof AuthorizationException) {
                throw $error;
            }
        }
    }
}

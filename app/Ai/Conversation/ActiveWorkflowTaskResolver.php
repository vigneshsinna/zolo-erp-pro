<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ActiveWorkflowTaskResolver
{
    public const ACTIVE_STATUSES = ['collecting', 'ready', 'proposal_created', 'awaiting_master'];

    public function tasks(AiPrincipal $principal, string $threadId): Builder
    {
        return DB::table('ai_workflow_tasks')->where([
            'actor_id' => $principal->actorId, 'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId, 'financial_year_id' => $principal->financialYearId,
            'thread_id' => $threadId, 'mode' => 'company',
        ]);
    }

    /**
     * Shared active-task lifecycle predicate used by both read-only gating
     * (without locks) and transactional workflow resolution (with locks).
     */
    public function activeTasks(AiPrincipal $principal, string $threadId, ?string $taskId = null): Builder
    {
        return $this->tasks($principal, $threadId)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->where('expires_at', '>', now('UTC'))
            ->when($taskId !== null, fn (Builder $query) => $query->where('id', $taskId))
            ->where(function (Builder $query) use ($principal): void {
                $query->whereNull('linked_proposal_id')
                    ->orWhereExists(function (Builder $sub) use ($principal): void {
                        $sub->selectRaw('1')
                            ->from('ai_action_proposals')
                            ->whereColumn('ai_action_proposals.id', 'ai_workflow_tasks.linked_proposal_id')
                            ->where('ai_action_proposals.company_id', $principal->companyId)
                            ->where('ai_action_proposals.branch_id', $principal->branchId)
                            ->where('ai_action_proposals.financial_year_id', $principal->financialYearId)
                            ->where('ai_action_proposals.actor_id', $principal->actorId)
                            ->where(function ($status): void {
                                $status->whereIn('ai_action_proposals.status', ['pending', 'approved'])
                                    ->orWhere(fn ($draft) => $draft->where('ai_action_proposals.status', 'superseded')
                                        ->whereIn('ai_workflow_tasks.status', ['ready', 'collecting']));
                            });
                    });
            });
    }

    public function hasActiveTask(AiPrincipal $principal, string $threadId): bool
    {
        return $this->activeTasks($principal, $threadId)->exists();
    }

    public function resolve(AiPrincipal $principal, string $threadId, ?string $taskId = null): array
    {
        $tasks = $this->activeTasks($principal, $threadId, $taskId)
            ->lockForUpdate()->get()->map(fn ($task) => (array) $task)->all();
        if ($taskId !== null && $tasks === []) {
            throw new AuthorizationException('Active workflow task is unavailable in this conversation.');
        }
        return $tasks;
    }
}

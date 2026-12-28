<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\DTOs\EvaluationResult;
use App\Services\Platform\CompanyContext;

final class ClarificationResponseBuilder
{
    public function __construct(
        private readonly WorkflowReviewPresenter $presenter,
    ) {
    }

    /**
     * Build one consolidated, tenant-safe clarification response covering all current blockers.
     *
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    public function build(array $task, EvaluationResult $evaluation): array
    {
        $firstIssue = $evaluation->firstBlockingIssue();
        $missingField = 'slots';
        $message = 'Additional details are required to complete this proposal.';
        $candidates = [];

        if ($firstIssue) {
            $missingField = match (true) {
                $firstIssue->field === 'supplier_id' => 'supplier',
                $firstIssue->field === 'customer_id' => 'customer',
                str_contains($firstIssue->field, 'items') && str_contains($firstIssue->field, 'product_id') => preg_replace('/items\[line-(\d+)\]\.product_id/', 'items.$1.product', $firstIssue->field),
                default => $firstIssue->field,
            };
            $message = $firstIssue->reason;
            $candidates = $firstIssue->candidates;
        }

        $actionKey = (string) ($task['action_key'] ?? '');
        $meta = $this->presenter->actionMeta($actionKey);
        $slots = json_decode((string) ($task['slots_json'] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
        $provenance = json_decode((string) ($task['provenance_json'] ?? '{}'), true) ?? [];
        $context = new CompanyContext(
            companyId: (int) ($task['company_id'] ?? 0),
            branchId: (int) ($task['branch_id'] ?? 0),
            financialYearId: (int) ($task['financial_year_id'] ?? 0),
        );

        $normalized = $this->presenter->buildNormalizedLinesAndTotals(
            context: $context,
            actionKey: $actionKey,
            meta: $meta,
            slots: is_array($slots) ? $slots : [],
            evaluation: $evaluation,
            provenance: is_array($provenance) ? $provenance : [],
        );

        $isReady = $evaluation->isReady();

        return app(\App\Ai\Conversation\ConversationQuestionPlanner::class)->guide($task, [
            'status' => $isReady ? 'ready' : 'needs_input',
            'task_id' => (string) $task['id'],
            'task_revision' => (int) $task['revision'],
            'action_key' => $actionKey,
            'transaction_label' => $meta['label'],
            'review_title' => $meta['review_title'],
            'missing_field' => $missingField,
            'message' => $message,
            'candidates' => $candidates,
            'confirmed_fields' => $evaluation->confirmedFields,
            'line_items' => $normalized['lines'],
            'totals' => $normalized['totals'],
            'required_inputs' => $evaluation->issuesArray(),
            'pending_checks' => $evaluation->pendingChecks,
            'next_action' => $isReady ? 'prepare_proposal' : 'submit_all_corrections',
            'can_prepare_proposal' => $isReady,
        ]);
    }
}

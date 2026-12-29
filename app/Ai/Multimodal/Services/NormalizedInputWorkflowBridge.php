<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Services;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Multimodal\Exceptions\MultimodalException;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\BatchRecordResolutionService;
use App\Ai\Services\ClarificationResponseBuilder;
use App\Ai\Services\InputCompletenessEvaluator;
use App\Ai\Services\WorkflowReviewPresenter;
use App\Ai\Services\WorkflowTaskStateService;
use App\Models\AiMediaAsset;
use App\Models\AiMediaExtraction;
use App\Policies\AiMediaAssetPolicy;
use App\Services\Platform\CompanyContext;

/**
 * Hands off confirmed multimodal normalized inputs into the existing Phase 2.1/2.2
 * Unified Clarification, Dependent Master Creation, and Human-Approved Proposal pipeline.
 */
final class NormalizedInputWorkflowBridge
{
    private readonly WorkflowReviewPresenter $presenter;

    public function __construct(
        protected AiMediaAssetPolicy $policy,
        protected NormalizedInputBuilder $normalizedBuilder,
        protected ActionCapabilityRegistry $capabilityRegistry,
        protected ActionRequirementsRegistry $requirementsRegistry,
        protected WorkflowTaskStateService $taskState,
        protected BatchRecordResolutionService $batchResolver,
        protected InputCompletenessEvaluator $evaluator,
        protected ClarificationResponseBuilder $clarificationBuilder,
        protected ActionProposalService $proposalService,
        ?WorkflowReviewPresenter $presenter = null,
    ) {
        $this->presenter = $presenter ?? app(WorkflowReviewPresenter::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function handoff(
        AiPrincipal $principal,
        AiMediaAsset $asset,
        AiMediaExtraction $extraction,
        ?string $companionText = null,
        ?string $overrideActionKey = null,
        ?string $threadId = null,
        ?AiMediaAsset $companionAsset = null,
        ?AiMediaExtraction $companionExtraction = null,
        bool $allowTrustedPreparation = false,
        ?string $resolutionMode = null,
    ): array {
        // When conversational AI is enabled, standalone voice instructions
        // must pass transcript confirmation and the owned conversation router.
        // Do not let legacy handoff silently create a bill/task instead.
        if (config('erp_ai.conversation_enabled', false) && $asset->source_kind === 'audio') {
            throw MultimodalException::extractionFailed(
                'VOICE_CONVERSATION_REQUIRED',
                'Confirm the transcript and continue through the conversational workflow. No ERP action was staged.'
            );
        }
        if (! $this->policy->canAccessPrincipal($principal, $asset)) {
            throw MultimodalException::crossTenantForbidden();
        }
        if (! $this->policy->canStageWriteAction($principal, $asset)) {
            throw MultimodalException::crossTenantForbidden('Cross-branch or cross-financial-year document reuse is forbidden for write actions.');
        }
        if ($companionAsset !== null && ! $this->policy->canAccessPrincipal($principal, $companionAsset)) {
            throw MultimodalException::crossTenantForbidden();
        }
        if ($companionAsset !== null && ! $this->policy->canStageWriteAction($principal, $companionAsset)) {
            throw MultimodalException::crossTenantForbidden('Cross-branch or cross-financial-year document reuse is forbidden for write actions.');
        }
        if ($asset->isPurged()) {
            throw MultimodalException::mediaNotFound();
        }
        if ($asset->isExpired()) {
            throw MultimodalException::mediaExpired();
        }
        if (!empty($extraction->extracted_json['optical_orders']) || !empty($companionExtraction?->extracted_json['optical_orders'])) {
            throw MultimodalException::extractionFailed('SEPARATE_ORDERS_REQUIRED', 'Review each optical order separately before creating invoices.');
        }
        if (! $extraction->isPreparedOrConfirmed()) {
            if ($allowTrustedPreparation) {
                $extraction->update([
                    'confirmation_status' => 'prepared',
                    'confirmed_by' => $principal->actorId,
                    'confirmed_at' => now('UTC'),
                ]);
            } else {
                throw MultimodalException::extractionFailed(
                    'EXTRACTION_CONFIRMATION_REQUIRED',
                    'Review and confirm extracted fields before staging an ERP workflow proposal.'
                );
            }
        }
        if ($companionExtraction !== null && ! $companionExtraction->isPreparedOrConfirmed()) {
            if ($allowTrustedPreparation) {
                $companionExtraction->update([
                    'confirmation_status' => 'prepared',
                    'confirmed_by' => $principal->actorId,
                    'confirmed_at' => now('UTC'),
                ]);
            } else {
                throw MultimodalException::extractionFailed(
                    'EXTRACTION_CONFIRMATION_REQUIRED',
                    'Companion media extraction must be confirmed before cross-modal handoff.'
                );
            }
        }

        $companionExtracted = $companionExtraction !== null
            ? (array) $companionExtraction->extracted_json
            : null;

        $effectiveThreadId = $threadId ?? $asset->thread_id;
        $activeTaskAction = null;
        if ($effectiveThreadId !== null && $resolutionMode !== 'start_new_task') {
            $activeTasks = app(\App\Ai\Conversation\ActiveWorkflowTaskResolver::class)
                ->tasks($principal, $effectiveThreadId)
                ->whereIn('status', ['collecting', 'ready', 'proposal_created', 'awaiting_master'])
                ->where('expires_at', '>', now('UTC'))
                ->get(['action_key']);
            if ($activeTasks->count() === 1) {
                $activeTaskAction = (string) $activeTasks->first()->action_key;
            }
        }

        $resaleConfirmed = $resolutionMode === 'use_as_resale_reference';
        if ($resolutionMode === 'record_purchase_instead' && $overrideActionKey === null) {
            $overrideActionKey = 'purchase_bill.create.v1';
        } elseif ($resolutionMode === 'record_sales_instead' && $overrideActionKey === null) {
            $overrideActionKey = 'sales_invoice.create.v1';
        } elseif ($resaleConfirmed && $overrideActionKey === null) {
            $overrideActionKey = 'sales_invoice.create.v1';
        }

        $normalized = $this->normalizedBuilder->build(
            principal: $principal,
            asset: $asset,
            extracted: (array) $extraction->extracted_json,
            extractionId: $extraction->id,
            extractionRevision: (int) $extraction->revision,
            modelKey: (string) $extraction->model_key,
            companionText: $companionText,
            companionExtracted: $companionExtracted,
            overrideIntentKey: $overrideActionKey,
            activeTaskAction: $activeTaskAction,
            resaleReferenceConfirmed: $resaleConfirmed,
        );

        $decision = $normalized->intentDecision ?? [];
        $decisionStatus = (string) ($decision['decision_status'] ?? 'ready');
        $reasonCode = (string) ($decision['reason_code'] ?? '');

        if ($decisionStatus === 'blocked') {
            throw MultimodalException::extractionFailed(
                'INVALID_ACTION_OVERRIDE',
                (string) ($decision['message'] ?? 'Requested transaction override is not permitted.')
            );
        }

        if (in_array($decisionStatus, ['needs_intent_confirmation', 'needs_source_confirmation', 'active_task_conflict'], true)
            || ($decisionStatus === 'source_role_conflict' && $reasonCode !== 'DOCUMENT_FOREIGN_COMPANY_MISMATCH')) {
            return [
                'status' => $decisionStatus,
                'media_id' => $asset->id,
                'extraction_id' => $extraction->id,
                'action_key' => $normalized->intentKey,
                'decision' => $decision,
                'normalized_input' => $normalized->toArray(),
                'message' => (string) ($decision['message'] ?? 'Confirmation is required before staging an ERP draft.'),
            ];
        }

        if ($normalized->conflicts !== []) {
            $firstConflict = $normalized->conflicts[0]['message'] ?? 'Conflicting values detected between document and instruction.';
            throw MultimodalException::extractionFailed('NORMALIZED_INPUT_CONFLICT', $firstConflict);
        }

        $actionKey = $normalized->intentKey;
        $unsupportedBill = \App\Ai\Planning\PurchaseBillIntake::enabled($principal->companyId, (string) $actionKey)
            && (!$normalized->isActionable || !$this->capabilityRegistry->has($actionKey));
        if ($actionKey === null || $actionKey === 'query_readonly' || $unsupportedBill) {
            return [
                'status' => 'readonly_summary',
                'media_id' => $asset->id,
                'extraction_id' => $extraction->id,
                'normalized_input' => $normalized->toArray(),
                'message' => $normalized->capabilityUnavailableReason ?? 'Extraction retained for review. No commercial proposal was staged.',
            ];
        }

        if (! $this->capabilityRegistry->has($actionKey) || ! $normalized->isActionable) {
            throw MultimodalException::capabilityUnavailable(
                $actionKey,
                $normalized->capabilityUnavailableReason ?? "Action capability [{$actionKey}] is not registered for staging."
            );
        }

        $context = new CompanyContext(
            $principal->companyId,
            $principal->branchId,
            $principal->financialYearId
        );

        $taskContext = new WorkflowTaskContext(
            principal: $principal,
            context: $context,
            mode: 'company',
            threadId: $threadId ?? $asset->thread_id ?? $principal->requestId,
        );

        $provider = $this->requirementsRegistry->get($actionKey);
        $slots = $normalized->slots;

        $task = $this->taskState->createTask(
            context: $taskContext,
            actionKey: $actionKey,
            initialSlots: $slots,
            provenance: $normalized->sourceProvenance,
        );

        $batchResult = $this->batchResolver->resolveAll($taskContext, $slots);
        $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batchResult);

        $compose = \App\Ai\Planning\PurchaseBillIntake::enabled($principal->companyId, $actionKey);
        $resolution = ['resolved_ids' => $batchResult->resolvedIds];
        if ($compose) {
            [$resolution['composition'], $evaluation] = app(\App\Ai\Planning\PurchaseBillIntake::class)
                ->review($principal, $evaluation, (int) $task['revision'] + 1);
        }
        if ($evaluation->hasBlockingIssues()) {
            $updatedTask = $this->taskState->updateTaskState(
                principal: $principal,
                taskId: (string) $task['id'],
                expectedRevision: (int) $task['revision'],
                slots: $slots,
                resolution: $resolution,
                issues: $evaluation->issuesArray(),
                status: 'collecting',
            );

            $asset->update(['workflow_task_id' => (string) $task['id']]);
            $envelope = $this->presenter->presentTask($principal, $updatedTask, $evaluation, [
                'include_media' => true,
                'normalized_input' => $normalized->toArray(),
                'status_override' => 'needs_input',
            ]);

            return array_merge($envelope, [
                'media_id' => $asset->id,
                'extraction_id' => $extraction->id,
            ]);
        }

        if ($compose) {
            $proposal = app(\App\Ai\Planning\PurchaseBillIntake::class)->stage($principal, $task, $evaluation);
        } else {
            $proposal = $this->proposalService->create(
                $principal,
                $actionKey,
                $evaluation->validatedSlots,
                $threadId ?? $asset->thread_id ?? $principal->requestId,
            );

            $this->taskState->linkProposal((string) $task['id'], (string) $proposal['id']);
        }
        $asset->update(['workflow_task_id' => (string) $task['id']]);
        $linkedTask = $this->taskState->getTask($principal, (string) $task['id']);

        $envelope = $this->presenter->presentTask($principal, $linkedTask, $evaluation, [
            'proposal' => $proposal,
            'include_media' => true,
            'normalized_input' => $normalized->toArray(),
            'status_override' => 'proposal_created',
        ]);

        return array_merge($envelope, [
            'media_id' => $asset->id,
            'extraction_id' => $extraction->id,
        ]);
    }
}


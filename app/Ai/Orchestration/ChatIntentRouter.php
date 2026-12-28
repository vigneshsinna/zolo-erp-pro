<?php

declare(strict_types=1);

namespace App\Ai\Orchestration;

use App\Ai\Deterministic\DeterministicReadRouter;
use App\Ai\Evidence\ResponseRiskClassifier;

/**
 * Side-effect-free turn classifier returning exactly one route decision with
 * reason code, risk classification, and allowed operations.
 */
final class ChatIntentRouter
{
    public function __construct(
        private readonly DeterministicReadRouter $deterministicRouter,
        private readonly ResponseRiskClassifier $riskClassifier,
    ) {}

    public function classify(ChatTurnContext $context, bool $hasActiveTask = false): ChatIntentDecision
    {
        $deterministicPlan = $context->mediaIds === []
            && blank($context->validated['image'] ?? null)
            && !$context->hasChoice
                ? $this->deterministicRouter->plan($context->question)
                : null;

        $isStandaloneDeterministicRead = $deterministicPlan !== null
            && !$context->hasVoiceSource
            && !$context->hasSupplierPhoto;

        $canEnterWorkflow = $context->conversationEnabled
            && $context->existingThreadId !== null
            && ($context->mediaIds === [] || $context->hasVoiceSource || $context->hasSupplierPhoto);

        if ($canEnterWorkflow && ($context->hasVoiceSource || !$isStandaloneDeterministicRead)) {
            return new ChatIntentDecision(
                route: 'workflow',
                reasonCode: 'CONVERSATION_WORKFLOW_CANDIDATE',
                risk: 'sensitive',
                allowedOperations: ['read', 'prepare'],
                contextRequirements: ['owned_thread'],
                deterministicPlan: $deterministicPlan,
                hasActiveTask: $hasActiveTask,
                fallbackRoute: $deterministicPlan !== null ? 'deterministic' : 'copilot',
            );
        }

        if ($deterministicPlan !== null) {
            return new ChatIntentDecision(
                route: 'deterministic',
                reasonCode: 'STANDALONE_DETERMINISTIC_READ',
                risk: ($deterministicPlan['type'] ?? '') === 'tool' ? 'sensitive' : 'non_sensitive',
                allowedOperations: ['read'],
                contextRequirements: [],
                deterministicPlan: $deterministicPlan,
                hasActiveTask: $hasActiveTask,
            );
        }

        $risk = $this->riskClassifier->classify($context->question, [], $context->normalizedMediaContext);

        return new ChatIntentDecision(
            route: 'copilot',
            reasonCode: 'COPILOT_REASONING',
            risk: $risk,
            allowedOperations: $hasActiveTask ? ['read'] : ['read', 'prepare'],
            contextRequirements: $hasActiveTask ? ['active_workflow_task'] : [],
            deterministicPlan: null,
            hasActiveTask: $hasActiveTask,
        );
    }
}

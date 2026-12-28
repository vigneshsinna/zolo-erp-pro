<?php

declare(strict_types=1);

namespace App\Ai\Orchestration;

use App\Ai\Conversation\ActiveWorkflowTaskResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Coordinates one AI chat turn by routing through ChatIntentRouter and invoking
 * exactly one terminal handler (only falling through if workflow returns null).
 * Never catches or retries denied/409/422 exceptions through another lane.
 */
final class ChatTurnOrchestrator
{
    public function __construct(
        private readonly ChatIntentRouter $router,
        private readonly ActiveWorkflowTaskResolver $taskResolver,
    ) {}

    /**
     * @param Closure(array<string, mixed>): JsonResponse $runDeterministic
     * @param Closure(): ?JsonResponse $runWorkflow
     * @param Closure(ChatIntentDecision): JsonResponse $runCopilot
     */
    public function handle(
        ChatTurnContext $context,
        Closure $runDeterministic,
        Closure $runWorkflow,
        Closure $runCopilot,
    ): JsonResponse {
        $hasActiveTask = $context->conversationEnabled
            && $context->existingThreadId !== null
            && $this->taskResolver->hasActiveTask($context->principal, $context->threadId);

        $decision = $this->router->classify($context, $hasActiveTask);

        Log::info('AI turn routed.', [
            'run_id' => $context->principal->requestId,
            'route' => $decision->route,
            'reason_code' => $decision->reasonCode,
            'risk' => $decision->risk,
            'has_active_task' => $decision->hasActiveTask,
        ]);

        if ($decision->route === 'workflow') {
            $workflowResponse = $runWorkflow();
            if ($workflowResponse !== null) {
                return $workflowResponse;
            }
            if ($decision->deterministicPlan !== null) {
                return $runDeterministic($decision->deterministicPlan);
            }

            return $runCopilot($decision);
        }

        if ($decision->route === 'deterministic' && $decision->deterministicPlan !== null) {
            return $runDeterministic($decision->deterministicPlan);
        }

        return $runCopilot($decision);
    }
}

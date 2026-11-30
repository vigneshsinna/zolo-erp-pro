<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\BatchRecordResolutionService;
use App\Ai\Services\ClarificationResponseBuilder;
use App\Ai\Services\DependentMasterOrchestrator;
use App\Ai\Services\InputCompletenessEvaluator;
use App\Ai\Services\TaskCorrectionService;
use App\Ai\Services\WorkflowReviewPresenter;
use App\Ai\Services\WorkflowTaskStateService;
use App\Http\Controllers\Controller;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class AiWorkflowTaskController extends Controller
{
    private readonly WorkflowReviewPresenter $presenter;

    public function __construct(
        private readonly WorkflowTaskStateService $taskState,
        private readonly TaskCorrectionService $correctionService,
        private readonly ActionRequirementsRegistry $requirementsRegistry,
        private readonly ActionCapabilityRegistry $capabilityRegistry,
        private readonly BatchRecordResolutionService $batchResolver,
        private readonly InputCompletenessEvaluator $evaluator,
        private readonly ClarificationResponseBuilder $clarificationBuilder,
        private readonly ActionProposalService $proposalService,
        private readonly DependentMasterOrchestrator $masterOrchestrator,
        private readonly CommercialPermission $permissions,
        private readonly CompanyContextResolver $contextResolver,
        private readonly AiFeatureGate $featureGate,
        ?WorkflowReviewPresenter $presenter = null,
    ) {
        $this->presenter = $presenter ?? app(WorkflowReviewPresenter::class);
    }

    /**
     * POST /api/v1/ai/workflow-tasks
     * Initiate a new typed collection workflow task.
     */
    public function store(Request $request): JsonResponse
    {
        $this->assertFoundationEnabled();

        $validated = $request->validate([
            'action_key' => ['required', 'string'],
            'slots' => ['nullable', 'array'],
            'thread_id' => ['nullable', 'string', 'max:120'],
        ]);

        $principal = $this->resolvePrincipal($request, $validated['action_key']);
        $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);

        $taskContext = new WorkflowTaskContext(
            principal: $principal,
            context: $context,
            mode: 'company',
            threadId: $validated['thread_id'] ?? null,
        );

        $slots = $validated['slots'] ?? [];
        $provider = $this->requirementsRegistry->get($validated['action_key']);

        $task = $this->taskState->createTask($taskContext, $validated['action_key'], $slots);

        $batchResult = $this->batchResolver->resolveAll($taskContext, $slots);
        $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batchResult);

        $updatedTask = $this->taskState->updateTaskState(
            principal: $principal,
            taskId: $task['id'],
            expectedRevision: 1,
            slots: $slots,
            resolution: ['resolved_ids' => $batchResult->resolvedIds],
            issues: $evaluation->issuesArray(),
            status: $evaluation->isReady() ? 'ready' : 'collecting',
        );

        return response()->json(
            $this->presenter->presentTask($principal, $updatedTask, $evaluation, ['include_media' => true]),
            201
        );
    }

    /**
     * GET /api/v1/ai/workflow-tasks/{id}
     * Inspect owned workflow task.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();
        $principal = $this->resolvePrincipal($request);

        $task = $this->taskState->getTask($principal, $id);
        $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);

        $taskContext = new WorkflowTaskContext(
            principal: $principal,
            context: $context,
            mode: (string) $task['mode'],
            taskId: $id,
            threadId: $task['thread_id'],
        );

        $provider = $this->requirementsRegistry->get((string) $task['action_key']);
        $slots = json_decode((string) $task['slots_json'], true, flags: JSON_THROW_ON_ERROR);

        $batchResult = $this->batchResolver->resolveAll($taskContext, $slots);
        $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batchResult);

        return response()->json(
            $this->presenter->presentTask($principal, $task, $evaluation, ['include_media' => true])
        );
    }

    /**
     * PATCH /api/v1/ai/workflow-tasks/{id}/inputs
     * Apply consolidated user corrections with expected_revision.
     */
    public function updateInputs(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();
        $principal = $this->resolvePrincipal($request);

        $validated = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'],
            'client_request_id' => ['nullable', 'string', 'max:120'],
            'corrections' => ['required', 'array', 'min:1'],
            'corrections.*.operation' => ['nullable', 'string', 'in:set,add_line,remove_line,replace_product'],
            'corrections.*.line_id' => ['nullable', 'string', 'max:120'],
            'corrections.*.client_line_id' => ['nullable', 'string', 'max:120'],
            'corrections.*.field' => ['nullable', 'string'],
            'corrections.*.value' => ['nullable'],
            'corrections.*.confirmation' => ['nullable', 'string'],
            'corrections.*.clear_rate' => ['nullable', 'boolean'],
        ]);

        foreach ($validated['corrections'] as $idx => $item) {
            $op = $item['operation'] ?? 'set';
            if ($op === 'set' && empty($item['field'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "corrections.{$idx}.field" => 'The correction field path is required.',
                ]);
            }
        }

        $clientRequestId = $validated['client_request_id']
            ?? ($request->header('X-Idempotency-Key') ?: null);

        try {
            $result = $this->correctionService->applyCorrections(
                principal: $principal,
                taskId: $id,
                expectedRevision: (int) $validated['expected_revision'],
                corrections: $validated['corrections'],
                clientRequestId: is_string($clientRequestId) ? $clientRequestId : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'error_code' => 'CONCURRENT_TASK_MODIFICATION',
                'message' => $e->getMessage(),
            ], 409);
        }

        $envelope = $this->presenter->presentTask($principal, $result['task'], $result['evaluation'], ['include_media' => true]);
        if (!empty($result['replayed'])) {
            $envelope['replayed'] = true;
        }

        return response()->json($envelope);
    }

    /**
     * POST /api/v1/ai/workflow-tasks/{id}/prepare-proposal
     * Convert complete task into governed Action Proposal.
     */
    public function prepareProposal(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();
        $principal = $this->resolvePrincipal($request);

        return DB::transaction(function () use ($principal, $id): JsonResponse {
            DB::table('ai_workflow_tasks')->where('company_id', $principal->companyId)->where('branch_id', $principal->branchId)
                ->where('financial_year_id', $principal->financialYearId)->where('actor_id', $principal->actorId)->where('id', $id)->lockForUpdate()->first();
            $task = $this->taskState->getTask($principal, $id);
            $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);

            $taskContext = new WorkflowTaskContext(
                principal: $principal,
                context: $context,
                mode: (string) $task['mode'],
                taskId: $id,
                threadId: $task['thread_id'],
            );

            $actionKey = (string) $task['action_key'];
            $provider = $this->requirementsRegistry->get($actionKey);
            $slots = json_decode((string) $task['slots_json'], true, flags: JSON_THROW_ON_ERROR);

            $batchResult = $this->batchResolver->resolveAll($taskContext, $slots);
            $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batchResult);

            if (!$evaluation->isReady()) {
                $blockedEnvelope = $this->presenter->presentTask($principal, $task, $evaluation, [
                    'include_media' => true,
                    'status_override' => 'needs_input',
                    'message' => 'Cannot prepare proposal; task has unresolved blockers.',
                ]);

                return response()->json($blockedEnvelope, 422);
            }

            $hadProposalBefore = !empty($task['linked_proposal_id']);
            $prepared = $this->correctionService->prepareProposal($principal, $task, $evaluation);
            $proposal = $this->proposalService->getOwned($principal, $prepared['proposal_id']);
            $updatedTask = $this->taskState->getTask($principal, $id);

            $envelope = $this->presenter->presentTask($principal, $updatedTask, $evaluation, [
                'proposal' => $proposal,
                'include_media' => true,
                'status_override' => 'proposal_created',
            ]);

            return response()->json($envelope, $hadProposalBefore ? 200 : 201);
        }, 3);
    }

    /**
     * POST /api/v1/ai/workflow-tasks/{id}/cancel
     * Cancel workflow task without ERP writes.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();
        $principal = $this->resolvePrincipal($request);

        $this->taskState->cancelTask($principal, $id);
        $cancelledTask = $this->taskState->getTask($principal, $id);

        return response()->json(
            $this->presenter->presentTask($principal, $cancelledTask, null, [
                'status_override' => 'cancelled',
                'message' => 'Workflow task cancelled.',
            ])
        );
    }

    /**
     * POST /api/v1/ai/workflow-tasks/{id}/dependent-masters/spawn
     * Phase 2.2: Spawn requirements schema and prefilled defaults for a dependent master sub-flow.
     */
    public function spawnDependentMaster(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();

        $validated = $request->validate([
            'field' => ['required', 'string'],
            'expected_parent_revision' => ['nullable', 'integer', 'min:1'],
        ]);

        $principal = $this->resolvePrincipal($request);
        $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);
        $taskContext = new WorkflowTaskContext(
            principal: $principal,
            context: $context,
            taskId: $id,
        );

        try {
            $result = $this->masterOrchestrator->spawnMasterRequirements(
                $taskContext,
                $id,
                $validated['field'],
                isset($validated['expected_parent_revision']) ? (int) $validated['expected_parent_revision'] : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'error_code' => 'CONCURRENT_TASK_MODIFICATION',
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json($result);
    }

    /**
     * POST /api/v1/ai/workflow-tasks/{id}/dependent-masters/preview
     * Phase 2.2: Previews a governed master setup proposal linked to this task.
     */
    public function previewDependentMaster(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();

        $validated = $request->validate([
            'field' => ['required', 'string'],
            'data' => ['required', 'array'],
            'expected_parent_revision' => ['nullable', 'integer', 'min:1'],
        ]);

        $principal = $this->resolvePrincipal($request);
        $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);
        $taskContext = new WorkflowTaskContext(
            principal: $principal,
            context: $context,
            taskId: $id,
        );

        try {
            $result = $this->masterOrchestrator->previewMasterProposal(
                $taskContext,
                $id,
                $validated['field'],
                $validated['data'],
                isset($validated['expected_parent_revision']) ? (int) $validated['expected_parent_revision'] : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'error_code' => 'CONCURRENT_TASK_MODIFICATION',
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json($result);
    }

    /**
     * POST /api/v1/ai/workflow-tasks/{id}/dependent-masters/approve-and-execute
     * Phase 2.2: Approves and executes the master proposal, then automatically resumes the parent task.
     */
    public function approveAndExecuteDependentMaster(Request $request, string $id): JsonResponse
    {
        $this->assertFoundationEnabled();

        if (!config('ai_actions.execution_enabled', false)) {
            abort(403, 'AI action execution is disabled.');
        }

        $validated = $request->validate([
            'field' => ['required', 'string'],
            'master_proposal_id' => ['required', 'uuid'],
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'expected_parent_revision' => ['nullable', 'integer', 'min:1'],
        ]);

        $principal = $this->resolvePrincipal($request);
        $context = new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);
        $taskContext = new WorkflowTaskContext(
            principal: $principal,
            context: $context,
            taskId: $id,
        );

        try {
            $result = $this->masterOrchestrator->approveAndExecuteMaster(
                $taskContext,
                $id,
                $validated['field'],
                $validated['master_proposal_id'],
                (int) ($validated['expected_version'] ?? 1),
                isset($validated['expected_parent_revision']) ? (int) $validated['expected_parent_revision'] : null,
            );
        } catch (ConflictHttpException $e) {
            return response()->json([
                'error_code' => 'CONCURRENT_TASK_MODIFICATION',
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json($result);
    }

    private function resolvePrincipal(Request $request, ?string $actionKey = null): AiPrincipal
    {
        $actorId = (int) $request->user()->id;
        $context = $this->contextResolver->forActor(userId: $actorId);

        $this->permissions->assert('ai.use', $context, $actorId);

        if ($actionKey) {
            $def = $this->capabilityRegistry->get($actionKey);
            foreach ($def->requiredPermissions as $perm) {
                $this->permissions->assert($perm, $context, $actorId);
            }
        }

        return new AiPrincipal(
            actorId: $actorId,
            companyId: $context->companyId,
            branchId: $context->branchId,
            financialYearId: $context->financialYearId,
            permittedToolNames: $actionKey ? [$actionKey] : [],
            requestId: (string) $request->header('X-Request-Id', ''),
        );
    }

    private function assertFoundationEnabled(): void
    {
        if (!config('ai_actions.foundation_enabled', false)) {
            abort(403, 'AI action foundation is disabled.');
        }
    }

    private function formatTaskResponse(array $task): array
    {
        return [
            'id' => $task['id'],
            'action_key' => $task['action_key'],
            'status' => $task['status'],
            'revision' => (int) $task['revision'],
            'mode' => $task['mode'],
            'company_id' => $task['company_id'],
            'branch_id' => $task['branch_id'],
            'financial_year_id' => $task['financial_year_id'],
            'slots' => json_decode((string) $task['slots_json'], true) ?? [],
            'issues' => json_decode((string) ($task['issues_json'] ?? '[]'), true) ?? [],
            'linked_proposal_id' => $task['linked_proposal_id'] ?? null,
            'expires_at' => $task['expires_at'],
            'created_at' => $task['created_at'],
            'updated_at' => $task['updated_at'],
        ];
    }
}

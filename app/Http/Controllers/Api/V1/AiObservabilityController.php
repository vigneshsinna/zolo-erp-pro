<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Evaluation\AgentEvaluationRunner;
use App\Ai\Observability\AiFeedbackLoopService;
use App\Ai\Observability\AiObservabilityService;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Http\Controllers\Controller;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AiObservabilityController extends Controller
{
    public function __construct(
        private readonly AiPrincipalFactory $principalFactory,
        private readonly CompanyContextResolver $contextResolver,
        private readonly CommercialPermission $permissions,
        private readonly AiFeatureGate $featureGate,
        private readonly AiObservabilityService $observability,
        private readonly AiFeedbackLoopService $feedbackLoop,
        private readonly AgentEvaluationRunner $evaluations,
    ) {}

    public function submitFeedback(Request $request): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if (!$this->featureGate->isEnabledForCompany($principal->companyId)) {
            return $this->errorResponse('AI_DISABLED', 'AI is disabled for this company.', 403);
        }
        if (!$this->permissions->allows('ai.use', $this->context($principal), $principal->actorId)) {
            return $this->errorResponse('AI_FORBIDDEN', 'AI access is required to submit feedback.', 403);
        }

        try {
            $result = $this->feedbackLoop->submitFeedback($principal, $request->all());
        } catch (AuthorizationException $e) {
            return $this->errorResponse('AI_FORBIDDEN', $e->getMessage(), 403);
        }

        return response()->json(['status' => 'ok', 'feedback' => $result], 201);
    }

    public function summary(Request $request): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        $days = (int) $request->query('days', 30);
        if (!in_array($days, [7, 30, 90], true)) {
            return $this->errorResponse('INVALID_PERIOD', 'Select 7, 30 or 90 days.', 422);
        }
        $release = $request->query('release') ? (string) $request->query('release') : null;
        $channel = $request->query('channel') ? (string) $request->query('channel') : null;
        if ($channel !== null && !in_array($channel, ['rest', 'sse'], true)) {
            return $this->errorResponse('INVALID_CHANNEL', 'Channel must be rest or sse.', 422);
        }

        return response()->json([
            'status' => 'ok',
            'summary' => $this->observability->summary($principal, $days, $release, $channel),
        ]);
    }

    public function traces(Request $request): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        $limit = (int) $request->query('limit', 30);
        $status = $request->query('status') ? (string) $request->query('status') : null;
        $spanKind = $request->query('span_kind') ? (string) $request->query('span_kind') : null;

        return response()->json([
            'status' => 'ok',
            'traces' => $this->observability->listTraces($principal, $limit, $status, $spanKind),
        ]);
    }

    public function traceDetail(Request $request, string $runId): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        $detail = $this->observability->traceDetail($principal, $runId);
        if ($detail === null) {
            return $this->errorResponse('TRACE_NOT_FOUND', 'Trace not found in the active company.', 404);
        }

        return response()->json(['status' => 'ok', 'trace' => $detail]);
    }

    public function evals(Request $request): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        return response()->json([
            'status' => 'ok',
            'suite_version' => AgentEvaluationRunner::SUITE_VERSION,
            'active_feedback_cases' => count($this->feedbackLoop->activeEvalCases($principal->companyId)),
            'runs' => $this->evaluations->recentRuns($principal->companyId, 20),
        ]);
    }

    public function runEvals(Request $request): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        $includeFeedback = $request->boolean('include_feedback', true);
        $isOptical = false;
        try {
            $isOptical = app(\App\Ai\Knowledge\IndustryContextResolver::class)->isOptical($this->context($principal));
        } catch (\Throwable) {
            $isOptical = false;
        }

        $report = $this->evaluations->runAndPersist(
            $principal,
            cases: null,
            includeFeedbackCases: $includeFeedback,
            executionMode: 'on_demand_manual',
            isOpticalCompany: $isOptical,
        );

        return response()->json(['status' => 'ok', 'evaluation' => $report], 201);
    }

    public function feedback(Request $request): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        $status = $request->query('status') ? (string) $request->query('status') : null;
        $rating = $request->query('rating') ? (string) $request->query('rating') : null;

        return response()->json([
            'status' => 'ok',
            'feedback' => $this->feedbackLoop->listFeedback($principal, $status, $rating, 50),
            'rules' => $this->feedbackLoop->listRules($principal),
            'categories' => AiFeedbackLoopService::CATEGORIES,
        ]);
    }

    public function reviewFeedback(Request $request, string $id): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        try {
            $result = $this->feedbackLoop->reviewAndPromote($principal, $id, $request->all());
        } catch (AuthorizationException $e) {
            return $this->errorResponse('NOT_FOUND', $e->getMessage(), 404);
        }

        return response()->json(['status' => 'ok', 'result' => $result]);
    }

    public function revokeRule(Request $request, string $id): JsonResponse
    {
        $principal = $this->resolvePrincipal($request);
        if ($denial = $this->requireAdmin($principal)) {
            return $denial;
        }

        try {
            $result = $this->feedbackLoop->revokeRule($principal, $id);
        } catch (AuthorizationException $e) {
            return $this->errorResponse('NOT_FOUND', $e->getMessage(), 404);
        }

        return response()->json(['status' => 'ok', 'rule' => $result]);
    }

    private function resolvePrincipal(Request $request): AiPrincipal
    {
        $actorId = (int) $request->user()->id;
        $context = $this->contextResolver->forActor(userId: $actorId);
        $requestId = (string) ($request->attributes->get('erp.correlation_id') ?? '');

        return $this->principalFactory->createForUser(
            userId: $actorId,
            companyId: $context->companyId,
            branchId: $context->branchId,
            financialYearId: $context->financialYearId,
            requestId: $requestId !== '' ? $requestId : null,
        );
    }

    private function context(AiPrincipal $principal): CompanyContext
    {
        return new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId);
    }

    private function requireAdmin(AiPrincipal $principal): ?JsonResponse
    {
        $ctx = $this->context($principal);
        $isAdmin = $this->contextResolver->canManageFinancialYears($principal->actorId, $principal->companyId)
            || $this->permissions->allows('ai.action.approve', $ctx, $principal->actorId);

        if (!$isAdmin) {
            return $this->errorResponse('AI_FORBIDDEN', 'Administrator or approver privileges are required to view AI observability.', 403);
        }

        return null;
    }

    private function errorResponse(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error_code' => $code, 'error_message' => $message], $status);
    }
}

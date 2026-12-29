<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ai;

use App\Ai\Evaluation\AgentEvaluationRunner;
use App\Ai\Observability\AiFeedbackLoopService;
use App\Ai\Observability\AiObservabilityService;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiPrincipalFactory;
use App\Http\Controllers\Controller;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class AiObservabilityWebController extends Controller
{
    public function index(
        Request $request,
        CompanyContextResolver $resolver,
        CommercialPermission $permissions,
        AiFeatureGate $featureGate,
        AiPrincipalFactory $principalFactory,
        AiObservabilityService $observability,
        AiFeedbackLoopService $feedbackLoop,
        AgentEvaluationRunner $evaluations,
    ): View {
        $actorId = (int) $request->user()->id;
        $context = $resolver->forActor(userId: $actorId);
        $permissions->assert('ai.use', $context, $actorId);

        $isAdmin = $resolver->canManageFinancialYears($actorId, $context->companyId)
            || $permissions->allows('ai.action.approve', $context, $actorId);
        abort_unless($isAdmin, 403, 'Administrator or approver privileges are required to view AI observability.');

        $days = (int) $request->query('days', 30);
        if (!in_array($days, [7, 30, 90], true)) {
            $days = 30;
        }

        $principal = $principalFactory->createForUser(
            userId: $actorId,
            companyId: $context->companyId,
            branchId: $context->branchId,
            financialYearId: $context->financialYearId,
        );
        $summary = $observability->summary($principal, $days);
        $traces = $observability->listTraces($principal, 30);
        $evalRuns = $evaluations->recentRuns($principal->companyId, 20);
        $feedbackItems = $feedbackLoop->listFeedback($principal, null, null, 50);
        $rules = $feedbackLoop->listRules($principal);
        $availableSkills = array_merge(
            ['exact-read', 'copilot'],
            array_keys((array) config('ai_runtime_skills.skills', []) ? array_column((array) config('ai_runtime_skills.skills', []), 'id', 'id') : [])
        );

        return view('backend.ai.observability', [
            'enabled' => $featureGate->isEnabledForCompany($context->companyId),
            'context' => $context,
            'days' => $days,
            'summary' => $summary,
            'traces' => $traces,
            'evalRuns' => $evalRuns,
            'feedbackItems' => $feedbackItems,
            'rules' => $rules,
            'suiteVersion' => AgentEvaluationRunner::SUITE_VERSION,
            'activeFeedbackCases' => count($feedbackLoop->activeEvalCases($principal->companyId)),
            'categories' => AiFeedbackLoopService::CATEGORIES,
            'availableSkills' => array_values(array_unique($availableSkills)),
        ]);
    }
}

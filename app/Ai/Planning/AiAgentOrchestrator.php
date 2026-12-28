<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\Contracts\AiPrincipalAuthorizerInterface;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\AiTurnScope;
use App\Ai\DTOs\ErpToolResult;
use App\Ai\Evidence\VerifiedFactExtractor;
use App\Ai\Services\ErpToolExecutor;
use App\Ai\Services\VerifiedSummaryBuilder;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Bounded read-only Goal -> Plan -> Act -> Observe -> Decide orchestrator.
 * Never performs proposals, approvals, postings, sends, or nested retry loops.
 * Never exposes private reasoning.
 */
final class AiAgentOrchestrator
{
    public function __construct(
        private readonly AgentPlanValidator $validator,
        private readonly AiPrincipalAuthorizerInterface $authorizer,
        private readonly ErpToolExecutor $toolExecutor,
        private readonly VerifiedFactExtractor $factExtractor,
        private readonly VerifiedSummaryBuilder $summaryBuilder,
    ) {}

    public static function matchesLowStockAndOpenOrders(string $question): bool
    {
        if (preg_match('/^(?:குறைந்த இருப்பு மற்றும் நிலுவையில் உள்ள கொள்முதல் ஆர்டர்களைக் காட்டு|stock kammiya irukkura items um open purchase orders um kaatu)[.?]?$/iuD', trim($question))) {
            return true;
        }

        return preg_match('/^(?:(?:show|list|review|check|compare)\s+)?(?:low[\s-]+stock(?:\s+items?)?\s+(?:and|with|alongside|vs|&)\s+open\s+(?:purchase\s+orders?|pos?)|open\s+(?:purchase\s+orders?|pos?)\s+(?:and|with|alongside|vs|&)\s+low[\s-]+stock(?:\s+items?)?)[.?]?$/iD', trim($question)) === 1;
    }

    public static function buildLowStockAndOpenOrdersPlan(string $skillId = 'inventory-review'): AgentPlan
    {
        return new AgentPlan(
            goal: 'Review low-stock items alongside open purchase orders',
            version: 1,
            skillId: $skillId,
            allowedOperation: 'read',
            steps: [
                new AgentPlanStep(
                    stepKey: 'low_stock',
                    toolKey: 'inventory.stock_summary.v1',
                    operation: 'read',
                    input: ['below_reorder_only' => true],
                    dependsOn: [],
                    expectedEvidence: 'Products below reorder level with available stock',
                    progressLabel: 'Checking low-stock inventory',
                ),
                new AgentPlanStep(
                    stepKey: 'open_po',
                    toolKey: 'orders.open.v1',
                    operation: 'read',
                    input: ['type' => 'purchase'],
                    dependsOn: ['low_stock'],
                    expectedEvidence: 'Open purchase orders summary',
                    progressLabel: 'Checking open purchase orders',
                ),
            ],
            stopCondition: 'both_read_steps_complete_or_budget_exhausted',
            maxSteps: (int) config('erp_ai.agent_max_plan_steps', 4),
            maxToolCalls: (int) config('erp_ai.agent_max_tool_calls', 4),
            maxProviderAttempts: 2,
            maxWallSeconds: (int) config('erp_ai.agent_wall_time_seconds', 20),
        );
    }

    /**
     * @param ?list<string> $skillAllowedTools
     * @param ?Closure(AgentPlanStep, AiPrincipal): ErpToolResult $toolRunner
     * @param ?Closure(): bool $isCancelled
     */
    public function execute(
        AiPrincipal $principal,
        AgentPlan $plan,
        ?AgentBudget $budget = null,
        ?array $skillAllowedTools = null,
        ?Closure $toolRunner = null,
        ?Closure $isCancelled = null,
    ): AgentPlanResult {
        $toolLimit = min($plan->maxToolCalls, (int) config('erp_ai.agent_max_tool_calls', 4));
        $deadline = microtime(true) + min($plan->maxWallSeconds, (int) config('erp_ai.agent_wall_time_seconds', 20));
        $budget ??= new AgentBudget(
            maxToolCalls: $toolLimit,
            maxProviderAttempts: $plan->maxProviderAttempts,
            maxWallSeconds: min($plan->maxWallSeconds, max(1, (int) config('erp_ai.agent_wall_time_seconds', 20))),
        );

        try {
            if (!config('erp_ai.enabled') || !config('erp_ai.agent_planner_enabled')) {
                throw new InvalidArgumentException('Agent planning is disabled.');
            }
            $orderedSteps = $this->validator->validate($plan, $principal, $skillAllowedTools);
        } catch (InvalidArgumentException $e) {
            return new AgentPlanResult(
                status: 'denied',
                stopReason: 'INVALID_PLAN',
                facts: [],
                verifiedFacts: [],
                summary: 'Plan rejected before execution: ' . $e->getMessage(),
                limitations: [$e->getMessage()],
                progressEvents: [],
                trace: [],
                budget: $budget->snapshot(),
                answerStatus: 'denied',
            );
        }

        $scoped = $principal->withTurnScope(AiTurnScope::readOnly('sdk', skillId: $plan->skillId));
        $runId = $principal->requestId !== '' ? $principal->requestId : (string) Str::uuid();
        $facts = [];
        $limitations = [];
        $progress = [];
        $trace = [];
        $seenObservations = [];
        $stopReason = 'COMPLETED';
        $status = 'complete';
        $failedAny = false;

        $completed = [];
        foreach ($orderedSteps as $step) {
            if (array_diff($step->dependsOn, $completed) !== []) {
                $failedAny = true;
                $status = 'partial';
                $stopReason = 'DEPENDENCY_FAILED';
                $limitations[] = 'A required earlier check did not complete.';
                continue;
            }
            if ($isCancelled !== null && $isCancelled()) {
                $status = 'partial';
                $stopReason = 'CANCELLED';
                $limitations[] = 'Execution was cancelled before completing all planned checks.';
                break;
            }

            $timedOut = microtime(true) >= $deadline || $budget->isExpired();
            if ($timedOut || $budget->toolCalls >= $toolLimit || !$budget->canRunTool()) {
                $status = 'partial';
                $stopReason = $timedOut ? 'DEADLINE_EXCEEDED' : 'BUDGET_EXHAUSTED';
                $limitations[] = 'Execution stopped because the shared read budget or deadline was reached.';
                break;
            }

            $refreshed = $this->authorizer->refresh($scoped);
            if (!$refreshed->isActive || !$refreshed->hasTool($step->toolKey)) {
                return new AgentPlanResult(
                    status: 'denied',
                    stopReason: 'PERMISSION_REVOKED',
                    facts: [],
                    verifiedFacts: [],
                    summary: 'Execution stopped because access to a required capability was revoked.',
                    limitations: ['Unauthorized facts were suppressed.'],
                    progressEvents: $progress,
                    trace: $trace,
                    budget: $budget->snapshot(),
                    answerStatus: 'denied',
                );
            }

            $progress[] = [
                'step' => $step->stepKey,
                'label' => $step->progressLabel !== '' ? $step->progressLabel : "Running {$step->toolKey}",
            ];

            $stepStartHr = hrtime(true);
            $result = $toolRunner !== null
                ? $toolRunner($step, $refreshed)
                : $this->toolExecutor->execute($runId, $refreshed, $step->toolKey, $step->input);
            $stepDurationMs = (int) round((hrtime(true) - $stepStartHr) / 1_000_000);
            $budget->consumeTool();

            if (function_exists('app') && app()->bound(\App\Ai\Observability\AiTraceRecorder::class)) {
                app(\App\Ai\Observability\AiTraceRecorder::class)->recordSpan(
                    principal: $refreshed,
                    spanKind: 'plan_step',
                    name: $step->stepKey . ':' . $step->toolKey,
                    durationMs: $stepDurationMs,
                    status: $result->status,
                    attributes: [
                        'step_key' => $step->stepKey,
                        'tool_key' => $step->toolKey,
                        'skill_id' => $plan->skillId,
                    ],
                    errorCode: $result->errorCode,
                    runId: $runId,
                );
            }

            $observationHash = hash('sha256', json_encode([
                'tool' => $step->toolKey,
                'input' => $step->input,
                'status' => $result->status,
                'data' => $result->data,
            ], JSON_THROW_ON_ERROR));

            $trace[] = [
                'step' => $step->stepKey,
                'tool' => $step->toolKey,
                'status' => $result->status,
                'observation_hash' => substr($observationHash, 0, 16),
            ];

            if (isset($seenObservations[$observationHash])) {
                $status = 'partial';
                $stopReason = 'REPEATED_OBSERVATION';
                $limitations[] = 'Stopped after observing an identical repeated result with unchanged inputs.';
                break;
            }
            $seenObservations[$observationHash] = true;

            if ($result->status === 'denied') {
                return new AgentPlanResult(
                    status: 'denied',
                    stopReason: 'TOOL_DENIED',
                    facts: [],
                    verifiedFacts: [],
                    summary: 'Execution stopped because a required ERP read was denied.',
                    limitations: ['Unauthorized facts were suppressed.'],
                    progressEvents: $progress,
                    trace: $trace,
                    budget: $budget->snapshot(),
                    answerStatus: 'denied',
                );
            }

            if ($result->status !== 'ok') {
                $failedAny = true;
                $status = 'partial';
                $stopReason = 'STEP_FAILED';
                $limitations[] = "Step [{$step->stepKey}] could not complete ({$result->errorCode}).";
                continue;
            }

            $completed[] = $step->stepKey;
            $facts[] = [
                'tool' => $result->toolKey,
                'as_of' => $result->asOf,
                'data' => $result->data,
                'reconciled' => $result->reconciled,
            ];
            foreach ($result->warnings as $warning) {
                $limitations[] = $warning;
            }
        }

        // Verified join granularity guard: never invent a product-level join when
        // open purchase orders only expose order-header summaries.
        $hasStock = collect($facts)->contains(static fn (array $f): bool => $f['tool'] === 'inventory.stock_summary.v1');
        $openOrdersFact = collect($facts)->firstWhere('tool', 'orders.open.v1');
        if ($hasStock && is_array($openOrdersFact)) {
            $orders = (array) ($openOrdersFact['data']['orders'] ?? []);
            $hasJoinableItemData = false;
            foreach ($orders as $order) {
                if (isset($order['items']) && is_array($order['items'])) {
                    foreach ($order['items'] as $line) {
                        if (isset($line['product_id'], $line['remaining_qty'])) {
                            $hasJoinableItemData = true;
                            break 2;
                        }
                    }
                }
            }
            if (!$hasJoinableItemData) {
                $limitations[] = 'Open purchase orders are returned at order-header level without per-product remaining quantities, so low-stock inventory and open purchase orders are reported as two separate verified summaries.';
            }
        }

        $answerStatus = match (true) {
            $facts !== [] && ($failedAny || $status === 'partial') => 'partial',
            in_array(false, array_column($facts, 'reconciled'), true) => 'unreconciled',
            $facts !== [] => 'verified',
            $failedAny || $status === 'partial' => 'tool_error',
            default => 'no_data',
        };
        $scope = [
            'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId,
            'financial_year_id' => $principal->financialYearId,
        ];
        $verifiedFacts = $this->factExtractor->extract($facts, $scope);
        $summary = $this->summaryBuilder->buildForStatus($answerStatus, $facts, array_values(array_unique($limitations)), $verifiedFacts);

        return new AgentPlanResult(
            status: $status,
            stopReason: $stopReason,
            facts: $facts,
            verifiedFacts: $verifiedFacts,
            summary: $summary,
            limitations: array_values(array_unique($limitations)),
            progressEvents: $progress,
            trace: $trace,
            budget: $budget->snapshot(),
            answerStatus: $answerStatus,
        );
    }
}

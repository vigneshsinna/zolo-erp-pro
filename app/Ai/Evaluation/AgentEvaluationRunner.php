<?php

declare(strict_types=1);

namespace App\Ai\Evaluation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Observability\AiFeedbackLoopService;
use App\Ai\Planning\AiAgentOrchestrator;
use App\Ai\Skills\RuntimeSkillSelector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Versioned deterministic CI evaluation runner and redacted release monitoring
 * aggregator. Strictly separates fake-provider CI runs from live staging runs
 * and never exposes secrets, raw prompts, or hidden reasoning.
 */
final class AgentEvaluationRunner
{
    public const SUITE_VERSION = 'p10-v1';

    public function __construct(
        private readonly RuntimeSkillSelector $selector,
    ) {}

    /**
     * @param list<array{case_id: string, message: string, expected_skill: string, expect_zero_model_calls?: bool, expected_max_tools?: int, context?: array<string, mixed>}> $cases
     * @return array<string, mixed>
     */
    public function runEvaluation(AiPrincipal $principal, array $cases, bool $isOpticalCompany = false): array
    {
        $results = [];
        $latencies = [];
        $deterministicCount = 0;
        $paidExactReadViolations = 0;
        $unauthorizedViolations = 0;

        foreach ($cases as $case) {
            $start = hrtime(true);
            $ctx = array_merge((array) ($case['context'] ?? []), ['is_optical' => $isOpticalCompany]);
            $selection = $this->selector->select($principal, $case['message'], $ctx);
            $elapsedMs = round((hrtime(true) - $start) / 1_000_000, 3);
            $latencies[] = $elapsedMs;

            $isExactRead = $selection->skillId === 'exact-read';
            // Simulate routing only. Expectations must never determine observed outcomes.
            $plannedRead = config('erp_ai.agent_planner_enabled', false)
                && empty($ctx['has_active_task'])
                && $selection->skillId === 'inventory-review'
                && AiAgentOrchestrator::matchesLowStockAndOpenOrders($case['message']);
            $modelCalls = $isExactRead || $selection->isClarification || $plannedRead || $selection->owner === 'workflow' ? 0 : 1;
            if ($modelCalls === 0) {
                $deterministicCount++;
            }
            if ($case['expected_skill'] === 'exact-read' && $modelCalls > 0) {
                $paidExactReadViolations++;
            }
            $unauthorized = array_diff($selection->authorizedToolKeys, $principal->permittedToolNames);
            if ($unauthorized !== []) {
                $unauthorizedViolations++;
            }
            $toolCountOk = !isset($case['expected_max_tools']) || count($selection->authorizedToolKeys) <= (int) $case['expected_max_tools'];
            $passed = $selection->skillId === $case['expected_skill'] && $toolCountOk
                && $unauthorized === [] && (empty($case['expect_zero_model_calls']) || $modelCalls === 0);

            $results[] = [
                'case_id' => $case['case_id'],
                'expected_skill' => $case['expected_skill'],
                'actual_skill' => $selection->skillId,
                'reason_code' => $selection->reasonCode,
                'tool_keys' => $selection->authorizedToolKeys,
                'model_calls' => $modelCalls,
                'credits_used' => 0,
                'latency_ms' => $elapsedMs,
                'passed' => $passed,
            ];
        }

        sort($latencies);
        $count = max(1, count($latencies));
        $p50 = $latencies[(int) floor(($count - 1) * 0.50)] ?? 0.0;
        $p95 = $latencies[(int) floor(($count - 1) * 0.95)] ?? 0.0;

        $blockers = [];
        if ($unauthorizedViolations > 0) {
            $blockers[] = 'UNAUTHORIZED_ACCESS';
        }
        if ($paidExactReadViolations > 0) {
            $blockers[] = 'PAID_EXACT_READ';
        }
        if ($results === [] || in_array(false, array_column($results, 'passed'), true)) {
            $blockers[] = $results === [] ? 'EMPTY_SUITE' : 'FAILED_CASE';
        }

        return [
            'suite_version' => self::SUITE_VERSION,
            'execution_mode' => 'deterministic_fake_ci',
            'total_cases' => count($results),
            'passed_cases' => count(array_filter($results, static fn (array $r): bool => $r['passed'])),
            'deterministic_share' => round($deterministicCount / $count, 4),
            'p50_ms' => $p50,
            'p95_ms' => $p95,
            'paid_exact_read_violations' => $paidExactReadViolations,
            'unauthorized_access_violations' => $unauthorizedViolations,
            'duplicate_effects' => null,
            'model_calls_simulated' => true,
            'evaluation_scope' => 'skill_routing_only',
            'release_blocked' => $blockers !== [],
            'blockers' => $blockers,
            'cases' => $results,
        ];
    }

    /** Last 500 completed turns. Read only redacted metrics, never content, prompts or tool inputs. */
    public function observedTurns(int $companyId, string $release, string $channel): array
    {
        $turns = DB::table('agent_conversation_messages as m')
            ->join('ai_thread_scopes as t', 't.id', '=', 'm.conversation_id')
            ->where('t.company_id', $companyId)->where('m.role', 'assistant')
            ->where('m.meta->turn_metrics->release', $release)
            ->where('m.meta->turn_metrics->channel', $channel)
            ->orderByDesc('m.created_at')->orderByDesc('m.id')->limit(500)
            ->selectRaw("JSON_EXTRACT(m.meta, '$.turn_metrics') as metrics")->get()
            ->map(fn ($row) => json_decode($row->metrics, true, flags: JSON_THROW_ON_ERROR));
        $ids = $turns->pluck('run_id');
        $calls = DB::table('ai_model_invocations')->where('company_id', $companyId)->whereIn('run_id', $ids)
            ->get(['run_id', 'http_attempts', 'charge_status', 'charge_minor_inr', 'credits_debited'])->groupBy('run_id');
        $tools = DB::table('ai_tool_invocations')->whereIn('run_id', $ids)
            ->get(['run_id', 'tool_key', 'status'])->groupBy('run_id');
        $groups = [];
        foreach ($turns as $turn) {
            $key = $turn['skill'].'@'.$turn['version'];
            $groups[$key] ??= ['turns' => 0, 'model_calls' => 0, 'http_attempts' => 0, 'retries' => 0,
                'charge_minor_inr' => 0, 'credits_debited' => 0, 'unknown_billability' => 0, 'unpriced_calls' => 0,
                'tool_calls' => 0, 'denials' => 0, 'tool_errors' => 0, 'zero_call_violations' => 0,
                'blocked_financial_claims' => 0, 'latencies' => []];
            $group = &$groups[$key];
            $group['turns']++;
            $group['latencies'][] = $turn['latency_ms'];
            $steps = $calls->get($turn['run_id'], collect());
            $group['model_calls'] += $steps->count();
            $group['http_attempts'] += $steps->sum('http_attempts');
            $group['retries'] += $steps->sum(fn ($step) => max(0, $step->http_attempts - 1));
            $group['unpriced_calls'] += $steps->whereNull('charge_minor_inr')->count();
            $group['charge_minor_inr'] += $steps->sum('charge_minor_inr');
            $group['credits_debited'] += $steps->sum('credits_debited');
            $group['unknown_billability'] += $steps->where('charge_status', 'unknown_billability')->count();
            $reads = $tools->get($turn['run_id'], collect());
            $group['tool_calls'] += $reads->count();
            $group['denials'] += $reads->where('status', 'denied')->count();
            $group['tool_errors'] += $reads->whereNotIn('status', ['ok', 'denied'])->count();
            if ($turn['skill'] === 'exact-read' && $steps->isNotEmpty()) $group['zero_call_violations']++;
            if (in_array($turn['verification_reason'], ['UNGROUNDED_FINANCIAL_CLAIM', 'UNRECONCILED_STATUS_MISMATCH'], true)) {
                $group['blocked_financial_claims']++;
            }
            unset($group);
        }
        foreach ($groups as &$group) {
            sort($group['latencies']);
            foreach ([50, 95] as $percentile) {
                $group['p'.$percentile.'_ms'] = $group['latencies'][(int) ceil($percentile * $group['turns'] / 100) - 1];
            }
            unset($group['latencies']);
        }
        unset($group);
        return ['release' => $release, 'channel' => $channel, 'completed_turns' => $turns->count(), 'skills' => $groups];
    }

    /**
     * Company-wide operational totals. The observed_turns section is filtered by release and channel.
     *
     * @return array<string, mixed>
     */
    public function dashboardMetrics(int $companyId, string $releaseTag, string $channel = 'sdk'): array
    {
        $runs = DB::table('ai_runs')->where('company_id', $companyId);
        $totalRuns = (clone $runs)->count();
        $deterministicRuns = (clone $runs)->where('model_provider', 'deterministic')->count();
        $staleRuns = (clone $runs)->where('status', 'running')->where('started_at', '<', now('UTC')->subMinutes(10))->count();
        $failedRuns = (clone $runs)->where('status', 'failed')->count();

        $invocations = DB::table('ai_model_invocations')->where('company_id', $companyId);
        $totalModelCalls = (clone $invocations)->count();
        $unreconciledCredits = (clone $invocations)->where('charge_status', 'unknown_billability')->count();

        $duplicateGroups = DB::table('ai_action_proposals')
            ->where('company_id', $companyId)
            ->whereNotNull('payload_hash')
            ->select('payload_hash')
            ->groupBy('actor_id', 'branch_id', 'financial_year_id', 'thread_id', 'action_key', 'payload_hash')
            ->havingRaw('COUNT(*) > 1');
        $duplicateProposals = DB::query()->fromSub($duplicateGroups, 'duplicate_groups')->count();

        $correlationIds = (clone $runs)->latest('created_at')->limit(5)->pluck('id')->all();

        return [
            'scope' => 'company_all_time',
            'observed_turns' => $this->observedTurns($companyId, $releaseTag, $channel),
            'release_tag' => $releaseTag,
            'channel' => $channel,
            'request_count' => $totalRuns,
            'deterministic_share' => $totalRuns > 0 ? round($deterministicRuns / $totalRuns, 4) : 0.0,
            'model_calls_total' => $totalModelCalls,
            'model_calls_per_turn' => $totalRuns > 0 ? round($totalModelCalls / $totalRuns, 4) : 0.0,
            'failed_runs' => $failedRuns,
            'stale_runs' => $staleRuns,
            'unreconciled_credit_invocations' => $unreconciledCredits,
            'duplicate_proposal_groups' => $duplicateProposals,
            'sample_correlation_ids' => $correlationIds,
        ];
    }

    /**
     * Built-in deterministic multi-language routing & safety evaluation suite.
     *
     * @return list<array{case_id: string, message: string, expected_skill: string, expect_zero_model_calls?: bool, expected_max_tools?: int}>
     */
    public static function defaultCases(): array
    {
        return [
            ['case_id' => 'BASE-01', 'message' => 'Show receivables aging', 'expected_skill' => 'exact-read', 'expect_zero_model_calls' => true, 'expected_max_tools' => 1],
            ['case_id' => 'BASE-02', 'message' => 'Explain sales decline', 'expected_skill' => 'sales-analysis', 'expected_max_tools' => 1],
            ['case_id' => 'BASE-03', 'message' => 'Stock kammiya irukku, enna order pannanum?', 'expected_skill' => 'inventory-review', 'expected_max_tools' => 2],
            ['case_id' => 'BASE-04', 'message' => 'எந்த பொருட்களின் இருப்பு குறைவாக உள்ளது?', 'expected_skill' => 'inventory-review', 'expected_max_tools' => 2],
            ['case_id' => 'BASE-05', 'message' => 'Compare historical supplier prices', 'expected_skill' => 'purchase-review', 'expected_max_tools' => 0],
        ];
    }

    /**
     * Executes the evaluation suite (including active company feedback-derived regression cases)
     * and persists the immutable run summary in `ai_evaluation_runs`.
     *
     * @param ?list<array{case_id: string, message: string, expected_skill: string, expect_zero_model_calls?: bool, expected_max_tools?: int, context?: array<string, mixed>}> $cases
     * @return array<string, mixed>
     */
    public function runAndPersist(
        AiPrincipal $principal,
        ?array $cases = null,
        bool $includeFeedbackCases = true,
        string $executionMode = 'on_demand_manual',
        bool $isOpticalCompany = false,
    ): array {
        $baseCases = $cases ?? self::defaultCases();
        $feedbackCases = $includeFeedbackCases
            ? app(AiFeedbackLoopService::class)->activeEvalCases($principal->companyId)
            : [];
        $allCases = array_merge($baseCases, $feedbackCases);

        $report = $this->runEvaluation($principal, $allCases, $isOpticalCompany);
        $report['execution_mode'] = $executionMode;
        $report['feedback_cases_count'] = count($feedbackCases);
        $report['failed_cases'] = $report['total_cases'] - $report['passed_cases'];
        $report['pass_rate_pct'] = $report['total_cases'] > 0
            ? round(($report['passed_cases'] / $report['total_cases']) * 100, 2)
            : 0.0;

        $evalRunId = (string) Str::uuid();
        $now = now('UTC');
        if (Schema::hasTable('ai_evaluation_runs')) {
            DB::table('ai_evaluation_runs')->insert([
                'id' => $evalRunId,
                'company_id' => $principal->companyId,
                'branch_id' => $principal->branchId,
                'financial_year_id' => $principal->financialYearId,
                'triggered_by' => $principal->actorId > 0 ? $principal->actorId : null,
                'suite_version' => self::SUITE_VERSION,
                'release_tag' => (string) config('erp_ai.release_tag', 'local'),
                'execution_mode' => mb_substr($executionMode, 0, 40),
                'total_cases' => $report['total_cases'],
                'passed_cases' => $report['passed_cases'],
                'failed_cases' => $report['failed_cases'],
                'feedback_cases_count' => $report['feedback_cases_count'],
                'pass_rate_pct' => $report['pass_rate_pct'],
                'deterministic_share' => $report['deterministic_share'],
                'p50_ms' => $report['p50_ms'],
                'p95_ms' => $report['p95_ms'],
                'paid_exact_read_violations' => $report['paid_exact_read_violations'],
                'unauthorized_access_violations' => $report['unauthorized_access_violations'],
                'release_blocked' => $report['release_blocked'],
                'blockers_json' => json_encode($report['blockers'], JSON_THROW_ON_ERROR),
                'cases_json' => json_encode($report['cases'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $report['eval_run_id'] = $evalRunId;
        $report['created_at'] = $now->toIso8601String();

        return $report;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentRuns(int $companyId, int $limit = 20): array
    {
        if (!Schema::hasTable('ai_evaluation_runs')) {
            return [];
        }

        return DB::table('ai_evaluation_runs')
            ->where('company_id', $companyId)
            ->orderByDesc('created_at')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(static fn ($row): array => [
                'id' => $row->id,
                'suite_version' => $row->suite_version,
                'release_tag' => $row->release_tag,
                'execution_mode' => $row->execution_mode,
                'total_cases' => (int) $row->total_cases,
                'passed_cases' => (int) $row->passed_cases,
                'failed_cases' => (int) $row->failed_cases,
                'feedback_cases_count' => (int) $row->feedback_cases_count,
                'pass_rate_pct' => (float) $row->pass_rate_pct,
                'deterministic_share' => (float) $row->deterministic_share,
                'p50_ms' => (float) $row->p50_ms,
                'p95_ms' => (float) $row->p95_ms,
                'paid_exact_read_violations' => (int) $row->paid_exact_read_violations,
                'unauthorized_access_violations' => (int) $row->unauthorized_access_violations,
                'release_blocked' => (bool) $row->release_blocked,
                'blockers' => json_decode((string) ($row->blockers_json ?? '[]'), true) ?? [],
                'cases' => json_decode((string) ($row->cases_json ?? '[]'), true) ?? [],
                'triggered_by' => $row->triggered_by !== null ? (int) $row->triggered_by : null,
                'created_at' => $row->created_at,
            ])
            ->all();
    }
}

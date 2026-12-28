<?php

declare(strict_types=1);

namespace App\Ai\Observability;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Evaluation\AgentEvaluationRunner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Unified, tenant-scoped AI Observability analytics and trace explorer service.
 * Every query is strictly scoped by company_id. Zero prompts, secrets, or PII returned.
 */
final class AiObservabilityService
{
    public function __construct(
        private readonly AgentEvaluationRunner $evaluationRunner,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(
        AiPrincipal $principal,
        int $days = 30,
        ?string $releaseTag = null,
        ?string $channel = null,
    ): array {
        if (!in_array($days, [7, 30, 90], true)) {
            throw ValidationException::withMessages(['days' => 'Select 7, 30 or 90 days.']);
        }
        if ($channel !== null && !in_array($channel, ['rest', 'sse'], true)) {
            throw ValidationException::withMessages(['channel' => 'Unsupported channel filter.']);
        }

        $companyId = $principal->companyId;
        $release = $releaseTag ?: (string) config('erp_ai.release_tag', 'local');
        $since = now('UTC')->subDays($days);

        $runsQuery = DB::table('ai_runs')
            ->where('company_id', $companyId)
            ->where('created_at', '>=', $since);

        $totalRuns = (int) (clone $runsQuery)->count();
        $completedRuns = (int) (clone $runsQuery)->where('status', 'completed')->count();
        $failedRuns = (int) (clone $runsQuery)->where('status', 'failed')->count();
        $staleRuns = (int) (clone $runsQuery)
            ->where('status', 'running')
            ->where('started_at', '<', now('UTC')->subMinutes(10))
            ->count();
        $deterministicRuns = (int) (clone $runsQuery)->where('model_provider', 'deterministic')->count();

        $runRows = (clone $runsQuery)
            ->orderByDesc('created_at')
            ->limit(2000)
            ->get(['id', 'model_provider', 'status', 'error_code', 'started_at', 'completed_at', 'created_at']);

        $latencies = [];
        $daily = [];
        foreach (range(min($days, 14) - 1, 0) as $offset) {
            $day = now('UTC')->subDays($offset)->toDateString();
            $daily[$day] = [
                'day' => $day,
                'runs' => 0,
                'deterministic_runs' => 0,
                'model_runs' => 0,
                'failed_runs' => 0,
                'feedback_positive' => 0,
                'feedback_negative' => 0,
            ];
        }

        $errorCounts = [];
        foreach ($runRows as $row) {
            if ($row->started_at && $row->completed_at) {
                $ms = max(0, (int) Carbon::parse($row->started_at, 'UTC')
                    ->diffInMilliseconds(Carbon::parse($row->completed_at, 'UTC')));
                $latencies[] = $ms;
            }
            $day = Carbon::parse($row->created_at, 'UTC')->toDateString();
            if (isset($daily[$day])) {
                $daily[$day]['runs']++;
                if ($row->model_provider === 'deterministic') {
                    $daily[$day]['deterministic_runs']++;
                } else {
                    $daily[$day]['model_runs']++;
                }
                if ($row->status === 'failed') {
                    $daily[$day]['failed_runs']++;
                }
            }
            if (!empty($row->error_code)) {
                $code = (string) $row->error_code;
                $errorCounts[$code] = ($errorCounts[$code] ?? 0) + 1;
            }
        }

        sort($latencies, SORT_NUMERIC);
        $p50 = $this->percentile($latencies, 50);
        $p95 = $this->percentile($latencies, 95);

        $inv = DB::table('ai_model_invocations')
            ->where('company_id', $companyId)
            ->where('created_at', '>=', $since);
        $modelCalls = (int) (clone $inv)->count();
        $invTotals = (clone $inv)->selectRaw(
            'COALESCE(SUM(http_attempts), 0) as http_attempts,
             COALESCE(SUM(GREATEST(COALESCE(http_attempts, 0) - 1, 0)), 0) as retries,
             COALESCE(SUM(input_tokens), 0) as input_tokens,
             COALESCE(SUM(output_tokens), 0) as output_tokens,
             COALESCE(SUM(credits_debited), 0) as credits_debited,
             COALESCE(SUM(charge_minor_inr), 0) as cost_minor_inr'
        )->first();

        $toolRows = DB::table('ai_tool_invocations as ati')
            ->join('ai_runs as ar', 'ar.id', '=', 'ati.run_id')
            ->where('ar.company_id', $companyId)
            ->where('ati.created_at', '>=', $since)
            ->orderByDesc('ati.created_at')
            ->limit(5000)
            ->get(['ati.tool_key', 'ati.status', 'ati.error_code', 'ati.duration_ms']);

        $toolCalls = $toolRows->count();
        $toolDenials = 0;
        $toolErrors = 0;
        $toolsByKey = [];
        foreach ($toolRows as $tr) {
            $key = (string) $tr->tool_key;
            $toolsByKey[$key] ??= ['tool_key' => $key, 'calls' => 0, 'denials' => 0, 'errors' => 0, 'latencies' => []];
            $toolsByKey[$key]['calls']++;
            $toolsByKey[$key]['latencies'][] = (int) $tr->duration_ms;
            if ($tr->status === 'denied') {
                $toolDenials++;
                $toolsByKey[$key]['denials']++;
            } elseif ($tr->status !== 'ok') {
                $toolErrors++;
                $toolsByKey[$key]['errors']++;
            }
            if (!empty($tr->error_code)) {
                $ec = (string) $tr->error_code;
                $errorCounts[$ec] = ($errorCounts[$ec] ?? 0) + 1;
            }
        }
        $tools = [];
        foreach ($toolsByKey as $item) {
            sort($item['latencies'], SORT_NUMERIC);
            $avg = $item['calls'] > 0 ? round(array_sum($item['latencies']) / $item['calls'], 1) : 0.0;
            $tools[] = [
                'tool_key' => $item['tool_key'],
                'calls' => $item['calls'],
                'denials' => $item['denials'],
                'errors' => $item['errors'],
                'avg_ms' => $avg,
                'p95_ms' => $this->percentile($item['latencies'], 95) ?? 0,
            ];
        }
        usort($tools, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);

        $totalSpans = 0;
        if (Schema::hasTable('ai_trace_spans')) {
            $totalSpans = (int) DB::table('ai_trace_spans')
                ->where('company_id', $companyId)
                ->where('created_at', '>=', $since)
                ->count();
            $spanErrors = DB::table('ai_trace_spans')
                ->where('company_id', $companyId)
                ->where('created_at', '>=', $since)
                ->whereNotNull('error_code')
                ->selectRaw('error_code, COUNT(*) as total')
                ->groupBy('error_code')
                ->limit(10)
                ->get();
            foreach ($spanErrors as $se) {
                $code = (string) $se->error_code;
                $errorCounts[$code] = max($errorCounts[$code] ?? 0, (int) $se->total);
            }
        }

        arsort($errorCounts);
        $topErrors = [];
        foreach (array_slice($errorCounts, 0, 10, true) as $code => $count) {
            $topErrors[] = ['error_code' => $code, 'count' => $count];
        }

        // Merge observed skill telemetry across selected channel(s)
        $channels = $channel !== null ? [$channel] : ['rest', 'sse'];
        $skills = [];
        $blockedFinancialClaims = 0;
        foreach ($channels as $ch) {
            $observed = $this->evaluationRunner->observedTurns($companyId, $release, $ch);
            foreach ($observed['skills'] as $skillKey => $stats) {
                $blockedFinancialClaims += (int) ($stats['blocked_financial_claims'] ?? 0);
                if (!isset($skills[$skillKey])) {
                    $skills[$skillKey] = [
                        'skill_key' => $skillKey,
                        'skill_id' => explode('@', $skillKey)[0],
                        'turns' => 0,
                        'model_calls' => 0,
                        'http_attempts' => 0,
                        'retries' => 0,
                        'credits_debited' => 0,
                        'charge_minor_inr' => 0,
                        'tool_calls' => 0,
                        'denials' => 0,
                        'tool_errors' => 0,
                        'zero_call_violations' => 0,
                        'blocked_financial_claims' => 0,
                        'p50_ms' => (int) ($stats['p50_ms'] ?? 0),
                        'p95_ms' => (int) ($stats['p95_ms'] ?? 0),
                        'feedback_positive' => 0,
                        'feedback_negative' => 0,
                        'active_rules' => 0,
                    ];
                }
                foreach (['turns', 'model_calls', 'http_attempts', 'retries', 'credits_debited', 'charge_minor_inr', 'tool_calls', 'denials', 'tool_errors', 'zero_call_violations', 'blocked_financial_claims'] as $metric) {
                    $skills[$skillKey][$metric] += (int) ($stats[$metric] ?? 0);
                }
                $skills[$skillKey]['p50_ms'] = max($skills[$skillKey]['p50_ms'], (int) ($stats['p50_ms'] ?? 0));
                $skills[$skillKey]['p95_ms'] = max($skills[$skillKey]['p95_ms'], (int) ($stats['p95_ms'] ?? 0));
            }
        }

        // Feedback aggregation
        $feedbackTotal = 0;
        $feedbackPositive = 0;
        $feedbackNegative = 0;
        if (Schema::hasTable('ai_response_feedback')) {
            $fbRows = DB::table('ai_response_feedback')
                ->where('company_id', $companyId)
                ->where('created_at', '>=', $since)
                ->get(['skill_id', 'rating', 'created_at']);
            foreach ($fbRows as $fb) {
                $feedbackTotal++;
                $isPos = $fb->rating === 'positive';
                if ($isPos) {
                    $feedbackPositive++;
                } else {
                    $feedbackNegative++;
                }
                $day = Carbon::parse($fb->created_at, 'UTC')->toDateString();
                if (isset($daily[$day])) {
                    $daily[$day][$isPos ? 'feedback_positive' : 'feedback_negative']++;
                }
                $fbSkill = (string) ($fb->skill_id ?? 'copilot');
                foreach ($skills as &$skillItem) {
                    if ($skillItem['skill_id'] === $fbSkill) {
                        $skillItem[$isPos ? 'feedback_positive' : 'feedback_negative']++;
                    }
                }
                unset($skillItem);
            }
        }

        $activeLoopRules = 0;
        if (Schema::hasTable('ai_feedback_loop_rules')) {
            $ruleRows = DB::table('ai_feedback_loop_rules')
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->get(['skill_id']);
            $activeLoopRules = $ruleRows->count();
            foreach ($ruleRows as $rr) {
                foreach ($skills as &$skillItem) {
                    if ($rr->skill_id === null || $rr->skill_id === $skillItem['skill_id']) {
                        $skillItem['active_rules']++;
                    }
                }
                unset($skillItem);
            }
        }

        $latestEvalPassRate = null;
        $latestEvalBlocked = null;
        if (Schema::hasTable('ai_evaluation_runs')) {
            $latestEval = DB::table('ai_evaluation_runs')
                ->where('company_id', $companyId)
                ->latest('created_at')
                ->first(['pass_rate_pct', 'release_blocked']);
            if ($latestEval !== null) {
                $latestEvalPassRate = (float) $latestEval->pass_rate_pct;
                $latestEvalBlocked = (bool) $latestEval->release_blocked;
            }
        }

        $inputTokens = (int) ($invTotals->input_tokens ?? 0);
        $outputTokens = (int) ($invTotals->output_tokens ?? 0);

        return [
            'period_days' => $days,
            'release_tag' => $release,
            'channel' => $channel,
            'as_of' => now('UTC')->toIso8601String(),
            'kpis' => [
                'total_runs' => $totalRuns,
                'completed_runs' => $completedRuns,
                'failed_runs' => $failedRuns,
                'stale_runs' => $staleRuns,
                'deterministic_runs' => $deterministicRuns,
                'deterministic_share_pct' => $totalRuns > 0 ? round(($deterministicRuns / $totalRuns) * 100, 1) : 0.0,
                'p50_latency_ms' => $p50,
                'p95_latency_ms' => $p95,
                'total_spans' => $totalSpans,
                'model_calls' => $modelCalls,
                'http_attempts' => (int) ($invTotals->http_attempts ?? 0),
                'provider_retries' => (int) ($invTotals->retries ?? 0),
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $inputTokens + $outputTokens,
                'credits_debited' => (int) ($invTotals->credits_debited ?? 0),
                'cost_minor_inr' => (int) ($invTotals->cost_minor_inr ?? 0),
                'tool_calls' => $toolCalls,
                'tool_denials' => $toolDenials,
                'tool_errors' => $toolErrors,
                'blocked_financial_claims' => $blockedFinancialClaims,
                'feedback_total' => $feedbackTotal,
                'feedback_positive' => $feedbackPositive,
                'feedback_negative' => $feedbackNegative,
                'satisfaction_rate_pct' => $feedbackTotal > 0 ? round(($feedbackPositive / $feedbackTotal) * 100, 1) : null,
                'active_loop_rules' => $activeLoopRules,
                'latest_eval_pass_rate_pct' => $latestEvalPassRate,
                'latest_eval_blocked' => $latestEvalBlocked,
            ],
            'daily_series' => array_values($daily),
            'skills' => array_values($skills),
            'tools' => $tools,
            'top_errors' => $topErrors,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listTraces(
        AiPrincipal $principal,
        int $limit = 30,
        ?string $status = null,
        ?string $spanKind = null,
    ): array {
        $bounded = max(1, min(100, $limit));
        $companyId = $principal->companyId;

        $query = DB::table('ai_runs as r')
            ->where('r.company_id', $companyId)
            ->orderByDesc('r.created_at')
            ->limit($bounded);

        if ($status !== null && in_array($status, ['running', 'completed', 'failed', 'queued'], true)) {
            $query->where('r.status', $status);
        }

        if ($spanKind !== null && $spanKind !== '' && Schema::hasTable('ai_trace_spans')) {
            $query->whereExists(function ($sub) use ($companyId, $spanKind): void {
                $sub->selectRaw('1')
                    ->from('ai_trace_spans as s')
                    ->whereColumn('s.run_id', 'r.id')
                    ->where('s.company_id', $companyId)
                    ->where('s.span_kind', $spanKind);
            });
        }

        $runs = $query->get([
            'r.id',
            'r.trace_id',
            'r.agent_key',
            'r.model_provider',
            'r.model_key',
            'r.status',
            'r.error_code',
            'r.input_tokens',
            'r.output_tokens',
            'r.started_at',
            'r.completed_at',
            'r.created_at',
        ]);

        if ($runs->isEmpty()) {
            return [];
        }

        $runIds = $runs->pluck('id')->all();

        $spanCounts = Schema::hasTable('ai_trace_spans')
            ? DB::table('ai_trace_spans')
                ->where('company_id', $companyId)
                ->whereIn('run_id', $runIds)
                ->selectRaw('run_id, COUNT(*) as cnt')
                ->groupBy('run_id')
                ->pluck('cnt', 'run_id')
                ->all()
            : [];

        $modelStats = DB::table('ai_model_invocations')
            ->where('company_id', $companyId)
            ->whereIn('run_id', $runIds)
            ->selectRaw('run_id, COUNT(*) as calls, COALESCE(SUM(credits_debited), 0) as credits')
            ->groupBy('run_id')
            ->get()
            ->keyBy('run_id');

        $toolCounts = DB::table('ai_tool_invocations')
            ->whereIn('run_id', $runIds)
            ->selectRaw('run_id, COUNT(*) as cnt')
            ->groupBy('run_id')
            ->pluck('cnt', 'run_id')
            ->all();

        $feedbackByRun = Schema::hasTable('ai_response_feedback')
            ? DB::table('ai_response_feedback')
                ->where('company_id', $companyId)
                ->whereIn('run_id', $runIds)
                ->orderByDesc('created_at')
                ->get(['run_id', 'rating', 'category', 'review_status'])
                ->groupBy('run_id')
            : collect();

        $items = [];
        foreach ($runs as $run) {
            $durationMs = ($run->started_at && $run->completed_at)
                ? max(0, (int) Carbon::parse($run->started_at, 'UTC')
                    ->diffInMilliseconds(Carbon::parse($run->completed_at, 'UTC')))
                : null;
            $ms = $modelStats->get($run->id);
            $fbGroup = $feedbackByRun->get($run->id);
            $fbLatest = $fbGroup?->first();

            $items[] = [
                'run_id' => $run->id,
                'trace_id' => $run->trace_id ?: $run->id,
                'agent_key' => $run->agent_key,
                'provider' => $run->model_provider,
                'model' => $run->model_key,
                'status' => $run->status,
                'error_code' => $run->error_code,
                'duration_ms' => $durationMs,
                'span_count' => (int) ($spanCounts[$run->id] ?? 0),
                'model_calls' => (int) ($ms->calls ?? 0),
                'tool_calls' => (int) ($toolCounts[$run->id] ?? 0),
                'total_tokens' => (int) $run->input_tokens + (int) $run->output_tokens,
                'credits_debited' => (int) ($ms->credits ?? 0),
                'feedback_rating' => $fbLatest?->rating,
                'feedback_category' => $fbLatest?->category,
                'started_at' => $run->started_at,
                'completed_at' => $run->completed_at,
                'created_at' => $run->created_at,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function traceDetail(AiPrincipal $principal, string $runOrTraceId): ?array
    {
        $companyId = $principal->companyId;
        $run = DB::table('ai_runs')
            ->where('company_id', $companyId)
            ->where(static function ($q) use ($runOrTraceId): void {
                $q->where('id', $runOrTraceId)->orWhere('trace_id', $runOrTraceId);
            })
            ->first([
                'id',
                'trace_id',
                'thread_id',
                'agent_key',
                'model_provider',
                'model_key',
                'prompt_version',
                'status',
                'error_code',
                'input_tokens',
                'output_tokens',
                'started_at',
                'completed_at',
                'created_at',
            ]);

        if (!$run) {
            return null;
        }

        $traceId = $run->trace_id ?: $run->id;

        $spans = [];
        if (Schema::hasTable('ai_trace_spans')) {
            $rawSpans = DB::table('ai_trace_spans')
                ->where('company_id', $companyId)
                ->where(static function ($q) use ($run, $traceId): void {
                    $q->where('run_id', $run->id)->orWhere('trace_id', $traceId);
                })
                ->orderBy('started_at')
                ->orderBy('created_at')
                ->limit(200)
                ->get();

            $originMs = null;
            foreach ($rawSpans as $sp) {
                $startMs = $sp->started_at ? (int) (Carbon::parse($sp->started_at, 'UTC')->getTimestampMs()) : null;
                if ($startMs !== null && ($originMs === null || $startMs < $originMs)) {
                    $originMs = $startMs;
                }
            }

            foreach ($rawSpans as $sp) {
                $startMs = $sp->started_at ? (int) (Carbon::parse($sp->started_at, 'UTC')->getTimestampMs()) : null;
                $offsetMs = ($originMs !== null && $startMs !== null) ? max(0, $startMs - $originMs) : 0;
                $spans[] = [
                    'id' => $sp->id,
                    'span_id' => $sp->span_id,
                    'parent_span_id' => $sp->parent_span_id,
                    'span_kind' => $sp->span_kind,
                    'name' => $sp->name,
                    'status' => $sp->status,
                    'error_code' => $sp->error_code,
                    'duration_ms' => (int) $sp->duration_ms,
                    'offset_ms' => $offsetMs,
                    'input_tokens' => $sp->input_tokens !== null ? (int) $sp->input_tokens : null,
                    'output_tokens' => $sp->output_tokens !== null ? (int) $sp->output_tokens : null,
                    'credits_debited' => $sp->credits_debited !== null ? (int) $sp->credits_debited : null,
                    'attributes' => $sp->attributes_json ? (json_decode((string) $sp->attributes_json, true) ?? []) : [],
                    'started_at' => $sp->started_at,
                    'ended_at' => $sp->ended_at,
                ];
            }
        }

        $modelInvocations = DB::table('ai_model_invocations')
            ->where('company_id', $companyId)
            ->where('run_id', $run->id)
            ->orderBy('step_number')
            ->get([
                'id',
                'step_number',
                'provider',
                'model',
                'model_purpose',
                'status',
                'input_tokens',
                'output_tokens',
                'duration_ms',
                'http_attempts',
                'charge_status',
                'credits_debited',
                'charge_minor_inr',
                'created_at',
            ])
            ->map(static fn ($row): array => (array) $row)
            ->all();

        $toolInvocations = DB::table('ai_tool_invocations')
            ->where('run_id', $run->id)
            ->orderBy('created_at')
            ->get([
                'id',
                'tool_key',
                'schema_version',
                'authorization_decision',
                'status',
                'duration_ms',
                'error_code',
                'input_redacted',
                'created_at',
            ])
            ->map(static fn ($row): array => [
                'id' => $row->id,
                'tool_key' => $row->tool_key,
                'schema_version' => $row->schema_version,
                'authorization_decision' => $row->authorization_decision,
                'status' => $row->status,
                'duration_ms' => (int) $row->duration_ms,
                'error_code' => $row->error_code,
                'input_redacted' => $row->input_redacted ? (json_decode((string) $row->input_redacted, true) ?? []) : [],
                'created_at' => $row->created_at,
            ])
            ->all();

        $feedback = Schema::hasTable('ai_response_feedback')
            ? DB::table('ai_response_feedback')
                ->where('company_id', $companyId)
                ->where('run_id', $run->id)
                ->orderByDesc('created_at')
                ->get(['id', 'rating', 'category', 'comment_redacted', 'review_status', 'created_at'])
                ->map(static fn ($row): array => (array) $row)
                ->all()
            : [];

        $durationMs = ($run->started_at && $run->completed_at)
            ? max(0, (int) Carbon::parse($run->started_at, 'UTC')
                ->diffInMilliseconds(Carbon::parse($run->completed_at, 'UTC')))
            : null;

        return [
            'run' => [
                'run_id' => $run->id,
                'trace_id' => $traceId,
                'thread_id' => $run->thread_id,
                'agent_key' => $run->agent_key,
                'provider' => $run->model_provider,
                'model' => $run->model_key,
                'prompt_version' => $run->prompt_version,
                'status' => $run->status,
                'error_code' => $run->error_code,
                'duration_ms' => $durationMs,
                'input_tokens' => (int) $run->input_tokens,
                'output_tokens' => (int) $run->output_tokens,
                'started_at' => $run->started_at,
                'completed_at' => $run->completed_at,
                'created_at' => $run->created_at,
            ],
            'spans' => $spans,
            'model_invocations' => $modelInvocations,
            'tool_invocations' => $toolInvocations,
            'feedback' => $feedback,
        ];
    }

    /**
     * @param list<int> $sorted
     */
    private function percentile(array $sorted, int $percent): ?int
    {
        $count = count($sorted);
        if ($count === 0) {
            return null;
        }
        $idx = max(0, min($count - 1, (int) ceil(($percent / 100) * $count) - 1));

        return $sorted[$idx];
    }
}

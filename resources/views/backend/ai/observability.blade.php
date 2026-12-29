@extends('backend.layout.main')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/stock-report.css') }}">
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/ai-observability.css') }}">
@endpush

@section('content')
@php $k = $summary['kpis']; @endphp
<main class="container-fluid py-3 ai-obs-workspace" aria-labelledby="ai-obs-heading">
    <!-- Top Command Bar -->
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1 id="ai-obs-heading"><i class="dripicons-graph-line text-primary"></i> AI Observability &amp; Governance</h1>
            <span class="comm-title-badge"><i class="dripicons-lock"></i> Scoped to active company · Zero prompt or PII exposure</span>
        </div>
        <div class="ai-obs-period-pills" aria-label="Reporting period">
            @foreach([7, 30, 90] as $p)
                <a class="btn btn-sm {{ $days === $p ? 'btn-primary' : 'btn-outline-secondary' }}"
                   href="{{ route('ai.observability.index', ['days' => $p]) }}">{{ $p }}d</a>
            @endforeach
        </div>
        <div class="comm-actions">
            <button type="button" id="btn-run-ai-evals" class="btn btn-primary btn-action-pill">
                <i class="dripicons-checkmark"></i> Run Evaluation Suite
            </button>
            <a class="btn btn-secondary btn-action-pill" href="{{ route('ai.operations') }}">AI Operations</a>
            <a class="btn btn-outline-secondary btn-action-pill" href="{{ route('ai.workspace') }}">Ask Zolo</a>
        </div>
    </div>

    <div id="ai-obs-banner" class="alert ai-obs-status-banner mb-0" role="status" hidden></div>

    @unless($enabled)
        <div class="alert alert-warning mb-0" role="status">
            AI is currently disabled for this company. Historical telemetry remains readable below.
        </div>
    @endunless

    <!-- Canonical KPI Summary Strip -->
    <div class="kpi-summary-strip ai-obs-kpi-grid d-print-none">
        <div class="kpi-card">
            <div>
                <div class="kpi-label">TOTAL AI RUNS ({{ $days }}D)</div>
                <div class="kpi-number">{{ number_format($k['total_runs']) }}</div>
                <div class="kpi-subtext text-success font-weight-bold">{{ number_format($k['deterministic_share_pct'], 1) }}% zero-LLM deterministic</div>
            </div>
            <div class="z-icon-tile z-tone-primary">
                <i class="dripicons-pulse u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">P95 / P50 LATENCY</div>
                <div class="kpi-number">{{ $k['p95_latency_ms'] === null ? '—' : number_format($k['p95_latency_ms']) . ' ms' }}</div>
                <div class="kpi-subtext">P50: {{ $k['p50_latency_ms'] === null ? '—' : number_format($k['p50_latency_ms']) . ' ms' }} · {{ number_format($k['total_spans']) }} spans</div>
            </div>
            <div class="z-icon-tile z-tone-info">
                <i class="dripicons-clock u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">CREDITS &amp; EST. COST</div>
                <div class="kpi-number">{{ number_format($k['credits_debited']) }}</div>
                <div class="kpi-subtext">₹{{ number_format($k['cost_minor_inr'] / 100, 2) }} · {{ number_format($k['provider_retries']) }} retries</div>
            </div>
            <div class="z-icon-tile z-tone-warning">
                <i class="dripicons-wallet u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">TOOL CALLS / BLOCKED</div>
                <div class="kpi-number">{{ number_format($k['tool_calls']) }}</div>
                <div class="kpi-subtext">{{ number_format($k['tool_denials']) }} denied · {{ number_format($k['blocked_financial_claims']) }} claims guarded</div>
            </div>
            <div class="z-icon-tile z-tone-neutral">
                <i class="dripicons-stack u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">LATEST EVAL PASS RATE</div>
                <div class="kpi-number">{{ $k['latest_eval_pass_rate_pct'] === null ? '—' : number_format($k['latest_eval_pass_rate_pct'], 1) . '%' }}</div>
                <div class="kpi-subtext">
                    @if($k['latest_eval_blocked'] === null)
                        Not run yet ({{ $suiteVersion }})
                    @elseif($k['latest_eval_blocked'])
                        <span class="text-danger font-weight-bold">Release blocked</span>
                    @else
                        <span class="text-success font-weight-bold">Release clear</span>
                    @endif
                </div>
            </div>
            <div class="z-icon-tile {{ $k['latest_eval_blocked'] ? 'z-tone-danger' : 'z-tone-success' }}">
                <i class="dripicons-checkmark u-fs-18px"></i>
            </div>
        </div>
        <div class="kpi-card">
            <div>
                <div class="kpi-label">USER SATISFACTION</div>
                <div class="kpi-number">{{ $k['satisfaction_rate_pct'] === null ? '—' : number_format($k['satisfaction_rate_pct'], 1) . '%' }}</div>
                <div class="kpi-subtext">{{ number_format($k['feedback_positive']) }}👍 / {{ number_format($k['feedback_negative']) }}👎 · {{ number_format($k['active_loop_rules']) }} active rules</div>
            </div>
            <div class="z-icon-tile z-tone-primary">
                <i class="dripicons-thumbs-up u-fs-18px"></i>
            </div>
        </div>
    </div>

    <!-- Primary 4-Tab Observability Console -->
    <div class="desk-card-wrapper">
        <ul class="nav nav-tabs ai-obs-tabs" id="ai-obs-tablist" role="tablist">
            <li class="nav-item">
                <a class="nav-link active" id="tab-obs-analytics" data-toggle="tab" href="#pane-obs-analytics" role="tab" aria-controls="pane-obs-analytics" aria-selected="true">
                    <i class="dripicons-graph-bar mr-1"></i> Analytics &amp; Skills
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" id="tab-obs-traces" data-toggle="tab" href="#pane-obs-traces" role="tab" aria-controls="pane-obs-traces" aria-selected="false">
                    <i class="dripicons-network-1 mr-1"></i> Traces &amp; Spans ({{ count($traces) }})
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" id="tab-obs-evals" data-toggle="tab" href="#pane-obs-evals" role="tab" aria-controls="pane-obs-evals" aria-selected="false">
                    <i class="dripicons-checklist mr-1"></i> Evaluations ({{ count($evalRuns) }})
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" id="tab-obs-feedback" data-toggle="tab" href="#pane-obs-feedback" role="tab" aria-controls="pane-obs-feedback" aria-selected="false">
                    <i class="dripicons-conversation mr-1"></i> Feedback Loop ({{ count($feedbackItems) }})
                </a>
            </li>
        </ul>

        <div class="tab-content p-3">
            <!-- Tab 1: Analytics & Skills -->
            <div class="tab-pane fade show active" id="pane-obs-analytics" role="tabpanel" aria-labelledby="tab-obs-analytics">
                <h2 class="ai-obs-section-title">Per-Skill Performance &amp; Guardrails</h2>
                <p class="ai-obs-section-note">Release tag: <span class="badge badge-light border">{{ $summary['release_tag'] }}</span> · Aggregates completed turns across REST and SSE without storing prompt text.</p>
                <div class="table-responsive mb-4">
                    <table class="table table-sm table-hover">
                        <thead>
                            <tr>
                                <th>Skill</th>
                                <th class="text-right">Turns</th>
                                <th class="text-right">Model Calls</th>
                                <th class="text-right">Retries</th>
                                <th class="text-right">P50 / P95</th>
                                <th class="text-right">Blocked Claims</th>
                                <th class="text-right">Feedback</th>
                                <th class="text-right">Active Rules</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($summary['skills'] as $sk)
                                <tr>
                                    <td class="ai-obs-mono">{{ $sk['skill_key'] }}</td>
                                    <td class="text-right">{{ $sk['turns'] }}</td>
                                    <td class="text-right">{{ $sk['model_calls'] }}</td>
                                    <td class="text-right">{{ $sk['retries'] }}</td>
                                    <td class="text-right ai-obs-mono">{{ $sk['p50_ms'] }} / {{ $sk['p95_ms'] }} ms</td>
                                    <td class="text-right">{{ $sk['blocked_financial_claims'] }}</td>
                                    <td class="text-right">{{ $sk['feedback_positive'] }}👍 / {{ $sk['feedback_negative'] }}👎</td>
                                    <td class="text-right">{{ $sk['active_rules'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="8" class="ai-obs-empty">No completed skill turns recorded for this release tag yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="row">
                    <div class="col-lg-7 mb-3">
                        <h2 class="ai-obs-section-title">Daily Run &amp; Feedback Trend (UTC)</h2>
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th class="text-right">Runs</th>
                                        <th class="text-right">0-LLM</th>
                                        <th class="text-right">Model</th>
                                        <th class="text-right">Failed</th>
                                        <th class="text-right">Feedback</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach(array_reverse($summary['daily_series']) as $day)
                                        <tr>
                                            <td class="ai-obs-mono">{{ $day['day'] }}</td>
                                            <td class="text-right">{{ $day['runs'] }}</td>
                                            <td class="text-right">{{ $day['deterministic_runs'] }}</td>
                                            <td class="text-right">{{ $day['model_runs'] }}</td>
                                            <td class="text-right">{{ $day['failed_runs'] }}</td>
                                            <td class="text-right">{{ $day['feedback_positive'] }}👍 / {{ $day['feedback_negative'] }}👎</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="col-lg-5 mb-3">
                        <h2 class="ai-obs-section-title">Tool Latency &amp; Top Error Codes</h2>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm">
                                <thead>
                                    <tr>
                                        <th>Tool</th>
                                        <th class="text-right">Calls</th>
                                        <th class="text-right">Denied/Err</th>
                                        <th class="text-right">P95</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($summary['tools'] as $tool)
                                        <tr>
                                            <td class="ai-obs-mono">{{ $tool['tool_key'] }}</td>
                                            <td class="text-right">{{ $tool['calls'] }}</td>
                                            <td class="text-right">{{ $tool['denials'] }} / {{ $tool['errors'] }}</td>
                                            <td class="text-right ai-obs-mono">{{ $tool['p95_ms'] }} ms</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="ai-obs-empty">No tool calls recorded in this window.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <h3 class="ai-obs-section-title">Top Error &amp; Guard Codes</h3>
                        <ul class="list-group list-group-flush">
                            @forelse($summary['top_errors'] as $err)
                                <li class="list-group-item d-flex justify-content-between align-items-center px-2 py-1">
                                    <span class="ai-obs-mono">{{ $err['error_code'] }}</span>
                                    <span class="badge badge-danger">{{ $err['count'] }}</span>
                                </li>
                            @empty
                                <li class="list-group-item px-2 py-1 text-muted small">Zero error codes recorded in this period.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Tab 2: Traces & Spans -->
            <div class="tab-pane fade" id="pane-obs-traces" role="tabpanel" aria-labelledby="tab-obs-traces">
                <h2 class="ai-obs-section-title">Recent Traces</h2>
                <p class="ai-obs-section-note">Select any run to inspect its parent-child span waterfall (`turn → route → skill → model → tool → verifier → approval → execution`).</p>
                <div class="table-responsive">
                    <table class="table table-sm table-hover">
                        <thead>
                            <tr>
                                <th>Trace ID</th>
                                <th>Provider / Model</th>
                                <th class="text-right">Spans</th>
                                <th class="text-right">Model / Tools</th>
                                <th class="text-right">Tokens / Credits</th>
                                <th class="text-right">Duration</th>
                                <th>Status</th>
                                <th>Feedback</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($traces as $tr)
                                <tr>
                                    <td class="ai-obs-mono">{{ \Illuminate\Support\Str::limit($tr['trace_id'], 12, '…') }}</td>
                                    <td><span class="badge badge-light border">{{ $tr['provider'] ?: '—' }}</span> <span class="ai-obs-mono">{{ $tr['model'] ?: '' }}</span></td>
                                    <td class="text-right">{{ $tr['span_count'] }}</td>
                                    <td class="text-right">{{ $tr['model_calls'] }} / {{ $tr['tool_calls'] }}</td>
                                    <td class="text-right ai-obs-mono">{{ number_format($tr['total_tokens']) }} / {{ $tr['credits_debited'] }}</td>
                                    <td class="text-right ai-obs-mono">{{ $tr['duration_ms'] === null ? '—' : $tr['duration_ms'] . ' ms' }}</td>
                                    <td>
                                        @php
                                            $badge = match($tr['status']) {
                                                'completed' => 'badge-success',
                                                'failed' => 'badge-danger',
                                                'running' => 'badge-warning',
                                                default => 'badge-secondary',
                                            };
                                        @endphp
                                        <span class="badge {{ $badge }}">{{ $tr['status'] }}</span>
                                    </td>
                                    <td>
                                        @if($tr['feedback_rating'] === 'positive')
                                            <span class="badge badge-success">Helpful</span>
                                        @elseif($tr['feedback_rating'] === 'negative')
                                            <span class="badge badge-danger">{{ $tr['feedback_category'] ?: 'Needs work' }}</span>
                                        @else
                                            <span class="text-muted small">—</span>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        <button type="button" class="btn btn-sm btn-outline-primary js-inspect-trace" data-run-id="{{ $tr['run_id'] }}">Inspect</button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="ai-obs-empty">No AI runs recorded for this company yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div id="ai-obs-waterfall-panel" class="ai-obs-waterfall-panel" hidden>
                    <div class="d-flex flex-wrap justify-content-between align-items-center">
                        <strong id="ai-obs-waterfall-title" class="ai-obs-mono">Trace</strong>
                        <span id="ai-obs-waterfall-meta" class="small text-muted"></span>
                    </div>
                    <div id="ai-obs-span-list" class="ai-obs-span-list"></div>
                </div>
            </div>

            <!-- Tab 3: Evaluations -->
            <div class="tab-pane fade" id="pane-obs-evals" role="tabpanel" aria-labelledby="tab-obs-evals">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                    <div>
                        <h2 class="ai-obs-section-title">Evaluation Run History</h2>
                        <p class="ai-obs-section-note mb-0">Suite <span class="badge badge-light border">{{ $suiteVersion }}</span> · {{ $activeFeedbackCases }} active feedback-derived regression cases included automatically.</p>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover">
                        <thead>
                            <tr>
                                <th>Run Date (UTC)</th>
                                <th>Suite / Release</th>
                                <th>Mode</th>
                                <th class="text-right">Passed / Total</th>
                                <th class="text-right">Feedback Cases</th>
                                <th class="text-right">Pass Rate</th>
                                <th class="text-right">P95</th>
                                <th>Gate Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($evalRuns as $er)
                                <tr>
                                    <td class="ai-obs-mono">{{ $er['created_at'] }}</td>
                                    <td class="ai-obs-mono">{{ $er['suite_version'] }} · {{ $er['release_tag'] }}</td>
                                    <td>{{ $er['execution_mode'] }}</td>
                                    <td class="text-right">{{ $er['passed_cases'] }} / {{ $er['total_cases'] }}</td>
                                    <td class="text-right">{{ $er['feedback_cases_count'] }}</td>
                                    <td class="text-right font-weight-bold">{{ number_format($er['pass_rate_pct'], 1) }}%</td>
                                    <td class="text-right ai-obs-mono">{{ number_format($er['p95_ms'], 2) }} ms</td>
                                    <td>
                                        @if($er['release_blocked'])
                                            <span class="badge badge-danger">Blocked ({{ implode(', ', $er['blockers']) }})</span>
                                        @else
                                            <span class="badge badge-success">Pass</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="8" class="ai-obs-empty">No persisted evaluation runs yet. Click <strong>Run Evaluation Suite</strong> above to run and record your first baseline.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tab 4: Feedback Loop -->
            <div class="tab-pane fade" id="pane-obs-feedback" role="tabpanel" aria-labelledby="tab-obs-feedback">
                <h2 class="ai-obs-section-title">User Feedback Queue</h2>
                <p class="ai-obs-section-note">Unreviewed comments <strong>never</strong> enter model prompts. Promote verified findings into eval cases, approved company preferences, or strict verification templates.</p>
                <div class="table-responsive mb-4">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Trace / Skill</th>
                                <th>Rating</th>
                                <th>Category</th>
                                <th>Redacted Note</th>
                                <th>Status</th>
                                <th>Review &amp; Promote</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($feedbackItems as $fb)
                                <tr>
                                    <td class="ai-obs-mono">
                                        {{ \Illuminate\Support\Str::limit($fb['trace_id'] ?? $fb['run_id'], 10, '…') }}
                                        <div class="text-muted">{{ $fb['skill_id'] ?: 'copilot' }}</div>
                                    </td>
                                    <td>
                                        <span class="badge {{ $fb['rating'] === 'positive' ? 'badge-success' : 'badge-danger' }}">
                                            {{ $fb['rating'] === 'positive' ? 'Helpful' : 'Needs work' }}
                                        </span>
                                    </td>
                                    <td class="ai-obs-mono">{{ $fb['category'] ?: '—' }}</td>
                                    <td>{{ $fb['comment_redacted'] ?: '—' }}</td>
                                    <td><span class="badge badge-light border">{{ str_replace('_', ' ', $fb['review_status']) }}</span></td>
                                    <td>
                                        <details>
                                            <summary class="small text-primary font-weight-bold">Manage</summary>
                                            <form class="ai-obs-review-form js-fb-review-form" data-feedback-id="{{ $fb['id'] }}">
                                                <select class="form-control form-control-sm js-fb-decision" name="decision">
                                                    <option value="reviewed">Mark reviewed</option>
                                                    <option value="promote_eval">Promote to Eval Case</option>
                                                    <option value="promote_guidance">Approve Copilot Guidance</option>
                                                    <option value="promote_guard">Enable Verification Guard</option>
                                                    <option value="dismissed">Dismiss</option>
                                                </select>
                                                <div class="js-fb-eval-fields" hidden>
                                                    <select class="form-control form-control-sm mb-1" name="expected_skill">
                                                        @foreach($availableSkills as $skId)
                                                            <option value="{{ $skId }}">{{ $skId }}</option>
                                                        @endforeach
                                                    </select>
                                                    <input type="text" class="form-control form-control-sm" name="message" maxlength="240" placeholder="Sanitized test prompt">
                                                </div>
                                                <div class="js-fb-guidance-fields" hidden>
                                                    <input type="text" class="form-control form-control-sm mb-1" name="title" maxlength="140" placeholder="Preference title">
                                                    <input type="text" class="form-control form-control-sm" name="guidance" maxlength="240" placeholder="Approved formatting preference">
                                                </div>
                                                <div class="js-fb-guard-fields" hidden>
                                                    <select class="form-control form-control-sm" name="skill_id">
                                                        <option value="">All skills in this company</option>
                                                        @foreach($availableSkills as $skId)
                                                            <option value="{{ $skId }}">{{ $skId }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <input type="text" class="form-control form-control-sm" name="review_notes" maxlength="500" placeholder="Review note (optional)">
                                                <button type="submit" class="btn btn-sm btn-primary">Save Decision</button>
                                            </form>
                                        </details>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="ai-obs-empty">No user feedback submitted yet. Users can rate assistant replies directly inside Ask Zolo.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <h2 class="ai-obs-section-title">Active &amp; Historical Feedback-Loop Rules</h2>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>Title</th>
                                <th>Skill</th>
                                <th>Status</th>
                                <th>Approved At</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($rules as $rule)
                                <tr>
                                    <td><span class="badge badge-primary">{{ str_replace('_', ' ', $rule['rule_type']) }}</span></td>
                                    <td>{{ $rule['title'] }}</td>
                                    <td class="ai-obs-mono">{{ $rule['skill_id'] ?: 'all' }}</td>
                                    <td>
                                        <span class="badge {{ $rule['is_active'] ? 'badge-success' : 'badge-secondary' }}">
                                            {{ $rule['is_active'] ? 'Active' : 'Revoked' }}
                                        </span>
                                    </td>
                                    <td class="ai-obs-mono">{{ $rule['approved_at'] }}</td>
                                    <td class="text-right">
                                        @if($rule['is_active'])
                                            <button type="button" class="btn btn-sm btn-outline-danger js-revoke-rule" data-rule-id="{{ $rule['id'] }}">Revoke</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="ai-obs-empty">No feedback-loop rules promoted yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>
@endsection

@push('scripts')
    <script>
        window.zoloAiObservability = {
            traceDetailBase: @json(url('ai/observability/traces')),
            runEvalsUrl: @json(route('ai.observability.evals.run')),
            reviewFeedbackBase: @json(url('ai/observability/feedback')),
            revokeRuleBase: @json(url('ai/observability/rules')),
        };
    </script>
    <script src="{{ versioned_asset('js/ai-observability.js') }}"></script>
@endpush

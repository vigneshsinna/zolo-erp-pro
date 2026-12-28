<?php

declare(strict_types=1);

namespace App\Ai\Observability;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Security\AiDataClassificationPolicy;
use App\Ai\Skills\RuntimeSkillRegistry;
use App\Ai\Telemetry\TelemetryDispatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Governed, tenant-scoped closed feedback loop connecting user ratings back into:
 *   1. Regression evaluation suites (`eval_case`)
 *   2. Admin-approved formatting/presentation guidance (`copilot_guidance`)
 *   3. Deterministic financial verification hardening (`verification_guard` + auto-threshold)
 *
 * Unreviewed feedback NEVER enters model prompts.
 */
final class AiFeedbackLoopService
{
    public const CATEGORIES = [
        'accurate',
        'wrong_numbers',
        'wrong_tool_or_route',
        'missing_context',
        'slow_or_timeout',
        'unclear_format',
        'other',
    ];

    public const AUTO_GUARD_THRESHOLD = 3;

    private const FORBIDDEN_GUIDANCE_PATTERNS = [
        '/ignore\s+(?:all\s+)?(?:previous|prior|above)\s+instructions?/i',
        '/\bsystem\s*:/i',
        '/\bassistant\s*:/i',
        '/\bbypass\b/i',
        '/\bapprove\s+automatically\b/i',
        '/\bauto[\s-]?approve\b/i',
        '/\bdisable\s+(?:verification|approval|security|guard|audit|tenant)\b/i',
        '/\bother\s+company\b/i',
        '/\bcross[\s-]?tenant\b/i',
    ];

    public function __construct(
        private readonly AiDataClassificationPolicy $classificationPolicy,
        private readonly TelemetryDispatcher $telemetry,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function submitFeedback(AiPrincipal $principal, array $input): array
    {
        if (!Schema::hasTable('ai_response_feedback')) {
            throw ValidationException::withMessages(['feedback' => 'Feedback storage is not yet migrated.']);
        }

        $data = Validator::make($input, [
            'run_id' => ['required', 'uuid'],
            'rating' => ['required', 'in:positive,negative'],
            'category' => ['nullable', 'in:' . implode(',', self::CATEGORIES)],
            'comment' => ['nullable', 'string', 'max:500'],
            'message_id' => ['nullable', 'string', 'max:36'],
        ])->validate();

        $run = DB::table('ai_runs')
            ->where('id', $data['run_id'])
            ->where('company_id', $principal->companyId)
            ->where('actor_id', $principal->actorId)
            ->first(['id', 'thread_id', 'trace_id', 'model_provider']);

        if (!$run) {
            throw new AuthorizationException('You can only rate your own AI responses in the active company.');
        }

        $skillId = $run->model_provider === 'deterministic' ? 'exact-read' : 'copilot';
        $route = $run->model_provider === 'deterministic' ? 'deterministic' : 'copilot';
        $releaseTag = (string) config('erp_ai.release_tag', 'local');

        if (!empty($run->thread_id) && Schema::hasTable('agent_conversation_messages')) {
            $metaJson = DB::table('agent_conversation_messages')
                ->where('conversation_id', $run->thread_id)
                ->where('role', 'assistant')
                ->where('meta->turn_metrics->run_id', $run->id)
                ->value('meta');
            if (is_string($metaJson) && $metaJson !== '') {
                $meta = json_decode($metaJson, true);
                if (is_array($meta['turn_metrics'] ?? null)) {
                    $tm = $meta['turn_metrics'];
                    if (!empty($tm['skill'])) {
                        $skillId = mb_substr((string) $tm['skill'], 0, 64);
                    }
                    if (!empty($tm['channel'])) {
                        $route = mb_substr((string) $tm['channel'], 0, 32);
                    }
                    if (!empty($tm['release'])) {
                        $releaseTag = mb_substr((string) $tm['release'], 0, 64);
                    }
                }
            }
        }

        $category = $data['category'] ?? ($data['rating'] === 'positive' ? 'accurate' : 'other');
        $commentRedacted = $this->sanitizeComment($data['comment'] ?? null);
        $now = now('UTC');

        $existing = DB::table('ai_response_feedback')
            ->where('company_id', $principal->companyId)
            ->where('actor_id', $principal->actorId)
            ->where('run_id', $run->id)
            ->first(['id', 'review_status']);

        if ($existing) {
            $id = (string) $existing->id;
            DB::table('ai_response_feedback')->where('id', $id)->update([
                'message_id' => $data['message_id'] ?? null,
                'rating' => $data['rating'],
                'category' => $category,
                'comment_redacted' => $commentRedacted,
                'updated_at' => $now,
            ]);
            $reviewStatus = (string) $existing->review_status;
        } else {
            $id = (string) Str::uuid();
            $reviewStatus = 'open';
            DB::table('ai_response_feedback')->insert([
                'id' => $id,
                'company_id' => $principal->companyId,
                'branch_id' => $principal->branchId,
                'financial_year_id' => $principal->financialYearId,
                'actor_id' => $principal->actorId,
                'thread_id' => $run->thread_id,
                'run_id' => $run->id,
                'message_id' => $data['message_id'] ?? null,
                'trace_id' => $run->trace_id ?: $run->id,
                'skill_id' => $skillId,
                'route' => $route,
                'release_tag' => $releaseTag,
                'rating' => $data['rating'],
                'category' => $category,
                'comment_redacted' => $commentRedacted,
                'review_status' => $reviewStatus,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->telemetry->recordEvent('ai.feedback.submitted', [
            'run_id' => $run->id,
            'skill_id' => $skillId,
            'rating' => $data['rating'],
            'category' => $category,
            'status' => $data['rating'],
        ], $principal);
        $this->telemetry->recordFeedbackScore($principal, $data['rating'], $category);

        return [
            'id' => $id,
            'run_id' => $run->id,
            'trace_id' => $run->trace_id ?: $run->id,
            'skill_id' => $skillId,
            'rating' => $data['rating'],
            'category' => $category,
            'comment_redacted' => $commentRedacted,
            'review_status' => $reviewStatus,
            'auto_guard_active' => $this->shouldForceVerifiedTemplate($principal->companyId, $skillId),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFeedback(
        AiPrincipal $principal,
        ?string $status = null,
        ?string $rating = null,
        int $limit = 50,
    ): array {
        if (!Schema::hasTable('ai_response_feedback')) {
            return [];
        }

        $query = DB::table('ai_response_feedback')
            ->where('company_id', $principal->companyId)
            ->orderByDesc('created_at')
            ->limit(max(1, min(100, $limit)));

        if ($status !== null && in_array($status, ['open', 'reviewed', 'promoted_to_eval', 'promoted_to_guidance', 'promoted_to_guard', 'dismissed'], true)) {
            $query->where('review_status', $status);
        }
        if ($rating !== null && in_array($rating, ['positive', 'negative'], true)) {
            $query->where('rating', $rating);
        }

        return $query->get([
            'id',
            'run_id',
            'trace_id',
            'skill_id',
            'route',
            'release_tag',
            'rating',
            'category',
            'comment_redacted',
            'review_status',
            'reviewed_by',
            'reviewed_at',
            'review_notes',
            'created_at',
        ])->map(static fn ($row): array => (array) $row)->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRules(AiPrincipal $principal, bool $activeOnly = false): array
    {
        if (!Schema::hasTable('ai_feedback_loop_rules')) {
            return [];
        }

        $query = DB::table('ai_feedback_loop_rules')
            ->where('company_id', $principal->companyId)
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->limit(100);

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->get()->map(static fn ($row): array => [
            'id' => $row->id,
            'source_feedback_id' => $row->source_feedback_id,
            'rule_type' => $row->rule_type,
            'skill_id' => $row->skill_id,
            'title' => $row->title,
            'payload' => json_decode((string) $row->payload_json, true) ?? [],
            'is_active' => (bool) $row->is_active,
            'approved_by' => (int) $row->approved_by,
            'approved_at' => $row->approved_at,
            'revoked_by' => $row->revoked_by !== null ? (int) $row->revoked_by : null,
            'revoked_at' => $row->revoked_at,
            'created_at' => $row->created_at,
        ])->all();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function reviewAndPromote(AiPrincipal $admin, string $feedbackId, array $input): array
    {
        if (!Schema::hasTable('ai_response_feedback') || !Schema::hasTable('ai_feedback_loop_rules')) {
            throw ValidationException::withMessages(['feedback' => 'Observability feedback tables are unavailable.']);
        }

        $data = Validator::make($input, [
            'decision' => ['required', 'in:reviewed,dismissed,promote_eval,promote_guidance,promote_guard'],
            'review_notes' => ['nullable', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:140'],
            'skill_id' => ['nullable', 'string', 'max:64'],
            'expected_skill' => ['nullable', 'string', 'max:64'],
            'message' => ['nullable', 'string', 'max:240'],
            'expect_zero_model_calls' => ['nullable', 'boolean'],
            'expected_max_tools' => ['nullable', 'integer', 'between:0,5'],
            'guidance' => ['nullable', 'string', 'max:240'],
        ])->validate();

        $decision = (string) $data['decision'];
        $notes = $this->sanitizeComment($data['review_notes'] ?? null);

        return DB::transaction(function () use ($admin, $feedbackId, $data, $decision, $notes): array {
            $feedback = DB::table('ai_response_feedback')
                ->where('id', $feedbackId)
                ->where('company_id', $admin->companyId)
                ->lockForUpdate()
                ->first();

            if (!$feedback) {
                throw new AuthorizationException('Feedback item not found in the active company.');
            }

            $ruleCreated = null;
            $now = now('UTC');

            if ($decision === 'promote_eval') {
                $expectedSkill = trim((string) ($data['expected_skill'] ?? ''));
                $this->assertValidSkillId($expectedSkill, allowExactRead: true);
                $message = $this->sanitizeComment($data['message'] ?? null);
                if ($message === null || $message === '') {
                    throw ValidationException::withMessages(['message' => 'Provide a sanitized test prompt for the evaluation case.']);
                }

                $ruleId = (string) Str::uuid();
                $payload = [
                    'case_id' => 'FB-' . strtoupper(substr($feedbackId, 0, 8)),
                    'message' => $message,
                    'expected_skill' => $expectedSkill,
                    'expect_zero_model_calls' => (bool) ($data['expect_zero_model_calls'] ?? ($expectedSkill === 'exact-read')),
                    'expected_max_tools' => isset($data['expected_max_tools']) ? (int) $data['expected_max_tools'] : 2,
                ];
                $title = trim((string) ($data['title'] ?? ''));
                if ($title === '') {
                    $title = "Eval regression: {$expectedSkill}";
                }
                DB::table('ai_feedback_loop_rules')->insert([
                    'id' => $ruleId,
                    'company_id' => $admin->companyId,
                    'branch_id' => $admin->branchId,
                    'source_feedback_id' => $feedback->id,
                    'rule_type' => 'eval_case',
                    'skill_id' => $expectedSkill,
                    'title' => mb_substr($this->sanitizeComment($title) ?? $title, 0, 140),
                    'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_active' => true,
                    'approved_by' => $admin->actorId,
                    'approved_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ruleCreated = ['id' => $ruleId, 'rule_type' => 'eval_case', 'payload' => $payload];
            } elseif ($decision === 'promote_guidance') {
                $rawGuidance = trim((string) ($data['guidance'] ?? ''));
                if ($rawGuidance === '') {
                    throw ValidationException::withMessages(['guidance' => 'Provide approved formatting or clarity guidance.']);
                }
                foreach (self::FORBIDDEN_GUIDANCE_PATTERNS as $pattern) {
                    if (preg_match($pattern, $rawGuidance)) {
                        throw ValidationException::withMessages(['guidance' => 'Guidance cannot weaken security, approvals, verification, or tenant isolation.']);
                    }
                }
                $cleanGuidance = $this->sanitizeComment($rawGuidance);
                if ($cleanGuidance === null || $cleanGuidance === '') {
                    throw ValidationException::withMessages(['guidance' => 'Guidance was empty after sanitization.']);
                }
                $skillId = isset($data['skill_id']) && trim((string) $data['skill_id']) !== ''
                    ? trim((string) $data['skill_id'])
                    : null;
                if ($skillId !== null) {
                    $this->assertValidSkillId($skillId, allowExactRead: true);
                }

                $title = trim((string) ($data['title'] ?? ''));
                if ($title === '') {
                    $title = $skillId !== null ? "Guidance: {$skillId}" : 'Company response preference';
                }
                $ruleId = (string) Str::uuid();
                $payload = ['guidance' => mb_substr($cleanGuidance, 0, 240)];
                DB::table('ai_feedback_loop_rules')->insert([
                    'id' => $ruleId,
                    'company_id' => $admin->companyId,
                    'branch_id' => $admin->branchId,
                    'source_feedback_id' => $feedback->id,
                    'rule_type' => 'copilot_guidance',
                    'skill_id' => $skillId,
                    'title' => mb_substr($this->sanitizeComment($title) ?? $title, 0, 140),
                    'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_active' => true,
                    'approved_by' => $admin->actorId,
                    'approved_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ruleCreated = ['id' => $ruleId, 'rule_type' => 'copilot_guidance', 'payload' => $payload];
            } elseif ($decision === 'promote_guard') {
                $skillId = isset($data['skill_id']) && trim((string) $data['skill_id']) !== ''
                    ? trim((string) $data['skill_id'])
                    : ($feedback->skill_id ?: null);
                $title = trim((string) ($data['title'] ?? ''));
                if ($title === '') {
                    $title = $skillId !== null ? "Strict verified template: {$skillId}" : 'Strict verified template: All skills';
                }
                $ruleId = (string) Str::uuid();
                $payload = ['force_verified_template' => true];
                DB::table('ai_feedback_loop_rules')->insert([
                    'id' => $ruleId,
                    'company_id' => $admin->companyId,
                    'branch_id' => $admin->branchId,
                    'source_feedback_id' => $feedback->id,
                    'rule_type' => 'verification_guard',
                    'skill_id' => $skillId,
                    'title' => mb_substr($this->sanitizeComment($title) ?? $title, 0, 140),
                    'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'is_active' => true,
                    'approved_by' => $admin->actorId,
                    'approved_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ruleCreated = ['id' => $ruleId, 'rule_type' => 'verification_guard', 'payload' => $payload];
            }

            $reviewStatus = match ($decision) {
                'promote_eval' => 'promoted_to_eval',
                'promote_guidance' => 'promoted_to_guidance',
                'promote_guard' => 'promoted_to_guard',
                'dismissed' => 'dismissed',
                default => 'reviewed',
            };

            DB::table('ai_response_feedback')->where('id', $feedback->id)->update([
                'review_status' => $reviewStatus,
                'reviewed_by' => $admin->actorId,
                'reviewed_at' => $now,
                'review_notes' => $notes,
                'updated_at' => $now,
            ]);

            $this->telemetry->recordEvent('ai.feedback.reviewed', [
                'feedback_id' => $feedback->id,
                'decision' => $decision,
                'review_status' => $reviewStatus,
                'status' => $reviewStatus,
            ], $admin);

            return [
                'feedback_id' => $feedback->id,
                'review_status' => $reviewStatus,
                'rule' => $ruleCreated,
            ];
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeRule(AiPrincipal $admin, string $ruleId): array
    {
        if (!Schema::hasTable('ai_feedback_loop_rules')) {
            throw new AuthorizationException('Rule not found.');
        }

        $updated = DB::table('ai_feedback_loop_rules')
            ->where('id', $ruleId)
            ->where('company_id', $admin->companyId)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'revoked_by' => $admin->actorId,
                'revoked_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

        if ($updated === 0) {
            throw new AuthorizationException('Active feedback-loop rule not found in the active company.');
        }

        $this->telemetry->recordEvent('ai.feedback_rule.revoked', [
            'rule_id' => $ruleId,
            'status' => 'revoked',
        ], $admin);

        return ['id' => $ruleId, 'is_active' => false];
    }

    /**
     * Returns up to 5 admin-approved formatting/presentation preferences for this company.
     *
     * @return list<string>
     */
    public function activeGuidanceForCopilot(AiPrincipal $principal, ?string $skillId = null): array
    {
        if (!Schema::hasTable('ai_feedback_loop_rules')) {
            return [];
        }

        $rows = DB::table('ai_feedback_loop_rules')
            ->where('company_id', $principal->companyId)
            ->where('rule_type', 'copilot_guidance')
            ->where('is_active', true)
            ->where(static function ($q) use ($skillId): void {
                $q->whereNull('skill_id');
                if ($skillId !== null && $skillId !== '') {
                    $q->orWhere('skill_id', $skillId);
                }
            })
            ->orderByDesc('approved_at')
            ->limit(5)
            ->pluck('payload_json');

        $guidance = [];
        foreach ($rows as $json) {
            $payload = json_decode((string) $json, true);
            $text = is_array($payload) ? trim((string) ($payload['guidance'] ?? '')) : '';
            if ($text !== '') {
                $guidance[] = mb_substr($text, 0, 240);
            }
        }

        return $guidance;
    }

    /**
     * @return list<array{case_id: string, message: string, expected_skill: string, expect_zero_model_calls?: bool, expected_max_tools?: int}>
     */
    public function activeEvalCases(int $companyId): array
    {
        if (!Schema::hasTable('ai_feedback_loop_rules')) {
            return [];
        }

        $rows = DB::table('ai_feedback_loop_rules')
            ->where('company_id', $companyId)
            ->where('rule_type', 'eval_case')
            ->where('is_active', true)
            ->orderByDesc('approved_at')
            ->limit(50)
            ->get(['id', 'payload_json']);

        $cases = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload_json, true);
            if (!is_array($payload) || empty($payload['message']) || empty($payload['expected_skill'])) {
                continue;
            }
            $cases[] = [
                'case_id' => (string) ($payload['case_id'] ?? ('FB-' . substr((string) $row->id, 0, 8))),
                'message' => (string) $payload['message'],
                'expected_skill' => (string) $payload['expected_skill'],
                'expect_zero_model_calls' => (bool) ($payload['expect_zero_model_calls'] ?? false),
                'expected_max_tools' => isset($payload['expected_max_tools']) ? (int) $payload['expected_max_tools'] : 2,
            ];
        }

        return $cases;
    }

    /**
     * Returns true if an admin activated a verification guard rule OR if >= 3 negative
     * `wrong_numbers` reports arrived for this company (and optional skill) within 7 days.
     */
    public function shouldForceVerifiedTemplate(int $companyId, ?string $skillId = null): bool
    {
        if (Schema::hasTable('ai_feedback_loop_rules')) {
            $hasRule = DB::table('ai_feedback_loop_rules')
                ->where('company_id', $companyId)
                ->where('rule_type', 'verification_guard')
                ->where('is_active', true)
                ->where(static function ($q) use ($skillId): void {
                    $q->whereNull('skill_id');
                    if ($skillId !== null && $skillId !== '') {
                        $q->orWhere('skill_id', $skillId);
                    }
                })
                ->exists();
            if ($hasRule) {
                return true;
            }
        }

        if (Schema::hasTable('ai_response_feedback')) {
            $negativeCount = DB::table('ai_response_feedback')
                ->where('company_id', $companyId)
                ->where('rating', 'negative')
                ->where('category', 'wrong_numbers')
                ->where('created_at', '>=', now('UTC')->subDays(7))
                ->when($skillId !== null && $skillId !== '', static fn ($q) => $q->where('skill_id', $skillId))
                ->count();
            if ($negativeCount >= self::AUTO_GUARD_THRESHOLD) {
                return true;
            }
        }

        return false;
    }

    private function assertValidSkillId(string $skillId, bool $allowExactRead = false): void
    {
        if ($allowExactRead && in_array($skillId, ['exact-read', 'copilot'], true)) {
            return;
        }
        $registry = app(RuntimeSkillRegistry::class);
        if (!array_key_exists($skillId, $registry->all())) {
            throw ValidationException::withMessages(['skill_id' => "Unknown runtime skill [{$skillId}]."]);
        }
    }

    private function sanitizeComment(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $sanitized = $this->classificationPolicy->sanitizeOutboundPrompt($trimmed);
        // Also mask standalone 10-12 digit phone-like sequences in user comments.
        $sanitized = (string) preg_replace('/(?<!\d)(?:\+?91[\s-]?)?[6-9]\d{9}(?!\d)/', '[REDACTED_PHONE]', $sanitized);
        $sanitized = strip_tags($sanitized);
        $sanitized = trim((string) preg_replace('/\s+/u', ' ', $sanitized));

        return $sanitized === '' ? null : mb_substr($sanitized, 0, 500);
    }
}

<?php

declare(strict_types=1);

namespace App\Ai\Observability;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Security\AiDataClassificationPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Request-scoped parent/child span recorder persisting technical trace waterfalls
 * into `ai_trace_spans`. Strictly excludes prompts, raw messages, tool payloads,
 * credentials, and PII. Failures are logged and never break ERP execution.
 */
final class AiTraceRecorder
{
    private const BLOCKED_ATTR_KEY_PATTERN = '/(prompt|message|content|text|raw|body|payload|password|token|secret|gstin|phone|email|aadhaar|card|ssn|pan|bank|account_no|api_key)/i';

    private const ALLOWED_KINDS = [
        'turn',
        'route',
        'skill',
        'plan_step',
        'model',
        'tool',
        'verifier',
        'proposal',
        'approval',
        'execution',
    ];

    /**
     * @var array<int, array{span_id: string, trace_id: string, run_id: string, parent_span_id: ?string, started_hr: int, started_at: string, span_kind: string, name: string, principal: ?AiPrincipal}>
     */
    private array $stack = [];

    private ?bool $tableExists = null;

    public function __construct(
        private readonly ?AiDataClassificationPolicy $classificationPolicy = null,
    ) {}

    public function currentSpanId(): ?string
    {
        if ($this->stack === []) {
            return null;
        }

        return $this->stack[array_key_last($this->stack)]['span_id'];
    }

    public function currentTraceId(): ?string
    {
        if ($this->stack === []) {
            return null;
        }

        return $this->stack[array_key_last($this->stack)]['trace_id'];
    }

    public function startSpan(
        ?AiPrincipal $principal,
        string $spanKind,
        string $name,
        ?string $runId = null,
        ?string $parentSpanId = null,
    ): string {
        $spanId = substr(bin2hex(random_bytes(8)), 0, 16);
        $resolvedRunId = $this->resolveRunId($principal, $runId);
        $resolvedTraceId = $this->resolveTraceId($principal, $resolvedRunId);
        $resolvedParent = $parentSpanId ?? $this->currentSpanId();

        $this->stack[] = [
            'span_id' => $spanId,
            'trace_id' => $resolvedTraceId,
            'run_id' => $resolvedRunId,
            'parent_span_id' => $resolvedParent,
            'started_hr' => hrtime(true),
            'started_at' => now('UTC')->format('Y-m-d H:i:s.v'),
            'span_kind' => $this->normalizeKind($spanKind),
            'name' => mb_substr(trim($name), 0, 120),
            'principal' => $principal,
        ];

        return $spanId;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function finishSpan(
        string $spanId,
        string $status = 'ok',
        array $attributes = [],
        ?string $errorCode = null,
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?int $creditsDebited = null,
    ): void {
        $foundIndex = null;
        foreach ($this->stack as $idx => $frame) {
            if ($frame['span_id'] === $spanId) {
                $foundIndex = $idx;
                break;
            }
        }

        if ($foundIndex === null) {
            return;
        }

        $frame = $this->stack[$foundIndex];
        array_splice($this->stack, $foundIndex, 1);

        $durationMs = max(0, (int) round((hrtime(true) - $frame['started_hr']) / 1_000_000));
        $endedAt = now('UTC')->format('Y-m-d H:i:s.v');

        $this->persist([
            'id' => (string) Str::uuid(),
            'trace_id' => $frame['trace_id'],
            'run_id' => $frame['run_id'],
            'span_id' => $frame['span_id'],
            'parent_span_id' => $frame['parent_span_id'],
            'company_id' => $frame['principal']?->companyId ?? 0,
            'branch_id' => $frame['principal']?->branchId,
            'financial_year_id' => $frame['principal']?->financialYearId,
            'actor_id' => $frame['principal']?->actorId,
            'span_kind' => $frame['span_kind'],
            'name' => $frame['name'],
            'status' => $this->normalizeStatus($status),
            'error_code' => $errorCode !== null ? mb_substr($errorCode, 0, 80) : null,
            'duration_ms' => min(86_400_000, $durationMs),
            'input_tokens' => $inputTokens !== null ? max(0, $inputTokens) : null,
            'output_tokens' => $outputTokens !== null ? max(0, $outputTokens) : null,
            'credits_debited' => $creditsDebited !== null ? max(0, $creditsDebited) : null,
            'attributes_json' => $this->encodeAttributes($attributes),
            'started_at' => $frame['started_at'],
            'ended_at' => $endedAt,
            'created_at' => now('UTC'),
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function recordSpan(
        ?AiPrincipal $principal,
        string $spanKind,
        string $name,
        int $durationMs,
        string $status = 'ok',
        array $attributes = [],
        ?string $errorCode = null,
        ?string $runId = null,
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?int $creditsDebited = null,
    ): ?string {
        if ($principal === null || $principal->companyId <= 0) {
            return null;
        }

        $spanId = substr(bin2hex(random_bytes(8)), 0, 16);
        $resolvedRunId = $this->resolveRunId($principal, $runId);
        $resolvedTraceId = $this->resolveTraceId($principal, $resolvedRunId);
        $boundedMs = max(0, min(86_400_000, $durationMs));
        $endTime = now('UTC');
        $startTime = $endTime->copy()->subMilliseconds($boundedMs);

        $this->persist([
            'id' => (string) Str::uuid(),
            'trace_id' => $resolvedTraceId,
            'run_id' => $resolvedRunId,
            'span_id' => $spanId,
            'parent_span_id' => $this->currentSpanId(),
            'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId,
            'financial_year_id' => $principal->financialYearId,
            'actor_id' => $principal->actorId,
            'span_kind' => $this->normalizeKind($spanKind),
            'name' => mb_substr(trim($name), 0, 120),
            'status' => $this->normalizeStatus($status),
            'error_code' => $errorCode !== null ? mb_substr($errorCode, 0, 80) : null,
            'duration_ms' => $boundedMs,
            'input_tokens' => $inputTokens !== null ? max(0, $inputTokens) : null,
            'output_tokens' => $outputTokens !== null ? max(0, $outputTokens) : null,
            'credits_debited' => $creditsDebited !== null ? max(0, $creditsDebited) : null,
            'attributes_json' => $this->encodeAttributes($attributes),
            'started_at' => $startTime->format('Y-m-d H:i:s.v'),
            'ended_at' => $endTime->format('Y-m-d H:i:s.v'),
            'created_at' => $endTime,
        ]);

        return $spanId;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function persist(array $row): void
    {
        if (($row['company_id'] ?? 0) <= 0) {
            return;
        }

        try {
            if (!$this->hasTable()) {
                return;
            }
            DB::table('ai_trace_spans')->insert($row);
        } catch (Throwable $e) {
            if (function_exists('app') && app()->bound('log')) {
                Log::warning('AI trace span persistence skipped.', [
                    'run_id' => $row['run_id'] ?? null,
                    'span_kind' => $row['span_kind'] ?? null,
                    'exception_type' => $e::class,
                ]);
            }
        }
    }

    private function hasTable(): bool
    {
        if ($this->tableExists !== null) {
            return $this->tableExists;
        }
        if (!function_exists('app') || !app()->bound('db')) {
            return false;
        }

        $exists = Schema::hasTable('ai_trace_spans');
        if ($exists) {
            $this->tableExists = true;
        }

        return $exists;
    }

    private function resolveRunId(?AiPrincipal $principal, ?string $runId): string
    {
        if (is_string($runId) && $runId !== '') {
            return mb_substr($runId, 0, 36);
        }
        if ($principal !== null && $principal->requestId !== '') {
            return mb_substr($principal->requestId, 0, 36);
        }
        $corr = $this->requestCorrelationId();
        if ($corr !== null) {
            return mb_substr($corr, 0, 36);
        }

        return (string) Str::uuid();
    }

    private function resolveTraceId(?AiPrincipal $principal, string $fallbackRunId): string
    {
        $stackTrace = $this->currentTraceId();
        if ($stackTrace !== null && $stackTrace !== '') {
            return mb_substr($stackTrace, 0, 64);
        }
        if ($principal !== null && $principal->requestId !== '') {
            return mb_substr($principal->requestId, 0, 64);
        }
        $corr = $this->requestCorrelationId();
        if ($corr !== null) {
            return mb_substr($corr, 0, 64);
        }

        return mb_substr($fallbackRunId, 0, 64);
    }

    private function requestCorrelationId(): ?string
    {
        if (!function_exists('request') || !app()->bound('request')) {
            return null;
        }
        $req = request();
        $id = $req->attributes->get('erp.correlation_id') ?? $req->attributes->get('erp.request_id');
        if (is_string($id) && preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/D', $id)) {
            return $id;
        }

        return null;
    }

    private function normalizeKind(string $kind): string
    {
        $clean = strtolower(trim($kind));

        return in_array($clean, self::ALLOWED_KINDS, true) ? $clean : 'tool';
    }

    private function normalizeStatus(string $status): string
    {
        $clean = strtolower(trim($status));
        if ($clean === '') {
            return 'ok';
        }

        return mb_substr($clean, 0, 24);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function encodeAttributes(array $attributes): ?string
    {
        if ($attributes === []) {
            return null;
        }

        $policy = $this->classificationPolicy
            ?? (function_exists('app') && app()->bound(AiDataClassificationPolicy::class)
                ? app(AiDataClassificationPolicy::class)
                : null);

        $sanitized = $policy !== null ? $policy->sanitizePayload($attributes) : $attributes;
        $filtered = $this->filterTechnicalAttributes($sanitized);
        if ($filtered === []) {
            return null;
        }

        return json_encode($filtered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string|int, mixed> $attributes
     * @return array<string|int, mixed>
     */
    private function filterTechnicalAttributes(array $attributes, int $depth = 0): array
    {
        if ($depth > 2) {
            return [];
        }

        $safe = [];
        foreach ($attributes as $key => $value) {
            if (is_string($key) && preg_match(self::BLOCKED_ATTR_KEY_PATTERN, $key)) {
                continue;
            }
            if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
                $safe[$key] = $value;
            } elseif (is_string($value)) {
                $safe[$key] = mb_strlen($value) > 200 ? mb_substr($value, 0, 200) : $value;
            } elseif (is_array($value) && count($value) <= 12) {
                $nested = $this->filterTechnicalAttributes($value, $depth + 1);
                if ($nested !== []) {
                    $safe[$key] = $nested;
                }
            }
        }

        return $safe;
    }
}

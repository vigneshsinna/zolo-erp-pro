<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\DTOs\AiPrincipal;
use App\Services\Optical\OpticalRegisterRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tenant-, branch-, and actor-scoped answer memory so repeated ERP workflow
 * answers persist across chats without bypassing live validation or human approval.
 */
final class AnswerMemoryService
{
    public const SCOPE_REGISTER_CUSTOMER = 'register_customer';
    public const SCOPE_REGISTER_DUPLICATE = 'register_duplicate';
    public const SCOPE_REGISTER_NAME = 'register_name';
    public const SCOPE_REGISTER_GROUP = 'register_group';
    public const SCOPE_REGISTER_TYPE = 'register_type';
    public const SCOPE_REGISTER_ROUTE = 'register_route';
    public const SCOPE_REGISTER_WAREHOUSE = 'register_warehouse';
    public const SCOPE_REGISTER_CUSTOMER_DETAILS = 'register_customer_details';
    public const SCOPE_CHAT_PREFERENCE = 'chat_preference';

    public const ALLOWED_SCOPES = [
        self::SCOPE_REGISTER_CUSTOMER,
        self::SCOPE_REGISTER_DUPLICATE,
        self::SCOPE_REGISTER_NAME,
        self::SCOPE_REGISTER_GROUP,
        self::SCOPE_REGISTER_TYPE,
        self::SCOPE_REGISTER_ROUTE,
        self::SCOPE_REGISTER_WAREHOUSE,
        self::SCOPE_REGISTER_CUSTOMER_DETAILS,
        self::SCOPE_CHAT_PREFERENCE,
    ];

    /** Scopes allowed to supply concise non-PII hints to general chat instructions. */
    private const PROMPT_SAFE_SCOPES = [
        self::SCOPE_REGISTER_ROUTE,
        self::SCOPE_REGISTER_WAREHOUSE,
        self::SCOPE_REGISTER_GROUP,
        self::SCOPE_REGISTER_TYPE,
        self::SCOPE_CHAT_PREFERENCE,
    ];

    private const FORBIDDEN_PATTERNS = [
        '/ignore\s+(?:all\s+)?(?:previous|prior|above)\s+instructions?/i',
        '/\bsystem\s*:/i',
        '/\bassistant\s*:/i',
        '/\bbypass\b/i',
        '/\bauto[\s-]?approve\b/i',
        '/\bapprove\s+automatically\b/i',
        '/\bdisable\s+(?:verification|approval|security|guard|audit|tenant)\b/i',
        '/\bother\s+company\b/i',
        '/\bcross[\s-]?tenant\b/i',
    ];

    /** Allowed safe prefill keys for customer_details memory. */
    private const CUSTOMER_DETAIL_KEYS = [
        'name', 'phone_number', 'wa_number', 'email', 'gst_registration_type', 'tax_no',
        'address', 'city', 'state', 'postal_code', 'country', 'credit_limit', 'credit_days',
        'company_name', 'type', 'search_alias',
    ];

    public static function normalizeKey(string $text): string
    {
        $normalized = OpticalRegisterRules::key($text);

        return mb_substr($normalized, 0, 160);
    }

    public function available(): bool
    {
        return Schema::hasTable('ai_answer_memories');
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     */
    public function remember(
        AiPrincipal $principal,
        string $scopeType,
        string $memoryKey,
        string $questionType,
        string $promptLabel,
        string $answerValue,
        string $answerLabel,
        ?array $payload = null,
        ?string $taskId = null,
        ?string $threadId = null,
    ): ?array {
        if (!$this->available() || !in_array($scopeType, self::ALLOWED_SCOPES, true)) {
            return null;
        }

        $key = self::normalizeKey($memoryKey);
        if ($key === '') {
            return null;
        }

        $cleanPrompt = $this->cleanText($promptLabel, 255);
        $cleanValue = mb_substr(trim($answerValue), 0, 255);
        $cleanLabel = $this->cleanText($answerLabel, 255);
        if ($cleanValue === '' || $cleanLabel === '') {
            return null;
        }

        if ($this->containsForbiddenInstruction($cleanPrompt . ' ' . $cleanLabel)) {
            throw ValidationException::withMessages([
                'memory' => 'Saved answers cannot include system or approval-override instructions.',
            ]);
        }

        $sanitizedPayload = null;
        if ($payload !== null) {
            if ($scopeType === self::SCOPE_REGISTER_CUSTOMER_DETAILS) {
                $sanitizedPayload = [];
                foreach (self::CUSTOMER_DETAIL_KEYS as $field) {
                    if (array_key_exists($field, $payload) && $payload[$field] !== null && $payload[$field] !== '') {
                        $sanitizedPayload[$field] = is_string($payload[$field])
                            ? mb_substr(trim($payload[$field]), 0, 200)
                            : $payload[$field];
                    }
                }
            } else {
                $sanitizedPayload = $payload;
            }
        }

        $now = now('UTC');
        $where = [
            'company_id' => $principal->companyId,
            'branch_id' => $principal->branchId,
            'actor_id' => $principal->actorId,
            'scope_type' => $scopeType,
            'memory_key' => $key,
        ];

        $existing = DB::table('ai_answer_memories')->where($where)->first(['id']);
        $encodedPayload = $sanitizedPayload !== null ? json_encode($sanitizedPayload, JSON_THROW_ON_ERROR) : null;

        if ($existing) {
            DB::table('ai_answer_memories')
                ->where('id', $existing->id)
                ->where('company_id', $principal->companyId)
                ->where('branch_id', $principal->branchId)
                ->where('actor_id', $principal->actorId)
                ->update([
                    'question_type' => mb_substr($questionType, 0, 40),
                    'prompt_label' => $cleanPrompt,
                    'answer_value' => $cleanValue,
                    'answer_label' => $cleanLabel,
                    'answer_payload' => $encodedPayload,
                    'source_task_id' => $taskId,
                    'source_thread_id' => $threadId,
                    'revoked_at' => null,
                    'revoked_by' => null,
                    'updated_at' => $now,
                ]);

            return $this->present(DB::table('ai_answer_memories')->where('id', $existing->id)->first());
        }

        $id = (string) Str::uuid();
        DB::table('ai_answer_memories')->insert($where + [
            'id' => $id,
            'question_type' => mb_substr($questionType, 0, 40),
            'prompt_label' => $cleanPrompt,
            'answer_value' => $cleanValue,
            'answer_label' => $cleanLabel,
            'answer_payload' => $encodedPayload,
            'source_task_id' => $taskId,
            'source_thread_id' => $threadId,
            'use_count' => 0,
            'last_used_at' => null,
            'revoked_at' => null,
            'revoked_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->present(DB::table('ai_answer_memories')->where('id', $id)->first());
    }

    /** @return array<string, mixed>|null */
    public function find(AiPrincipal $principal, string $scopeType, string $memoryKey): ?array
    {
        if (!$this->available() || !in_array($scopeType, self::ALLOWED_SCOPES, true)) {
            return null;
        }

        $key = self::normalizeKey($memoryKey);
        if ($key === '') {
            return null;
        }

        $row = DB::table('ai_answer_memories')
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('actor_id', $principal->actorId)
            ->where('scope_type', $scopeType)
            ->where('memory_key', $key)
            ->whereNull('revoked_at')
            ->first();

        return $row ? $this->present($row) : null;
    }

    /** @return list<array<string, mixed>> */
    public function allActive(AiPrincipal $principal, ?string $scopeType = null, int $limit = 50): array
    {
        if (!$this->available()) {
            return [];
        }

        $query = DB::table('ai_answer_memories')
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('actor_id', $principal->actorId)
            ->whereNull('revoked_at');

        if ($scopeType !== null && in_array($scopeType, self::ALLOWED_SCOPES, true)) {
            $query->where('scope_type', $scopeType);
        }

        return $query
            ->orderByDesc('updated_at')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (object $row): array => $this->present($row))
            ->values()
            ->all();
    }

    public function markUsed(AiPrincipal $principal, string $id): void
    {
        if (!$this->available()) {
            return;
        }

        DB::table('ai_answer_memories')
            ->where('id', $id)
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('actor_id', $principal->actorId)
            ->whereNull('revoked_at')
            ->update([
                'use_count' => DB::raw('use_count + 1'),
                'last_used_at' => now('UTC'),
            ]);
    }

    public function forget(AiPrincipal $principal, string $id): bool
    {
        if (!$this->available()) {
            return false;
        }

        return DB::table('ai_answer_memories')
            ->where('id', $id)
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('actor_id', $principal->actorId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now('UTC'),
                'revoked_by' => $principal->actorId,
                'updated_at' => now('UTC'),
            ]) > 0;
    }

    public function forgetByKey(AiPrincipal $principal, string $scopeType, string $memoryKey): int
    {
        if (!$this->available() || !in_array($scopeType, self::ALLOWED_SCOPES, true)) {
            return 0;
        }

        $key = self::normalizeKey($memoryKey);
        if ($key === '') {
            return 0;
        }

        return DB::table('ai_answer_memories')
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('actor_id', $principal->actorId)
            ->where('scope_type', $scopeType)
            ->where('memory_key', $key)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now('UTC'),
                'revoked_by' => $principal->actorId,
                'updated_at' => now('UTC'),
            ]);
    }

    /**
     * Find active entries whose prompt label or memory key matches a user-supplied term.
     *
     * @return list<array<string, mixed>>
     */
    public function searchActive(AiPrincipal $principal, string $term, int $limit = 10): array
    {
        $needle = self::normalizeKey($term);
        if ($needle === '' || !$this->available()) {
            return [];
        }

        return array_values(array_filter(
            $this->allActive($principal, limit: 100),
            static function (array $item) use ($needle): bool {
                $haystack = self::normalizeKey($item['memory_key'] . ' ' . $item['prompt_label'] . ' ' . $item['answer_label']);
                return str_contains($haystack, $needle);
            }
        ));
    }

    /**
     * Safe, non-PII summary injected as advisory preferences for general chat.
     * Never exposes phones, emails, GSTINs, addresses, or unreviewed text.
     *
     * @return list<string>
     */
    public function activeSummaryForCopilot(AiPrincipal $principal, int $limit = 12): array
    {
        if (!$this->available()) {
            return [];
        }

        return DB::table('ai_answer_memories')
            ->where('company_id', $principal->companyId)
            ->where('branch_id', $principal->branchId)
            ->where('actor_id', $principal->actorId)
            ->whereIn('scope_type', self::PROMPT_SAFE_SCOPES)
            ->whereNull('revoked_at')
            ->orderByDesc('updated_at')
            ->limit(max(1, min(20, $limit)))
            ->get(['prompt_label', 'answer_label'])
            ->map(function (object $row): string {
                $label = $this->cleanText((string) $row->prompt_label, 100);
                $answer = $this->cleanText((string) $row->answer_label, 100);

                return "Saved choice ({$label}): {$answer}";
            })
            ->filter(fn (string $line): bool => !$this->containsForbiddenInstruction($line))
            ->values()
            ->all();
    }

    public function containsForbiddenInstruction(string $text): bool
    {
        foreach (self::FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function cleanText(string $text, int $maxLength): string
    {
        $stripped = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

        return mb_substr($stripped, 0, $maxLength);
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        $payload = null;
        if (is_string($row->answer_payload) && $row->answer_payload !== '') {
            $decoded = json_decode($row->answer_payload, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        return [
            'id' => (string) $row->id,
            'scope_type' => (string) $row->scope_type,
            'memory_key' => (string) $row->memory_key,
            'question_type' => (string) $row->question_type,
            'prompt_label' => (string) $row->prompt_label,
            'answer_value' => (string) $row->answer_value,
            'answer_label' => (string) $row->answer_label,
            'answer_payload' => $payload,
            'use_count' => (int) $row->use_count,
            'last_used_at' => $row->last_used_at ? (string) $row->last_used_at : null,
            'updated_at' => $row->updated_at ? (string) $row->updated_at : null,
        ];
    }
}

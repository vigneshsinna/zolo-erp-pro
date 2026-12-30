<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\AnswerMemoryService;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic runtime skill for viewing, remembering, and forgetting scoped
 * workflow answers and user preferences across chats with zero model spend.
 */
final class AnswerMemorySkill
{
    public const SKILL_ID = 'answer-memory';

    /** @return array{action: string, target?: string, value?: string}|null */
    public static function match(string $utterance): ?array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $utterance));
        if ($text === '' || mb_strlen($text) > 200) {
            return null;
        }

        // Never intercept explicit ERP write/approval requests.
        if (preg_match('/\b(?:approve|reject|post|execute|delete|invoice|bill|purchase\s+order|sales\s+order|payment)\b/iu', $text)) {
            return null;
        }

        // Query saved memory / preferences.
        if (preg_match('/^(?:please\s+)?(?:show|list|view|get|what(?:\s+did\s+you|\s+have\s+you|\x27s|\s+is|\s+are))\s+(?:me\s+)?(?:all\s+)?(?:my\s+|the\s+)?(?:saved\s+answers?|remembered\s+answers?|ai\s+memory|memory|saved\s+preferences?|remember)\??$/iu', $text)
            || preg_match('/^(?:saved\s+answers|remembered\s+answers|my\s+preferences|show\s+memory)\??$/iu', $text)) {
            return ['action' => 'list'];
        }

        // Bulk reset request -> never wipe silently; surface review card.
        if (preg_match('/^(?:please\s+)?(?:forget|clear|reset|remove)\s+(?:all|every(?:thing)?)(?:\s+(?:saved\s+)?(?:answers?|memory|preferences?))?[.!]?$/iu', $text)) {
            return ['action' => 'forget_all_info'];
        }

        // Forget one explicit saved key.
        if (preg_match('/^(?:please\s+)?(?:forget|clear|reset|remove)\s+(?:the\s+|my\s+)?(?:saved\s+(?:answer|preference|match)\s+(?:for|about)\s+)?["\x{201C}]?([^"\x{201D}.!?]{2,80})["\x{201D}]?[.!]?$/iu', $text, $m)) {
            $target = trim($m[1]);
            if (preg_match('/\b(?:customer|supplier|product|order|invoice|bill|warehouse|sale)\s+#?\d+\b/iu', $target)) {
                return null;
            }
            if (!preg_match('/^(?:this|that|it|draft|task|chat|thread|conversation|history)$/iu', $target)) {
                return ['action' => 'forget', 'target' => $target];
            }
        }

        // Explicit save of a safe preference (strictly validated against prompt injection).
        if (preg_match('/^(?:please\s+)?remember(?:\s+that)?\s+(.{4,140})$/iu', $text, $m)) {
            return ['action' => 'remember_preference', 'value' => trim($m[1], " .!")];
        }

        return null;
    }

    /**
     * @param array{action: string, target?: string, value?: string} $intent
     * @return array{message: string, answer_status: string, facts: list<array<string, mixed>>, sources: list<array<string, string>>}
     */
    public function handle(AiPrincipal $principal, array $intent): array
    {
        $service = app(AnswerMemoryService::class);
        if (!$service->available()) {
            return [
                'message' => 'Saved answer memory is not migrated yet in this environment. Run migrations to enable cross-chat memory.',
                'answer_status' => 'needs_input',
                'facts' => [],
                'sources' => [],
            ];
        }

        $action = $intent['action'];

        if ($action === 'forget_all_info') {
            $items = $service->allActive($principal);
            return [
                'message' => $items === []
                    ? 'You have no saved answers in this company and branch yet.'
                    : 'I will not clear all saved answers from chat automatically. Use the Forget button beside each saved answer below.',
                'answer_status' => 'verified',
                'facts' => [$this->fact($items)],
                'sources' => [],
            ];
        }

        if ($action === 'forget') {
            $target = (string) ($intent['target'] ?? '');
            $matches = $service->searchActive($principal, $target);
            if ($matches === []) {
                $items = $service->allActive($principal);
                return [
                    'message' => "No saved answer matched “{$target}”. Here are your currently saved answers for this branch.",
                    'answer_status' => 'needs_input',
                    'facts' => [$this->fact($items)],
                    'sources' => [],
                ];
            }
            if (count($matches) > 1) {
                return [
                    'message' => "Multiple saved answers matched “{$target}”. Click Forget beside the exact item you want to remove.",
                    'answer_status' => 'needs_input',
                    'facts' => [$this->fact($matches)],
                    'sources' => [],
                ];
            }
            $one = $matches[0];
            $service->forget($principal, $one['id']);
            $remaining = $service->allActive($principal);
            return [
                'message' => "Forgot saved answer for **{$one['prompt_label']}** (`{$one['answer_label']}`). I will ask again the next time it comes up.",
                'answer_status' => 'verified',
                'facts' => [$this->fact($remaining)],
                'sources' => [],
            ];
        }

        if ($action === 'remember_preference') {
            $raw = (string) ($intent['value'] ?? '');
            if ($service->containsForbiddenInstruction($raw)) {
                return [
                    'message' => 'That instruction cannot be saved to memory. Preferences can only store display choices or workflow defaults — never override permissions, tenant scope, or human approvals.',
                    'answer_status' => 'needs_input',
                    'facts' => [],
                    'sources' => [],
                ];
            }

            if (preg_match('/^(?:always\s+)?(?:use\s+)?(stock\s+sale|internal\s+(?:rx\s+)?lab|external\s+purchase|external\s+job\s+work)\s*(?:route)?$/iu', $raw, $m)) {
                $normalized = mb_strtolower((string) preg_replace('/\s+/', ' ', $m[1]));
                [$val, $label] = match (true) {
                    str_contains($normalized, 'stock') => ['stock', 'Stock sale'],
                    str_contains($normalized, 'internal') => ['internal_lab', 'Internal lab'],
                    str_contains($normalized, 'purchase') => ['external_purchase', 'External purchase'],
                    default => ['external_job_work', 'External job work'],
                };
                $service->remember(
                    $principal,
                    AnswerMemoryService::SCOPE_REGISTER_ROUTE,
                    'default',
                    'route',
                    'Default fulfilment route',
                    $val,
                    $label,
                );
                $items = $service->allActive($principal);
                return [
                    'message' => "Saved default fulfilment route: **{$label}**. Future registers in this branch will reuse it automatically (still editable and subject to approval).",
                    'answer_status' => 'verified',
                    'facts' => [$this->fact($items)],
                    'sources' => [],
                ];
            }

            try {
                $key = mb_substr($raw, 0, 80);
                $service->remember(
                    $principal,
                    AnswerMemoryService::SCOPE_CHAT_PREFERENCE,
                    $key,
                    'preference',
                    'Saved preference',
                    $raw,
                    $raw,
                );
            } catch (ValidationException $e) {
                return [
                    'message' => (string) collect($e->errors())->flatten()->first(),
                    'answer_status' => 'needs_input',
                    'facts' => [],
                    'sources' => [],
                ];
            }

            $items = $service->allActive($principal);
            return [
                'message' => "Saved preference for your future chats in this branch: **{$raw}**. It never overrides ERP facts, permissions, or human approval.",
                'answer_status' => 'verified',
                'facts' => [$this->fact($items)],
                'sources' => [],
            ];
        }

        $items = $service->allActive($principal);
        $count = count($items);
        $message = $count === 0
            ? 'No saved answers yet for this company and branch. When you answer workflow questions (customer matches, product types, group, route, warehouse, or preferences), I will save them so you do not have to answer them again.'
            : "You have **{$count} saved " . ($count === 1 ? 'answer' : 'answers') . '** active in this branch. I will reuse them automatically in future chats so you are not asked the same question twice. Click **Forget** beside any item to reset it.';

        return [
            'message' => $message,
            'answer_status' => 'verified',
            'facts' => [$this->fact($items)],
            'sources' => [],
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function fact(array $items): array
    {
        return [
            'tool' => 'answer.memory.v1',
            'as_of' => now()->toDateString(),
            'data' => [
                'total' => count($items),
                'items' => array_map(static fn (array $item): array => [
                    'id' => $item['id'],
                    'scope_type' => $item['scope_type'],
                    'prompt_label' => $item['prompt_label'],
                    'answer_label' => $item['answer_label'],
                    'use_count' => $item['use_count'],
                    'updated_at' => $item['updated_at'],
                ], $items),
            ],
        ];
    }
}

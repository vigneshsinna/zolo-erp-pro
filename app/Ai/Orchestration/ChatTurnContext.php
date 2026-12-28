<?php

declare(strict_types=1);

namespace App\Ai\Orchestration;

use App\Ai\DTOs\AiPrincipal;
use Closure;

/**
 * Immutable typed context for one authenticated AI chat turn.
 */
final readonly class ChatTurnContext
{
    /**
     * @param array<string, mixed> $validated
     * @param list<string> $mediaIds
     * @param list<array<string, mixed>> $normalizedMediaContext
     */
    public function __construct(
        public AiPrincipal $principal,
        public array $validated,
        public string $question,
        public string $threadId,
        public ?string $existingThreadId,
        public array $mediaIds,
        public array $normalizedMediaContext,
        public bool $hasVoiceSource,
        public bool $hasSupplierPhoto,
        public bool $hasChoice,
        public bool $conversationEnabled,
        public ?Closure $onDelta = null,
    ) {}
}

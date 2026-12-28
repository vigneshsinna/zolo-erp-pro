<?php

declare(strict_types=1);

namespace App\Ai\Planning;

/**
 * Single global budget shared across outer plan orchestration and internal steps.
 * Prevents multiplying an outer loop by an inner SDK step loop.
 */
final class AgentBudget
{
    public int $toolCalls = 0;
    public int $providerAttempts = 0;
    public int $tokensUsed = 0;
    private readonly float $deadlineMicrotime;

    public function __construct(
        public readonly int $maxToolCalls = 4,
        public readonly int $maxProviderAttempts = 2,
        public readonly int $maxTokens = 8000,
        int $maxWallSeconds = 20,
    ) {
        $this->deadlineMicrotime = microtime(true) + max(1, $maxWallSeconds);
    }

    public function canRunTool(): bool
    {
        return !$this->isExpired() && $this->toolCalls < $this->maxToolCalls;
    }

    public function consumeTool(): void
    {
        $this->toolCalls++;
    }

    public function canRunProvider(): bool
    {
        return !$this->isExpired()
            && $this->providerAttempts < $this->maxProviderAttempts
            && $this->tokensUsed < $this->maxTokens;
    }

    public function consumeProvider(int $tokens = 0): void
    {
        $this->providerAttempts++;
        $this->tokensUsed += max(0, $tokens);
    }

    public function isExpired(): bool
    {
        return microtime(true) >= $this->deadlineMicrotime;
    }

    /** @return array<string, int|bool> */
    public function snapshot(): array
    {
        return [
            'tool_calls' => $this->toolCalls,
            'max_tool_calls' => $this->maxToolCalls,
            'provider_attempts' => $this->providerAttempts,
            'max_provider_attempts' => $this->maxProviderAttempts,
            'tokens_used' => $this->tokensUsed,
            'max_tokens' => $this->maxTokens,
            'expired' => $this->isExpired(),
        ];
    }
}

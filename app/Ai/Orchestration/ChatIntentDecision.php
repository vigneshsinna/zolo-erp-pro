<?php

declare(strict_types=1);

namespace App\Ai\Orchestration;

/**
 * Pure routing decision emitted by ChatIntentRouter before any handler executes.
 */
final readonly class ChatIntentDecision
{
    /**
     * @param list<string> $allowedOperations
     * @param list<string> $contextRequirements
     * @param array{type: string, tool?: string, input?: array, message?: string}|null $deterministicPlan
     */
    public function __construct(
        public string $route,
        public string $reasonCode,
        public string $risk,
        public array $allowedOperations,
        public array $contextRequirements = [],
        public ?array $deterministicPlan = null,
        public bool $hasActiveTask = false,
        public ?string $fallbackRoute = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Ai\Planning;

/**
 * Immutable specification of a bounded read-only multi-step business plan.
 */
final readonly class AgentPlan
{
    /**
     * @param list<AgentPlanStep> $steps
     */
    public function __construct(
        public string $goal,
        public int $version,
        public string $skillId,
        public string $allowedOperation,
        public array $steps,
        public string $stopCondition,
        public int $maxSteps = 4,
        public int $maxToolCalls = 4,
        public int $maxProviderAttempts = 2,
        public int $maxWallSeconds = 20,
    ) {}
}

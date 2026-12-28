<?php

declare(strict_types=1);

namespace App\Ai\Planning;

/**
 * Immutable step inside a validated read-only agent plan.
 */
final readonly class AgentPlanStep
{
    /**
     * @param array<string, mixed> $input
     * @param list<string> $dependsOn
     */
    public function __construct(
        public string $stepKey,
        public string $toolKey,
        public string $operation = 'read',
        public array $input = [],
        public array $dependsOn = [],
        public string $expectedEvidence = '',
        public string $progressLabel = '',
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\Evidence\VerifiedFact;

/**
 * Result emitted by AiAgentOrchestrator with safe progress events and stop reason.
 */
final readonly class AgentPlanResult
{
    /**
     * @param list<array<string, mixed>> $facts
     * @param list<VerifiedFact> $verifiedFacts
     * @param list<string> $limitations
     * @param list<array{step: string, label: string}> $progressEvents
     * @param list<array<string, mixed>> $trace
     * @param array<string, int|bool> $budget
     */
    public function __construct(
        public string $status,
        public string $stopReason,
        public array $facts,
        public array $verifiedFacts,
        public string $summary,
        public array $limitations,
        public array $progressEvents,
        public array $trace,
        public array $budget,
        public string $answerStatus = 'verified',
    ) {}
}

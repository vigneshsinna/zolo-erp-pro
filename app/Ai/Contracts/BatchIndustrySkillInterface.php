<?php

declare(strict_types=1);

namespace App\Ai\Contracts;

use App\Ai\DTOs\AiPrincipal;
use App\Models\AiMediaProcessingTask;

/**
 * Shared contract for industry-specific guided batch intake skills.
 * Keeps shared orchestration, resolution, clarification, and approval governance industry-neutral.
 */
interface BatchIndustrySkillInterface
{
    /** Return the next unresolved source reading, or null when matching may proceed. */
    public function sourceQuestion(AiMediaProcessingTask $task, array $state, array $orders, array $links): ?array;

    /**
     * Inspect pending rows against authoritative ERP data and return the next actionable question plus per-row checks.
     *
     * @param array<string, mixed> $state
     * @param array<int, array<string, mixed>> $orders
     * @param array<string, string> $links
     * @return array{question: ?array<string, mixed>, checks: array<string, array<string, mixed>>}
     */
    public function inspect(AiPrincipal $actor, AiMediaProcessingTask $task, array &$state, array $orders, array $links, ?array $eligibleMasters = null): array;

    /**
     * Validate and apply a single structured answer to the batch state.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $question
     */
    public function answer(array &$state, array $question, string $answer): void;

    public function answerWithActor(array &$state, array $question, string $answer, ?AiPrincipal $actor, ?AiMediaProcessingTask $task): void;

    /**
     * Action capability keys that this skill may route eligible rows to.
     *
     * @return list<string>
     */
    public function supportedActions(): array;
}

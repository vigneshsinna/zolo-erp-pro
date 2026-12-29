<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\DTOs\AiPrincipal;
use App\Models\AiMediaProcessingTask;

/** Revalidate a scoped batch source against current ERP observations without dispatch. */
interface BatchSourceCheck
{
    public function project(array $definition, array &$state, array &$checks, array $transactions): array;

    public function assertCurrent(AiPrincipal $actor, AiMediaProcessingTask $task, object $proposal, array $definition): void;
}

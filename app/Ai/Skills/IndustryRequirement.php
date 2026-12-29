<?php

declare(strict_types=1);

namespace App\Ai\Skills;

/** A read-only check on server observations. Return null when evidence is insufficient. */
interface IndustryRequirement
{
    public function evidence(array $observations, array $verifiedFacts): ?array;
}

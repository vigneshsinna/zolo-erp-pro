<?php

declare(strict_types=1);

namespace App\Ai\Skills;

/** A reviewed industry register can switch its own route without exposing a generic tool. */
interface RegisterRecoveryCondition extends RecoveryCondition
{
    public function supports(string $action, string $route, array $industry): bool;
}

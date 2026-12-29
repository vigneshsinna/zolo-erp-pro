<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Services\Platform\CompanyContext;

/** Read-only compatibility check. A null result removes a route, never grants an operation. */
interface RecoveryCondition
{
    public function inspect(CompanyContext $context, array $industry, array $snapshot): ?array;
}

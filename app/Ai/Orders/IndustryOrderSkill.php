<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Ai\DTOs\AiPrincipal;
use App\Services\Platform\CompanyContext;

interface IndustryOrderSkill
{
    public function instructions(): string;

    /** Return ERP-priced invoice lines in base units and availability evidence. */
    public function resolve(array $lines, CompanyContext $context, AiPrincipal $actor, int $customer, int $warehouse, string $date): array;
}

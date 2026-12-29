<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Services\Platform\CompanyContext;

final class RxLabRoute implements RegisterRecoveryCondition
{
    public function supports(string $action, string $route, array $industry): bool
    {
        return $action === \App\Ai\Adapters\OpticalLabAdapter::KEY && $industry['has_lab_capability']
            && in_array($route, \App\Services\Optical\OpticalRxJobService::ROUTES, true);
    }

    public function inspect(CompanyContext $context, array $industry, array $snapshot): ?array
    {
        if (!$industry['has_lab_capability']) return null;
        return ['fields' => [
            ['path' => 'eyes', 'type' => 'list', 'label' => 'Prescription per eye', 'required' => true],
            ['path' => 'finish', 'type' => 'string', 'label' => 'Finish', 'required' => true],
            ['path' => 'eyes.*.qty', 'type' => 'integer', 'label' => 'Individual lens count', 'required' => true],
        ]];
    }
}

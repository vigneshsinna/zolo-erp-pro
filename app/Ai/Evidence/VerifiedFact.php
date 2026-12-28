<?php

declare(strict_types=1);

namespace App\Ai\Evidence;

/**
 * Immutable typed fact derived solely from an authoritative ERP tool payload.
 * Never populated from free-form model prose.
 */
final readonly class VerifiedFact
{
    /**
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $factId,
        public string $metric,
        public string $entityType,
        public int|string|null $entityId,
        public ?string $entityName,
        public string $currencyOrUnit,
        public ?string $period,
        public string $sourceTool,
        public array $scope,
        public string $reconciliationState,
        public ?string $exactValue,
        public array $metadata = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'fact_id' => $this->factId,
            'metric' => $this->metric,
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'entity_name' => $this->entityName,
            'currency_or_unit' => $this->currencyOrUnit,
            'period' => $this->period,
            'source_tool' => $this->sourceTool,
            'scope' => $this->scope,
            'reconciliation_state' => $this->reconciliationState,
            'exact_value' => $this->exactValue,
            'metadata' => $this->metadata,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Ai\Skills;

/**
 * Immutable server-selected runtime skill result applied to a single step/turn.
 */
final readonly class RuntimeSkillSelection
{
    /**
     * @param list<string> $allowedOperations
     * @param list<string> $authorizedToolKeys
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $skillId,
        public int $skillVersion,
        public string $owner,
        public string $reasonCode,
        public array $allowedOperations,
        public array $authorizedToolKeys,
        public string $instructions,
        public ?string $clarificationMessage = null,
        public bool $isClarification = false,
        public bool $isDegraded = false,
        public array $metadata = [],
    ) {}

    /** @return array<string, mixed> */
    public function toAuditMetadata(): array
    {
        return [
            'id' => $this->skillId,
            'version' => $this->skillVersion,
            'owner' => $this->owner,
            'reason_code' => $this->reasonCode,
            'capability_keys' => $this->authorizedToolKeys,
            ...array_intersect_key($this->metadata, ['knowledge' => true]),
            'is_degraded' => $this->isDegraded,
            'is_clarification' => $this->isClarification,
        ];
    }
}

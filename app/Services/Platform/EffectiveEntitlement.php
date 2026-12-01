<?php

namespace App\Services\Platform;

/**
 * Immutable resolved effective entitlement snapshot for (userId, companyId, branchId).
 * Strictly enforces monotonic narrowing: Subscriber -> Vertical -> Company -> Branch -> User.
 */
final readonly class EffectiveEntitlement
{
    /**
     * @param  array<string, array{enabled:bool, reason:?string}>  $capabilityStates
     * @param  list<int>|null  $allowedWarehouseIds
     */
    public function __construct(
        public int $companyId,
        public int $branchId,
        public int $userId,
        public string $verticalKey,
        public ?string $verticalSubtype,
        public int $effectiveRoleId,
        public string $seatType,
        public string $branchAccessMode,
        public string $aiAccessMode,
        public array $capabilityStates,
        public ?array $allowedWarehouseIds,
        public int $entitlementVersion,
    ) {
    }

    public function allows(string $capabilityKey): bool
    {
        return (bool) ($this->capabilityStates[$capabilityKey]['enabled'] ?? false);
    }

    public function isReadOnlyBranch(): bool
    {
        return $this->branchAccessMode === 'read_only';
    }
}

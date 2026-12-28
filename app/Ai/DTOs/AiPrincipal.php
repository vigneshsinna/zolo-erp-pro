<?php

declare(strict_types=1);

namespace App\Ai\DTOs;

/**
 * Immutable server-constructed representation of an authenticated human actor
 * operating within a strict multi-tenant company, branch, and financial year boundary.
 */
final readonly class AiPrincipal
{
    /**
     * @param int $actorId Authenticated user ID (App\Models\User)
     * @param int $companyId Authoritative company tenant ID (App\Models\Company)
     * @param int $branchId Authoritative branch ID (App\Models\Branch)
     * @param int $financialYearId Active fiscal year ID (App\Models\Accounting\FiscalYear)
     * @param array<string> $permittedToolNames Allowlist of tool keys authorized for this principal
     * @param string $requestId Unique correlation UUID for the request
     * @param string|null $effectiveRole The resolved role within the company (e.g. 'admin', 'accountant')
     * @param int|null $tenantBoundaryId Optional explicit tenant isolation boundary ID
     * @param bool $isActive Whether the actor's user account and company membership are active
     */
    public function __construct(
        public int $actorId,
        public int $companyId,
        public int $branchId,
        public int $financialYearId,
        public array $permittedToolNames = [],
        public string $requestId = '',
        public ?string $effectiveRole = null,
        public ?int $tenantBoundaryId = null,
        public bool $isActive = true,
        public ?string $threadId = null,
        public ?AiTurnScope $turnScope = null,
    ) {}

    /**
     * Check if a specific tool key is authorized on this principal.
     */
    public function hasTool(string $toolKey): bool
    {
        return in_array($toolKey, $this->permittedToolNames, true);
    }

    /**
     * Return a copy with a monotonically narrowed turn operation scope.
     */
    public function withTurnScope(AiTurnScope $scope): self
    {
        $effectiveScope = $this->turnScope !== null ? $this->turnScope->intersect($scope) : $scope;

        return new self(
            actorId: $this->actorId,
            companyId: $this->companyId,
            branchId: $this->branchId,
            financialYearId: $this->financialYearId,
            permittedToolNames: $this->permittedToolNames,
            requestId: $this->requestId,
            effectiveRole: $this->effectiveRole,
            tenantBoundaryId: $this->tenantBoundaryId,
            isActive: $this->isActive,
            threadId: $this->threadId,
            turnScope: $effectiveScope,
        );
    }

    /**
     * Check if the principal's turn scope allows the requested operation.
     */
    public function allowsOperation(string $operation): bool
    {
        $op = strtolower(trim($operation));
        if (in_array($op, AiTurnScope::FORBIDDEN_OPERATIONS, true)) {
            return false;
        }
        if ($this->turnScope !== null) {
            return $this->turnScope->allowsOperation($op);
        }

        return in_array($op, AiTurnScope::VALID_OPERATIONS, true);
    }

    public function isReadOnlyTurn(): bool
    {
        return $this->turnScope?->readOnly ?? false;
    }
}


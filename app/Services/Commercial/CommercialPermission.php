<?php

namespace App\Services\Commercial;

use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class CommercialPermission
{
    public function assert(string $permission, CompanyContext $context, int $actor): void
    {
        if (!$this->allows($permission, $context, $actor)) throw new AuthorizationException('Permission required: '.$permission);
    }

    public function allows(string $permission, CompanyContext $context, int $actor): bool
    {
        return in_array($permission, $this->allowed([$permission], $context, $actor), true);
    }

    /** Evaluate a navigation group with one fresh actor/context check and one permission query. */
    public function allowed(array $permissions, CompanyContext $context, int $actor): array
    {
        $resolver = app(CompanyContextResolver::class);
        $resolver->forActor($context, $actor);
        if ($resolver->canManageFinancialYears($actor, $context->companyId)) {
            return $permissions;
        }
        $role = app(\App\Services\Platform\EffectiveEntitlementService::class)->effectiveRoleId($actor, $context->companyId, $context->branchId);
        return DB::table('permissions')->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->where('roles.is_active', true)->where('roles.id', $role)->whereIn('permissions.name', $permissions)
            ->pluck('permissions.name')->all();
    }
}

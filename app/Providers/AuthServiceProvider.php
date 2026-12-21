<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        'App\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        // Super-admin & role-based permission resolution for zoloERP Pro
        Gate::before(function ($user, $ability) {
            $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
            $roleId = $context instanceof \App\Services\Platform\CompanyContext
                ? app(\App\Services\Platform\EffectiveEntitlementService::class)
                    ->effectiveRoleId((int) $user->id, $context->companyId, $context->branchId)
                : (int) $user->role_id;

            if ($roleId == 1) {
                return true;
            }

            if ($roleId) {
                try {
                    $role = \Spatie\Permission\Models\Role::findById($roleId);
                    if ($role && $role->hasPermissionTo($ability)) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    return null;
                }
            }
        });
    }
}

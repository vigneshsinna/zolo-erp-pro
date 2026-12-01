<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PermissionMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, $permission)
    {
        $user = Auth::user();

        if (!$user) {
           return redirect('/')->with('not_permitted', __('db.Sorry! You are not allowed to access this module'));
        }

        $context = $request->attributes->get(\App\Services\Platform\CompanyContext::class);
        $roleId = $context instanceof \App\Services\Platform\CompanyContext
            ? app(\App\Services\Platform\EffectiveEntitlementService::class)->effectiveRoleId((int) $user->id, $context->companyId, $context->branchId)
            : (int) $user->role_id;

        if ($roleId === 1) {
            return $next($request);
        }

        $role_has_permissions_list = Cache::remember(
            'role_has_permissions_list' . $roleId,
            60 * 60 * 24 * 365,
            function () use ($roleId) {
                return DB::table('permissions')
                    ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                    ->where('role_id', $roleId)
                    ->select('permissions.name')
                    ->get();
            }
        );

        $permissions = $role_has_permissions_list->pluck('name')->toArray();

        if (!in_array($permission, $permissions)) {
            return redirect('/')->with('not_permitted', __('db.Sorry! You are not allowed to access this module'));
        }

        return $next($request);
    }
}

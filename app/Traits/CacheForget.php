<?php
namespace App\Traits;

trait CacheForget {

	public function cacheForget($forget) 
    {
        cache()->forget($forget);
        if ($forget === 'category_list') {
            cache()->put('categories_cache_version', (int) round(microtime(true) * 1000), 86400 * 30);
        } elseif (in_array($forget, ['role_has_permissions', 'role_has_permissions_list', 'permissions', 'roles', 'user_role'], true)) {
            cache()->put('rbac_cache_version', (int) round(microtime(true) * 1000), 86400 * 30);
        } elseif ($forget === 'currency') {
            cache()->put('currency_cache_version', (int) round(microtime(true) * 1000), 86400 * 30);
        }
    }
}
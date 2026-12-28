<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RegisterPlan
{
    // The MySQL semijoin plan multiplies repeated warehouse scopes on large registers.
    // Keep all SQL predicates intact and restore the connection before returning.
    public function handle(Request $request, Closure $next)
    {
        $ctx = $request->attributes->get(CompanyContext::class);
        if (!$ctx || DB::getDriverName() !== 'mysql' || !Schema::hasTable('lens_desk_settings')
            || !Access::table('settings', $ctx)->where('enabled', true)->exists()
            || !IndustryProfileService::isOptical($ctx)) {
            return $next($request);
        }
        if ($request->routeIs('dues.index')) {
            $request->attributes->set(SalesDues::class, $ctx);
        }
        $pdo = DB::connection()->getReadPdo();
        $settings = $pdo->query('SELECT @@SESSION.optimizer_switch')->fetchColumn();
        if (!str_contains($settings, 'semijoin=on')) {
            return $next($request);
        }
        $pdo->exec("SET SESSION optimizer_switch='semijoin=off'");
        try {
            return $next($request);
        } finally {
            $pdo->exec("SET SESSION optimizer_switch='semijoin=on'");
        }
    }
}

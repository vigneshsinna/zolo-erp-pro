<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Services\Commercial\CommercialPermission;
use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Access
{
    public static function table(string $name, CompanyContext $ctx): Builder
    {
        return DB::table('lens_desk_'.$name)->where('company_id', $ctx->companyId);
    }

    public static function context(Request $request, string $permission = 'sales-index', bool $receiving = false): CompanyContext
    {
        $ctx = $request->attributes->get(CompanyContext::class) ?? app(CompanyContextResolver::class)->forActor();
        abort_unless($ctx && IndustryProfileService::isOptical($ctx) && Schema::hasTable('lens_desk_settings'), 403);
        $settings = self::table('settings', $ctx)->first();
        abort_unless($settings?->enabled && (!$receiving || $settings->receiving), 403);
        foreach (array_unique(['sales-index', $permission]) as $action) {
            app(CommercialPermission::class)->assert($action, $ctx, (int) $request->user()->id);
        }
        return $ctx;
    }
}

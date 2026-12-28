<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class Settings
{
    private function admin(Request $request): CompanyContext
    {
        $ctx = $request->attributes->get(CompanyContext::class);
        $resolver = app(CompanyContextResolver::class);
        $actor = (int) $request->user()->id;
        abort_unless($ctx && IndustryProfileService::isOptical($ctx)
            && $resolver->canManageFinancialYears($actor, $ctx->companyId, $ctx->branchId), 403);
        return $resolver->forActor($ctx, $actor);
    }

    public function edit(Request $request): View
    {
        $ctx = $this->admin($request);
        return view('lensdesk::settings', [
            'enabled' => (bool) Access::table('settings',$ctx)->value('enabled'),
            'scope' => $this->scope($ctx, (int) $request->user()->id),
        ]);
    }

    private function scope(CompanyContext $ctx, int $actor): string
    {
        return hash_hmac('sha256', implode(':',[$ctx->companyId,$ctx->branchId,$actor]), config('app.key'));
    }

    public function update(Request $request): RedirectResponse
    {
        $ctx = $this->admin($request);
        $actor = (int) $request->user()->id;
        abort_unless(hash_equals($this->scope($ctx,$actor), $request->string('scope')->toString()),409,
            'Company context changed. Refresh settings.');
        $enabled = $request->validate(['enabled'=>'required|in:1,0'])['enabled'] == 1;
        DB::table('lens_desk_settings')->upsert([[
            'company_id'=>$ctx->companyId,'enabled'=>$enabled,'receiving'=>false,
            'updated_by'=>$actor,'created_at'=>now(),'updated_at'=>now(),
        ]], ['company_id'], ['enabled','updated_by','updated_at', ...($enabled ? [] : ['receiving'])]);
        return redirect()->route('lensdesk.settings')->with('lens_result','LensDesk settings saved.');
    }
}

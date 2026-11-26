<?php

namespace App\Http\Controllers\Warranty;

use App\Http\Controllers\Controller;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Warranty\WarrantySettingsService;
use Illuminate\Http\Request;

class WarrantySettingsController extends Controller
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
    ) {
    }

    private function authorizeAdmin(Request $request): CompanyContext
    {
        $context = $request->attributes->get(CompanyContext::class)
            ?? app(CompanyContextResolver::class)->forActor();
        abort_unless(
            app(CompanyContextResolver::class)->canManageFinancialYears($request->user()->id, $context->companyId),
            403,
            'Company administrator required.'
        );

        return $context;
    }

    public function edit(Request $request)
    {
        $context = $this->authorizeAdmin($request);
        $config = $this->settings->forCompany($context);

        return view('backend.warranty.settings', [
            'config' => $config,
            'categoryPolicies' => WarrantySettingsService::CATEGORY_POLICIES,
            'presetTemplates' => WarrantySettingsService::presetSpecTemplates(),
        ]);
    }

    public function update(Request $request)
    {
        $context = $this->authorizeAdmin($request);

        $validated = $request->validate([
            'serial_prefix' => 'required|string|max:24',
            'serial_next_number' => 'required|integer|min:1|max:99999999',
            'serial_padding' => 'required|integer|min:0|max:10',
            'default_warranty_months' => 'required|integer|min:1|max:600',
            'default_category_policy' => 'required|in:opt_in,all_unless_excluded',
            'card_terms_text' => 'nullable|string|max:4000',
        ]);

        $this->settings->saveForCompany($context, $validated + [
            'warranty_enabled' => $request->boolean('warranty_enabled'),
            'auto_create_on_sale' => $request->boolean('auto_create_on_sale'),
            'require_end_user_on_warranty_sale' => $request->boolean('require_end_user_on_warranty_sale'),
            'allow_public_verification' => $request->boolean('allow_public_verification'),
            'custom_spec_schema_json' => $request->input('custom_spec_fields', []),
        ]);

        return redirect()->route('warranty.settings')
            ->with('message', 'Warranty module settings saved.');
    }
}

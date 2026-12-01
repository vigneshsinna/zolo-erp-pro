<?php

namespace App\Http\Controllers\Fulfillment;

use App\Http\Controllers\Controller;
use App\Services\Fulfillment\LabNumberService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Warranty\WarrantySettingsService;
use Illuminate\Http\Request;

/**
 * Separate company-scoped settings controller for Lab/Job Receipt numbering
 * and Courier Shipping Labels, independent from the Warranty module.
 */
class FulfillmentSettingsController extends Controller
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
        private readonly LabNumberService $labNumbers,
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

    public function editLabReceipt(Request $request)
    {
        $context = $this->authorizeAdmin($request);
        $config = $this->settings->forCompany($context);

        return view('backend.fulfillment.lab_settings', [
            'config' => $config,
            'labPositions' => LabNumberService::POSITIONS,
            'labResetModes' => LabNumberService::RESET_MODES,
            'nextLabPreview' => $this->labNumbers->formatNumber(
                max(1, (int) ($config->lab_no_next ?? 1)),
                (string) ($config->lab_no_prefix ?? ''),
                max(0, (int) ($config->lab_no_padding ?? 0))
            ),
        ]);
    }

    public function updateLabReceipt(Request $request)
    {
        $context = $this->authorizeAdmin($request);

        $validated = $request->validate([
            'lab_no_label' => 'nullable|string|max:40',
            'lab_no_prefix' => 'nullable|string|max:30',
            'lab_no_next' => 'required|integer|min:1|max:99999999',
            'lab_no_padding' => 'required|integer|min:0|max:8',
            'lab_no_reset_mode' => 'required|in:continuous,daily,monthly,cyclic',
            'lab_no_max' => 'nullable|integer|min:1|max:9999999',
            'lab_no_position' => 'required|in:top-right,header-date,bottom-right,bottom-left',
            'lab_no_font_size' => 'required|integer|min:11|max:36',
            'lab_no_color' => ['required', 'regex:/^#[0-9A-Fa-f]{3,6}$/'],
        ]);

        $this->settings->saveForCompany($context, $validated + [
            'lab_no_enabled' => $request->boolean('lab_no_enabled'),
            'lab_no_auto_on_create' => $request->boolean('lab_no_auto_on_create'),
            'lab_no_print_on_create' => $request->boolean('lab_no_print_on_create'),
            'lab_no_auto_on_print' => $request->boolean('lab_no_auto_on_print'),
        ]);

        return redirect()->route('fulfillment.lab-settings')
            ->with('message', 'Lab / Job Receipt settings saved.');
    }

    public function editShippingLabels(Request $request)
    {
        $context = $this->authorizeAdmin($request);
        $config = $this->settings->forCompany($context);

        return view('backend.fulfillment.shipping_settings', [
            'config' => $config,
            'shippingFormats' => WarrantySettingsService::SHIPPING_FORMATS,
        ]);
    }

    public function updateShippingLabels(Request $request)
    {
        $context = $this->authorizeAdmin($request);

        $validated = $request->validate([
            'default_shipping_format' => 'required|in:' . implode(',', array_keys(WarrantySettingsService::SHIPPING_FORMATS)),
        ]);

        $this->settings->saveForCompany($context, $validated + [
            'shipping_labels_enabled' => $request->boolean('shipping_labels_enabled'),
            'bulk_print_enabled' => $request->boolean('bulk_print_enabled'),
            'shipping_logistics_hubs_json' => $request->input('shipping_hubs', []),
        ]);

        return redirect()->route('fulfillment.shipping-settings')
            ->with('message', 'Shipping Label & courier hub settings saved.');
    }
}

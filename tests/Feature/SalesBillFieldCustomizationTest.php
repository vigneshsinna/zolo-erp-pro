<?php

namespace Tests\Feature;

use App\Services\Platform\CompanyContext;
use Tests\Support\CommercialTestCase;

class SalesBillFieldCustomizationTest extends CommercialTestCase
{
    public function test_draft_tabs_partial_omits_static_drafts_title_badge(): void
    {
        $html = view('backend.partials.document-draft-tabs', [
            'draftLabel' => 'sales',
            'draftKey' => 'F2',
        ])->render();

        $this->assertStringContainsString('id="document-tabs"', $html);
        $this->assertStringContainsString('id="document-tab-list"', $html);
        $this->assertStringContainsString('id="document-tab-add"', $html);
        $this->assertStringNotContainsString('document-tabs-lead', $html);
        $this->assertStringNotContainsString('document-tabs-title', $html);
        $this->assertStringNotContainsString('>DRAFTS<', $html);
    }

    public function test_command_center_nav_renders_field_customizer_trigger_only_when_enabled(): void
    {
        $context = $this->context();
        $user = \App\Models\User::find($context->actorId ?? 1) ?: \App\Models\User::first();
        if ($user) {
            $this->actingAs($user);
        }
        request()->attributes->set(CompanyContext::class, $context);

        $salesHtml = view('backend.partials.command-center-nav', [
            'kind' => 'sale',
            'context' => $context,
            'showFieldCustomizer' => true,
            'withDrafts' => false,
        ])->render();

        $this->assertStringContainsString('id="btn-toggle-bill-fields"', $salesHtml);
        $this->assertStringContainsString('Bill Fields', $salesHtml);

        $purchaseHtml = view('backend.partials.command-center-nav', [
            'kind' => 'purchase',
            'context' => $context,
            'withDrafts' => false,
        ])->render();

        $this->assertStringNotContainsString('id="btn-toggle-bill-fields"', $purchaseHtml);
    }

    public function test_sales_entry_blade_exposes_inline_warranty_fields_field_customizer_and_removes_transport_links(): void
    {
        $blade = file_get_contents(resource_path('views/backend/sale/index.blade.php'));

        $this->assertStringContainsString('id="btn-navbar-bill-fields"', $blade);
        $this->assertStringContainsString('id="bill-fields-toggle-card"', $blade);
        $this->assertStringContainsString('id="bill-fields-checkbox-grid"', $blade);
        $this->assertStringContainsString('data-bill-field="reference_no"', $blade);
        $this->assertStringContainsString('data-bill-field="lot_number"', $blade);
        $this->assertStringContainsString('data-bill-field="customer_id"', $blade);
        $this->assertStringContainsString('data-bill-field="tax_or_pos"', $blade);
        $this->assertStringContainsString('data-bill-field="warehouse_id"', $blade);
        $this->assertStringContainsString('data-bill-field="biller_id"', $blade);
        $this->assertStringContainsString('data-bill-field="end_user_name"', $blade);
        $this->assertStringContainsString('data-bill-field="end_user_phone"', $blade);
        $this->assertStringContainsString('data-bill-field="end_user_email"', $blade);
        $this->assertStringContainsString('data-bill-field="end_user_address"', $blade);
        $this->assertStringContainsString('data-bill-field="customer_order_no"', $blade);
        $this->assertStringContainsString('id="inline-end-user-name"', $blade);
        $this->assertStringContainsString('id="inline-end-user-phone"', $blade);
        $this->assertStringContainsString('id="inline-end-user-address"', $blade);
        $this->assertStringContainsString('id="inline-customer-order-no"', $blade);

        $this->assertStringNotContainsString('id="btn-quick-logistics"', $blade);
        $this->assertStringNotContainsString('id="btn-quick-optical"', $blade);
        $this->assertStringNotContainsString('id="btn-bottom-charges"', $blade);
        $this->assertStringNotContainsString('id="remarks-summary-preview"', $blade);
        $this->assertStringNotContainsString('id="pane-optical"', $blade);
        $this->assertStringNotContainsString('+ Transport &amp; Remarks', $blade);
    }

    public function test_sales_scripts_and_workspace_js_pass_node_syntax_check(): void
    {
        foreach ([
            public_path('js/command-center-form.js'),
            public_path('js/document-workspace.js'),
            public_path('js/document-drafts.js'),
        ] as $jsFile) {
            $output = [];
            $code = 0;
            exec('node --check ' . escapeshellarg($jsFile) . ' 2>&1', $output, $code);
            $this->assertSame(0, $code, basename($jsFile) . " JS syntax check failed:\n" . implode("\n", $output));
        }
    }
}

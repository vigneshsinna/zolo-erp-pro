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

        foreach (['sale', 'purchase'] as $kind) {
            $enabledHtml = view('backend.partials.command-center-nav', [
                'kind' => $kind,
                'context' => $context,
                'showFieldCustomizer' => true,
                'withDrafts' => false,
            ])->render();

            $this->assertStringContainsString('id="btn-toggle-bill-fields"', $enabledHtml);
            $this->assertStringContainsString('Bill Fields', $enabledHtml);
        }

        $disabledHtml = view('backend.partials.command-center-nav', [
            'kind' => 'purchase',
            'context' => $context,
            'showFieldCustomizer' => false,
            'withDrafts' => false,
        ])->render();

        $this->assertStringNotContainsString('id="btn-toggle-bill-fields"', $disabledHtml);
    }

    public function test_shared_toggle_card_partial_renders_across_all_operation_scopes(): void
    {
        foreach (['sale', 'purchase', 'return_sale', 'return_purchase', 'delivery_challan', 'grn'] as $scope) {
            $html = view('backend.partials.bill-fields-toggle-card', [
                'scope' => $scope,
                'companyId' => 6,
            ])->render();

            $this->assertStringContainsString('data-bill-fields-card="' . $scope . '"', $html);
            $this->assertStringContainsString('data-company-id="6"', $html);
            $this->assertStringContainsString('data-bill-fields-grid', $html);
        }
    }

    public function test_sales_entry_blade_exposes_inline_warranty_fields_field_customizer_and_removes_transport_links(): void
    {
        $blade = file_get_contents(resource_path('views/backend/sale/index.blade.php'));

        $this->assertStringContainsString("include('backend.partials.bill-fields-toggle-card'", $blade);
        $this->assertStringContainsString('data-bill-fields-container="sale"', $blade);
        $this->assertStringContainsString('id="btn-navbar-bill-fields"', $blade);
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

        // Barcode search input must sit inline inside .items-header-left next to ITEMS title (reclaiming a full row)
        $this->assertStringContainsString('<div class="items-header-left">', $blade);
        $this->assertStringContainsString('<div class="table-search-strip table-search-inline" id="table-search-row">', $blade);
        $this->assertStringNotContainsString('Scan barcode or type above to add item to voucher', $blade);
    }

    public function test_css_enforces_intelligent_header_reflow_and_left_aligned_action_menu(): void
    {
        $commCss = file_get_contents(public_path('css/commercial-workspace.css'));
        $entryCss = file_get_contents(public_path('css/document-entry-layout.css'));

        $this->assertStringContainsString('flex-direction: row !important;', $commCss);
        $this->assertStringContainsString("display: contents !important;", $commCss);
        $this->assertStringContainsString('justify-content: flex-start !important;', $commCss);
        $this->assertStringContainsString('overflow-x: hidden !important;', $commCss);
        $this->assertStringContainsString('.entry-fields-card.has-field-customization > .row', $entryCss);
    }

    public function test_purchase_returns_dc_and_grn_views_enable_field_customizer_and_main_layout_loads_global_script(): void
    {
        $purchase = file_get_contents(resource_path('views/backend/purchase/index.blade.php'));
        $this->assertStringContainsString('data-bill-fields-container="purchase"', $purchase);
        $this->assertStringContainsString("include('backend.partials.bill-fields-toggle-card'", $purchase);
        $this->assertStringContainsString('id="btn-navbar-bill-fields"', $purchase);
        $this->assertStringContainsString('data-bill-field="supplier_invoice_no"', $purchase);
        $this->assertStringContainsString('data-bill-field="supplier_id"', $purchase);
        $this->assertStringNotContainsString('id="btn-quick-logistics"', $purchase);

        $returns = file_get_contents(resource_path('views/backend/commercial/returns-workspace.blade.php'));
        $this->assertStringContainsString('data-bill-fields-container="return_{{ $kind }}"', $returns);
        $this->assertStringContainsString('data-bill-field="source_bill"', $returns);
        $this->assertStringContainsString('data-bill-field="reason"', $returns);

        $dc = file_get_contents(resource_path('views/backend/delivery_challan/index.blade.php'));
        $this->assertStringContainsString('data-bill-fields-trigger="delivery_challan"', $dc);
        $this->assertStringContainsString('data-bill-fields-container="delivery_challan"', $dc);
        $this->assertStringContainsString('data-bill-field="purpose"', $dc);

        $grn = file_get_contents(resource_path('views/backend/goods_received_note/index.blade.php'));
        $this->assertStringContainsString('data-bill-fields-trigger="grn"', $grn);
        $this->assertStringContainsString('data-bill-fields-container="grn"', $grn);
        $this->assertStringContainsString('data-bill-field="grn_no"', $grn);

        $mainLayout = file_get_contents(resource_path('views/backend/layout/main.blade.php'));
        $this->assertStringContainsString('bill-fields-customizer.js', $mainLayout);
    }

    public function test_all_global_and_document_scripts_pass_node_syntax_check(): void
    {
        foreach ([
            public_path('js/table-exports.js'),
            public_path('js/bill-fields-customizer.js'),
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

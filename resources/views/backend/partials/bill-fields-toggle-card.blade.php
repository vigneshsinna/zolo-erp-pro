@php
    $customizerCompanyId = $companyId
        ?? optional(request()->attributes->get(\App\Services\Platform\CompanyContext::class))->companyId
        ?? optional($activeCompany ?? null)->id
        ?? (session('company_id') ?: 0);
@endphp
<div class="desk-filter-card bill-fields-toggle-card d-print-none"
     @if(!empty($id)) id="{{ $id }}" @endif
     data-bill-fields-card="{{ $scope }}"
     data-company-id="{{ $customizerCompanyId }}"
     hidden>
    <div class="bill-fields-card-head">
        <div class="bill-fields-card-title-group">
            <span class="z-icon-tile z-tone-primary bill-fields-icon-tile"><i class="dripicons-toggles" aria-hidden="true"></i></span>
            <div>
                <div class="bill-fields-card-title">{{ $title ?? 'Customize Header Fields' }}</div>
                <div class="bill-fields-card-sub">Only selected fields remain visible in this document view. Unselected fields stay hidden across sessions.</div>
            </div>
        </div>
        <div class="bill-fields-card-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bill-fields-action="all">Select All</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bill-fields-action="reset">Reset Default</button>
            <button type="button" class="btn btn-sm btn-primary" data-bill-fields-action="close">Done</button>
        </div>
    </div>
    <div class="bill-fields-groups" data-bill-fields-grid></div>
</div>

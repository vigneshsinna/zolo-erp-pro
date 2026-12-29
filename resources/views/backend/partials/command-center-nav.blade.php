@php
    $salesCenter = $kind === 'sale';
    $centerRoute = $salesCenter ? 'sales.index' : 'purchases.index';
    $centerContext = (isset($context) && $context instanceof \App\Services\Platform\CompanyContext) ? $context : request()->attributes->get(\App\Services\Platform\CompanyContext::class);
    $centerPermission = app(\App\Services\Commercial\CommercialPermission::class);
    $centerCan = fn ($permission) => $centerContext && $centerPermission->allows($permission, $centerContext, Auth::id());
    $centerCurrent = $current ?? null; // 'returns' when included by the returns register
    $centerOrders = !$centerCurrent && (request('view') === 'orders' || request('orders') == 1);
    // Returns is a tab of this same workspace (backend/commercial/returns-workspace).
    $centerReturns = $centerCurrent === 'returns' || request('returns') == 1;
@endphp
@once
    @push('css')
        <link rel="stylesheet" href="{{ asset('css/command-center.css') }}">
    @endpush
@endonce
<nav class="command-center-nav" aria-label="{{ $salesCenter ? 'Sales' : 'Purchase' }} Command Center">
    @if($centerCan($salesCenter ? 'sales-index' : 'purchases-index'))
        <a href="{{ route($centerRoute) }}" @if(!$centerOrders && !$centerCurrent && !$centerReturns) aria-current="page" @endif data-nav-tab="bills">Bills</a>
        <a href="{{ route($centerRoute, ['orders' => 1]) }}" data-order-register data-nav-tab="orders" @if($centerOrders && !$centerReturns) aria-current="page" @endif>{{ $salesCenter ? 'Sales Orders' : 'Purchase Orders' }}</a>
    @endif
    @if($centerCan($salesCenter ? 'returns-index' : 'purchase-return-index'))
        <a href="{{ route($centerRoute, ['returns' => 1]) }}" data-return-register data-nav-tab="returns" @if($centerReturns) aria-current="page" @endif>Returns</a>
    @endif
    @if($salesCenter && $centerCan('quotes-index'))
        <a href="{{ route('quotations.index') }}">Quotations</a>
    @elseif(!$salesCenter && $centerCan('suppliers-index'))
        <a href="{{ route('supplier.index') }}">Suppliers</a>
    @endif
    @if(!empty($showFieldCustomizer))
        <button type="button" class="cc-fields-toggle-btn u-ml-auto" id="btn-toggle-bill-fields" aria-expanded="false" aria-controls="bill-fields-toggle-card" title="Choose which fields stay visible above the product table">
            <i class="dripicons-toggles" aria-hidden="true"></i>
            <span>Bill Fields</span>
            <span class="badge badge-light cc-fields-count-badge" id="bill-fields-visible-count"></span>
            <i class="dripicons-chevron-down cc-fields-caret" aria-hidden="true"></i>
        </button>
    @endif
    @if($salesCenter && ($showFieldCustomizer ?? true))
        <button type="button" class="btn btn-sm btn-secondary" id="z-bill-details" aria-expanded="true" aria-controls="z-bill-fields">Less detail</button>
        <button type="button" class="btn btn-sm btn-secondary" id="z-bill-summary" aria-haspopup="dialog">Summary</button>
    @endif
</nav>
@if($withDrafts ?? true)
@include('backend.partials.document-draft-tabs', ['draftLabel' => $salesCenter ? 'sales' : 'purchase', 'draftKey' => $salesCenter ? 'F2' : 'F12'])
@endif

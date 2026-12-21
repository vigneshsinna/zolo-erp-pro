@php
    // Layout: documents/ZOLOERP_SIDEBAR_INFORMATION_ARCHITECTURE_PLAN.md — business domains, capability/permission gated.
    $nav = $sharedNav ?? new \App\Services\Platform\NavigationAccess($role_has_permissions_list ?? null);
    $role = $role ?? (\Spatie\Permission\Models\Role::find(Auth::user()->role_id ?? 1));
    $navigationContext = $nav->context;
    $activeCompany = $activeCompany ?? ($navigationContext ? \App\Models\Company::find($navigationContext->companyId) : null);
    $companyIndustry = $activeCompany?->industry;
    $isAdmin = $nav->isAdmin;
    $canNavigate = fn ($permission) => $nav->can($permission);
    $documentShortcuts = app(\App\Services\Platform\DocumentShortcutRegistry::class)->forUser($canNavigate, $isAdmin);
    // Visibility only: a module that is switched off hides its links. Links never fall back to an older page.
    $complianceOn = config('commercial.enabled') && config('compliance.enabled');
    $canMasters = $nav->allows('sidebar_product');
    $canSelling = $nav->allows('sidebar_sale', 'packing_slip_challan', 'delivery', 'delivery-challans-index', 'quotes-index', 'sale-payment-add');
    $canJobWork = config('operations.enabled') && $nav->has('operations.job_work');
    $canDistribution = (config('commercial.enabled') && $nav->has('sales.route_distribution') && $nav->allows('sales-index')) || $nav->has('operations.water_logistics');
    $canHrm = $nav->has('hrm.enabled') && $nav->allows('sidebar_hrm');
    $hasWarrantyModule = \Illuminate\Support\Facades\Schema::hasTable('company_warranty_settings')
        && $navigationContext !== null
        && app(\App\Services\Warranty\WarrantySettingsService::class)->isWarrantyEnabled($navigationContext);
    $hasOperations = $canJobWork || $canDistribution || $hasWarrantyModule || $nav->has('operations.scheduling') || $nav->has('manufacturing.production')
        || $nav->has('operations.projects') || $nav->has('service.repair') || $nav->has('operations.cafe_bakery')
        || ($nav->allows('addons') && \Auth::user()->role_id != 5 && ($nav->has('sales.ecommerce') || $nav->has('operations.restaurant')));
    $settingsSections = \App\Services\Platform\SettingsCatalog::sections($nav);
@endphp

<div class="side-search d-print-none" role="search">
    <input type="search" id="side-menu-search" placeholder="Search menu…" aria-label="Search menu" autocomplete="off">
</div>
<ul id="side-search-results" class="side-menu list-unstyled d-print-none" aria-label="Menu search results" hidden></ul>

<ul id="side-main-menu" class="side-menu list-unstyled d-print-none">
    @if($navigationContext)<li><a href="/workspace"><i class="dripicons-home"></i><span>Workspace</span></a></li>@endif
    <li id="dashboard-menu">
        <a href="{{url('/dashboard')}}">
            <i class="dripicons-meter"></i>
            <span>{{__('db.dashboard')}}</span>
        </a>
    </li>
    @if(config('erp_ai.enabled') && $navigationContext && $nav->allows('ai.use'))
        <li id="ai-operations-menu" class="{{ request()->is('ai/operations*', 'ai/action-review*') ? 'active' : '' }}">
            <a href="{{ route('ai.operations') }}" data-keywords="ai automation agents approvals copilot">
                <i class="dripicons-sparkles" aria-hidden="true"></i>
                <span>AI Operations</span>
            </a>
        </li>
    @endif

    <!-- MASTER DATA -->
    @if($canMasters || $nav->allows('customers-index', 'suppliers-index'))
        <li class="sidebar-heading"><span>Master Data</span></li>
    @endif
    @if($canMasters)
        <li>
            <a href="#product" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-list"></i>
                <span>Products</span>
            </a>
            <ul id="product" class="collapse list-unstyled">
                @if($nav->allows('products-index'))
                    <li id="product-list-menu"><a href="{{route('products.index')}}">Product List</a></li>
                @endif
                @if($nav->allows('categories-index'))
                    <li id="category-menu"><a href="{{route('category.index')}}">Categories</a></li>
                @endif
                @if($nav->allows('brand'))
                    <li id="brand-menu"><a href="{{route('brand.index')}}">Brands</a></li>
                @endif
                @if($nav->allows('unit'))
                    <li id="unit-menu"><a href="{{route('unit.index')}}" data-keywords="uom">Units</a></li>
                @endif
                @if($nav->allows('print_barcode'))
                    <li id="printBarcode-menu"><a href="{{route('product.printBarcode')}}">Print Barcode</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($canMasters || $nav->allows('customers-index', 'suppliers-index', 'customer_group'))
        <li>
            <a href="#parties" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-user"></i>
                <span>Parties</span>
            </a>
            <ul id="parties" class="collapse list-unstyled">
                @if($nav->allows('customers-index'))
                    <li id="customer-list-menu"><a href="{{route('customer.index')}}">Customers</a></li>
                @endif
                @if($canMasters || $nav->allows('customer_group'))
                    <li id="customer-group-menu"><a href="{{route('customer_group.index')}}">Customer Groups</a></li>
                @endif
                @if($nav->allows('suppliers-index'))
                    <li id="supplier-list-menu"><a href="{{route('supplier.index')}}">Suppliers</a></li>
                @endif
                @if($canMasters)
                    <li id="agent-list-menu"><a href="{{route('agent.index')}}">Agents / Brokers</a></li>
                    <li id="area-list-menu"><a href="{{route('area.index')}}">Areas / Routes</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($canMasters)
        <li>
            <a href="#optech_masters" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-view-thumb"></i>
                <span>Commercial Masters</span>
            </a>
            <ul id="optech_masters" class="collapse list-unstyled">
                <li><a href="{{route('sale-type.index')}}">Sale Types</a></li>
                <li><a href="{{route('purchase-type.index')}}">Purchase Types</a></li>
                <li><a href="{{route('bill-sundry.index')}}">Bill Sundry</a></li>
                <li><a href="{{route('standard-remark.index')}}">Standard Remarks</a></li>
                <li><a href="{{route('document-series.index')}}" data-keywords="document series numbering">Voucher Series</a></li>
            </ul>
        </li>
    @endif

    <!-- INVENTORY -->
    @if($canMasters || $nav->allows('sidebar_transfer'))
        <li class="sidebar-heading"><span>Inventory</span></li>
        <li>
            <a href="#inventory" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-box"></i>
                <span>Inventory</span>
            </a>
            <ul id="inventory" class="collapse list-unstyled">
                @foreach(app(\App\Services\Platform\InventoryNavigation::class)->sections($nav) as $key => $item)
                    @php
                        $inventoryActive = match ($key) {
                            'stock' => request()->is('inventory-reports/stock-by-lot*', 'inventory-reports/timeline*', 'operations/stock*'),
                            'lifecycle' => request()->is('inventory-reports/lifecycle*'),
                            'corrections' => request()->is('stock-count*', 'qty_adjustment*', 'damage-stock*'),
                            'transfers' => request()->is('transfers*'),
                            default => false,
                        };
                        $inventoryKeywords = match ($key) {
                            'stock' => 'stock by lot batch balances warehouse godown',
                            'lifecycle' => 'product lifecycle plc conversion transformation tree process jobwork',
                            'corrections' => 'stock count physical stocktake stock adjustments damage shrinkage write-off',
                            'transfers' => 'import transfers csv godown warehouse',
                            default => '',
                        };
                    @endphp
                    <li id="{{ $item['id'] }}" @class(['active' => $inventoryActive])><a href="{{ $item['url'] }}" data-keywords="{{ $inventoryKeywords }}">{{ $item['label'] }}</a></li>
                @endforeach
            </ul>
        </li>
    @endif

    <!-- TRANSACTIONS -->
    @if($nav->allows('sidebar_purchase') || $canSelling)
        <li class="sidebar-heading"><span>Transactions</span></li>
    @endif
    @if($nav->allows('sidebar_purchase', 'purchase-payment-add'))
        <li>
            <a href="#purchase" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-card"></i>
                <span>Buying</span>
            </a>
            <ul id="purchase" class="collapse list-unstyled">
                @if($nav->allows('purchases-index'))
                    <li id="purchase-list-menu"><a href="{{route('purchases.index')}}" data-keywords="grn purchase">Purchase Bills</a></li>
                    <li><a href="{{ route('purchases.index', ['orders' => 1]) }}" data-keywords="po">Purchase Orders</a></li>
                @endif
                @if($nav->allows('purchase-payment-add'))
                    <li id="purchase-payment-menu"><a href="{{ route('dues.index', ['tab' => 'purchases']) }}" data-keywords="payment voucher supplier due">Payments &amp; Vouchers</a></li>
                @endif
                @if($nav->allows('purchase-return-index'))
                    <li id="purchase-return-menu"><a href="{{ route('purchases.index', ['returns' => 1]) }}">Purchase Returns &amp; Debit Notes</a></li>
                @endif
                @if($nav->allows('purchases-import'))
                    <li id="purchase-import-menu"><a href="{{url('purchases/purchase_by_csv')}}" data-keywords="csv">Import Purchases</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($canSelling)
        <li>
            <a href="#sale" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-cart"></i>
                <span>Selling</span>
            </a>
            <ul id="sale" class="collapse list-unstyled">
                @if($nav->allows('sales-index'))
                    <li id="sale-list-menu"><a href="{{route('sales.index')}}" data-keywords="invoice sale">Sales Bills</a></li>
                    @if(config('commercial.enabled'))<li><a href="{{ route('sales.index', ['orders' => 1]) }}" data-keywords="so">Sales Orders</a></li>@endif
                    @if(config('commercial.enabled') && $navigationContext && \App\Services\Industry\IndustryProfileService::isOptical($navigationContext))
                        <li id="optical-order-sheet-menu"><a href="{{ route('commercial.optical.order_sheet.index') }}" data-keywords="optical rx order sheet lens phone intake">Fast Order Sheet</a></li>
                    @endif
                @endif
                @if($nav->allows('sale-payment-add'))
                    <li id="sale-payment-menu"><a href="{{ route('dues.index', ['tab' => 'sales']) }}" data-keywords="payment receipt customer due">Payments &amp; Receipts</a></li>
                @endif
                @if($nav->allows('returns-index'))
                    <li id="sale-return-menu"><a href="{{ route('sales.index', ['returns' => 1]) }}">Sales Returns &amp; Credit Notes</a></li>
                @endif
                @if($nav->allows('quotes-index'))
                    <li id="quotation-list-menu"><a href="{{route('quotations.index')}}" data-keywords="estimate">Quotations</a></li>
                @endif
                @if($nav->allows('packing_slip_challan', 'delivery', 'delivery-challans-index'))
                    <li id="dispatch-menu"><a href="{{route('dispatch-register.index')}}" data-keywords="challan dc delivery">Dispatch Register</a></li>
                @endif
                @if($nav->allows('packing_slip_challan', 'delivery'))
                    <li id="packing-slip-menu"><a href="{{route('packingSlip.index')}}" data-keywords="packing slip shipping label courier sticker">Packing Slips &amp; Labels</a></li>
                @endif
                @if($nav->has('sales.pos') && $nav->allows('sales-add'))
                    <li><a href="{{route('sale.pos')}}">POS Terminal</a></li>
                @endif
                @if($nav->allows('sales-import'))
                    <li id="sale-import-menu"><a href="{{url('sales/sale_by_csv')}}" data-keywords="csv">Import Sales</a></li>
                @endif
                @if($nav->has('sales.exchange'))
                    <li id="sale-exchange-menu"><a href="{{route('exchange.index')}}">Product Exchange</a></li>
                @endif
                @if($nav->has('sales.installment_plans'))
                    <li id="installment-menu"><a href="{{route('installmentplan.index')}}">Installment Plans</a></li>
                @endif
                <li class="sidebar-sublabel">Sales Tools</li>
                @if($nav->has('sales.gift_cards') && $nav->allows('gift_card'))
                    <li id="gift-card-menu"><a href="{{route('gift_cards.index')}}">Gift Cards</a></li>
                @endif
                @if($nav->has('sales.coupons') && $nav->allows('coupon'))
                    <li id="coupon-menu"><a href="{{route('coupons.index')}}">Coupons</a></li>
                @endif
                <li id="courier-menu"><a href="{{route('couriers.index')}}" data-keywords="transport">Courier / Logistics</a></li>
                @if($nav->has('sales.catalogue_qr'))
                    <li><a href="{{route('qr.index')}}">Catalogue QR</a></li>
                @endif
            </ul>
        </li>
    @endif

        <!-- Centralized Due Clearance Hub -->
    <li id="dues-management-menu" class="{{ request()->is('transactions/dues*') ? 'active' : '' }}">
        <a href="{{ route('dues.index') }}" data-keywords="dues settlement collections payables receivables clearance payment receipt">
            <i class="dripicons-wallet"></i>
            <span>Payments &amp; Due Management</span>
        </a>
    </li>

    <!-- OPERATIONS (each module only when its capability is on) -->
    @if($hasOperations)
        <li class="sidebar-heading"><span>Operations</span></li>
    @endif
    @if($canJobWork)
        {{-- Job work DC/GRN stay apart from commercial GRN/DC: the material remains ours. ?tab= opens a register. --}}
        <li>
            <a href="#job_work" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-swap"></i>
                <span>Job Work</span>
            </a>
            <ul id="job_work" class="collapse list-unstyled">
                <li id="job-work-menu"><a href="{{ url('/operations/job-work') }}" data-keywords="subcontracting">Job Work Orders</a></li>
                <li><a href="{{ url('/operations/job-work?tab=dc') }}">Material DC</a></li>
                <li><a href="{{ url('/operations/job-work?tab=grn') }}" data-keywords="receipt rework return service bill">Job Work GRN</a></li>
                <li><a href="{{ url('/operations/job-work?tab=outside') }}" data-keywords="material outside">Pending With Job Workers</a></li>
            </ul>
        </li>
    @endif
    @if($nav->has('manufacturing.production'))
        {{-- BOMs, production orders and completion are tabs of one screen. --}}
        <li id="manufacturing-menu"><a href="{{url('/operations/manufacturing')}}" data-keywords="bom recipe production"><i class="fa fa-industry"></i><span>Manufacturing</span></a></li>
    @endif
    @if($nav->has('operations.projects'))
        <li>
            <a href="#project-mgmt-menu" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-briefcase"></i>
                <span>Projects / Sites</span>
            </a>
            <ul id="project-mgmt-menu" class="collapse list-unstyled">
                <li><a href="{{url('/operations/projects')}}" data-keywords="site installation commissioning">Projects</a></li>
                <li><a href="{{route('project-management.tasks')}}">Task Board</a></li>
                <li><a href="{{route('project-management.categories')}}">Project Categories</a></li>
            </ul>
        </li>
    @endif
    @if($canDistribution)
        <li>
            <a href="#distribution" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-map"></i>
                @if($companyIndustry === 'bulk_water')
                    <span>Bulk Water Tankers</span>
                @elseif($companyIndustry === 'packaged_water')
                    <span>20L Can Distribution</span>
                @else
                    <span>Distribution</span>
                @endif
            </a>
            <ul id="distribution" class="collapse list-unstyled">
                @if($companyIndustry === 'bulk_water')
                    <li><a href="{{route('water-logistics.index')}}">Tanker Fleet &amp; Trip Sheets</a></li>
                    <li><a href="{{route('fleet.tracking')}}"><i class="fa fa-map-marker mr-1"></i> Live Fleet Telematics</a></li>
                    @if(Auth::user()->role_id <= 2)
                        <li><a href="{{route('water-logistics.credit-aging')}}">Corporate Credit Aging</a></li>
                    @endif
                @elseif($companyIndustry === 'packaged_water')
                    <li><a href="{{route('water-logistics.index')}}">Deliveries &amp; Manifests</a></li>
                    <li><a href="{{route('water-logistics.index')}}#tab-can-inventory">Customer Can Balances &amp; Deposits</a></li>
                    @if(config('commercial.enabled') && $nav->has('sales.route_distribution') && $nav->allows('sales-index'))
                        <li id="route-sheet-menu"><a href="{{ url('/trade/routes') }}" data-keywords="route sheet van">Beat Routes &amp; Tata Ace</a></li>
                    @endif
                    @if(Auth::user()->role_id <= 2)
                        <li><a href="{{route('water-logistics.credit-aging')}}">Corporate Credit Aging</a></li>
                    @endif
                @else
                    @if(config('commercial.enabled') && $nav->has('sales.route_distribution') && $nav->allows('sales-index'))
                        <li id="route-sheet-menu"><a href="{{ url('/trade/routes') }}" data-keywords="route sheet van">Routes</a></li>
                    @endif
                    @if($nav->has('operations.water_logistics'))
                        <li><a href="{{route('water-logistics.index')}}">Fleet Trips &amp; Can Routes</a></li>
                        @if(Auth::user()->role_id <= 2)
                            <li><a href="{{route('water-logistics.credit-aging')}}">Corporate Credit Aging</a></li>
                        @endif
                    @endif
                @endif
            </ul>
        </li>
    @endif
    @if($hasWarrantyModule)
        <li id="warranty-sidebar-group">
            <a href="#warranty-menu" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-checkmark"></i>
                <span>Warranty &amp; Claims</span>
            </a>
            <ul id="warranty-menu" class="collapse list-unstyled {{ request()->is('warranties*') ? 'show' : '' }}">
                <li class="{{ request()->routeIs('warranties.index') ? 'active' : '' }}"><a href="{{ route('warranties.index') }}" data-keywords="warranty register card serial end user">Warranty Register</a></li>
                <li class="{{ request()->routeIs('warranties.create') ? 'active' : '' }}"><a href="{{ route('warranties.create') }}">Register New Warranty</a></li>
                @if($isAdmin)
                    <li class="{{ request()->routeIs('warranty.settings') ? 'active' : '' }}"><a href="{{ route('warranty.settings') }}">Warranty Settings</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($nav->has('service.repair'))
        <li>
            <a href="#repair-menu" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-wrench"></i>
                <span>Repair Center</span>
            </a>
            <ul id="repair-menu" class="collapse list-unstyled">
                <li><a href="{{route('repair.dashboard')}}">Repair Dashboard</a></li>
                <li><a href="{{route('repair.services')}}">Service Job Sheets</a></li>
                <li><a href="{{route('repair.device-types')}}">Device Categories</a></li>
            </ul>
        </li>
    @endif
    @if($nav->has('operations.cafe_bakery'))
        <li>
            <a href="#cafe-menu" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-store"></i>
                <span>Bakery &amp; Cafe POS</span>
            </a>
            <ul id="cafe-menu" class="collapse list-unstyled">
                <li><a href="{{route('cafe.index')}}">Operations Dashboard</a></li>
                <li><a href="{{route('cafe.pos')}}">Touch POS Terminal</a></li>
            </ul>
        </li>
    @endif
    @if($nav->allows('addons') && \Auth::user()->role_id != 5)
        @if($nav->has('sales.ecommerce') && View::exists('ecommerce::backend.layout.sidebar-menu'))
            <li>
                <a href="#ecommerce" aria-expanded="false" data-toggle="collapse"><i class="dripicons-shopping-bag"></i><span>eCommerce</span></a>
                <ul id="ecommerce" class="collapse list-unstyled">
                    @include('ecommerce::backend.layout.sidebar-menu')
                </ul>
            </li>
        @endif
        @if($nav->has('operations.projects') && View::exists('project::backend.layout.sidebar-menu'))
            @include('project::backend.layout.sidebar-menu')
        @endif
        @if($nav->has('operations.restaurant') && View::exists('restaurant::backend.layout.sidebar-menu'))
            @include('restaurant::backend.layout.sidebar-menu')
        @endif
    @endif
    @if($nav->has('operations.scheduling'))
        <li>
            <a href="{{route('bookings.calendar')}}" data-keywords="scheduling appointment reservation">
                <i class="dripicons-calendar"></i>
                <span>Booking Calendar</span>
            </a>
        </li>
    @endif

    <!-- FINANCE -->
    @if($nav->allows('sidebar_accounting', 'sidebar_expense', 'sidebar_income'))
        <li class="sidebar-heading"><span>Finance</span></li>
    @endif
    @if($nav->allows('sidebar_accounting'))
        <li>
            <a href="#account" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-briefcase"></i>
                <span>{{__('db.Accounting')}}</span>
            </a>
            <ul id="account" class="collapse list-unstyled">
                <li id="voucher-entry-menu"><a href="{{route('accounting.voucher.entry')}}" class="font-weight-bold text-primary"><i class="dripicons-pencil mr-1"></i> Voucher Entry · F9</a></li>
                <li id="coa-menu"><a href="{{route('accounting.coa')}}">Chart of Accounts</a></li>
                <li id="journal-menu"><a href="{{route('accounting.journal-entries')}}">Journal Entries</a></li>
                <li id="general-ledger-menu"><a href="{{route('accounting.general-ledger')}}">General Ledger</a></li>
                <li id="trial-balance-menu"><a href="{{route('accounting.trial-balance')}}">Trial Balance</a></li>
                <li id="profit-loss-menu"><a href="{{route('accounting.profit-loss')}}">Profit &amp; Loss</a></li>
                <li id="balance-sheet-menu"><a href="{{route('accounting.balance-sheet')}}">Balance Sheet</a></li>
                <li id="cash-flow-menu"><a href="{{route('accounting.cash-flow')}}">Cash Flow Statement</a></li>
                <li id="inv-close-menu"><a href="{{route('accounting.inventory-close')}}">Periodic Inventory Close</a></li>
                <li id="semantic-map-menu"><a href="{{route('accounting.semantic-mappings')}}">Semantic Account Mapping</a></li>
                @if($nav->allows('account-index'))
                    <li id="account-list-menu"><a href="{{route('accounts.index')}}">Cash &amp; Bank Accounts</a></li>
                @endif
                @if($nav->allows('money-transfer'))
                    <li id="money-transfer-menu"><a href="{{route('money-transfers.index')}}">{{__('db.Money Transfer')}}</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($nav->allows('sidebar_expense'))
        <li>
            <a href="#expense" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-wallet"></i>
                <span>Expenses</span>
            </a>
            <ul id="expense" class="collapse list-unstyled">
                <li id="exp-cat-menu"><a href="{{route('expense_categories.index')}}">{{__('db.Expense Category')}}</a></li>
                @if($nav->allows('expenses-index'))
                    <li id="exp-list-menu"><a href="{{route('expenses.index')}}">{{__('db.Expense List')}}</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($nav->allows('sidebar_income'))
        <li>
            <a href="#income" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-rocket"></i>
                <span>{{__('db.Income')}}</span>
            </a>
            <ul id="income" class="collapse list-unstyled">
                <li id="income-cat-menu"><a href="{{route('income_categories.index')}}">{{__('db.Income Category')}}</a></li>
                @if($nav->allows('incomes-index'))
                    <li id="income-list-menu"><a href="{{route('incomes.index')}}">{{__('db.Income List')}}</a></li>
                @endif
            </ul>
        </li>
    @endif

    <!-- COMPLIANCE -->
    @if($complianceOn && $nav->allows('gst-index'))
        <li class="sidebar-heading"><span>Compliance</span></li>
        <li>
            <a href="#gst_compliance" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-document-edit"></i>
                <span>GST &amp; Compliance</span>
            </a>
            <ul id="gst_compliance" class="collapse list-unstyled">
                <li><a href="{{ url('/compliance/gst/report') }}" data-keywords="gst tax report">GST Review</a></li>
                <li class="sidebar-sublabel">GST Returns</li>
                <li><a href="{{ url('/compliance/gst/returns#gstr3b') }}" data-keywords="gst returns">GSTR-3B</a></li>
                <li><a href="{{ url('/compliance/gst/returns#itc04') }}" data-keywords="gst returns job work">ITC-04</a></li>
                <li><a href="{{ url('/compliance/gst/returns#tds') }}" data-keywords="gst returns 194q">TDS / TCS where applicable</a></li>
            </ul>
        </li>
    @endif

    <!-- REPORTING (one central entry; stock reports included) -->
    @if($nav->allows('sidebar_reports'))
        <li class="sidebar-heading"><span>Reporting</span></li>
        <li>
            <a href="#report" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-document-remove"></i>
                <span>{{__('db.Reports')}}</span>
            </a>
            <ul id="report" class="collapse list-unstyled">
                <li class="sidebar-sublabel">Sales</li>
                @if($nav->allows('sale-report'))
                    <li id="sale-report-menu"><a href="{{route('report.sale')}}">{{__('db.Sale Report')}}</a></li>
                @endif
                @if($nav->allows('daily-sale'))
                    <li id="daily-sale-report-menu"><a href="{{url('report/daily_sale/'.date('Y').'/'.date('m'))}}">{{__('db.Daily Sale')}}</a></li>
                @endif
                @if($nav->allows('monthly-sale'))
                    <li id="monthly-sale-report-menu"><a href="{{url('report/monthly_sale/'.date('Y'))}}">{{__('db.Monthly Sale')}}</a></li>
                @endif
                @if($nav->allows('sale-report-chart'))
                    <li id="sale-report-chart-menu"><a href="{{route('report.saleChart')}}">{{__('db.Sale Report Chart')}}</a></li>
                @endif
                @if($nav->allows('best-seller'))
                    <li id="best-seller-report-menu"><a href="{{url('report/best_seller')}}">{{__('db.Best Seller')}}</a></li>
                @endif
                @if($nav->allows('dso-report'))
                    <li id="daily-sale-objective-menu"><a href="{{route('report.dailySaleObjective')}}">{{__('db.Daily Sale Objective Report')}}</a></li>
                @endif
                <li id="challan-report-menu"><a href="{{route('report.challan')}}">{{__('db.Challan Report')}}</a></li>
                @if(config('commercial.enabled') && $nav->allows('sales-index'))
                    <li id="brokerage-menu"><a href="{{ url('/trade/brokerage') }}" data-keywords="agent commission">Brokerage</a></li>
                @endif
                @if($nav->allows('payment-report'))
                    <li id="payment-report-menu"><a href="{{route('report.paymentByDate')}}">{{__('db.Payment Report')}}</a></li>
                @endif
                @if($nav->allows('sale-report'))
                    <li id="periodic-billing-report-menu"><a href="{{ route('warranty.reports.periodic_billing') }}" data-keywords="consolidated billing gst estimate daily monthly yearly">Periodic Consolidated Billing</a></li>
                @endif
                @if($hasWarrantyModule)
                    <li class="sidebar-sublabel">Warranty</li>
                    <li id="warranty-register-report-menu"><a href="{{ route('warranty.reports.register') }}" data-keywords="warranty register expiry report">Warranty Register &amp; Expiry</a></li>
                    <li id="warranty-claims-report-menu"><a href="{{ route('warranty.reports.claims') }}" data-keywords="warranty claims tat analysis">Warranty Claims &amp; TAT</a></li>
                @endif
                <li class="sidebar-sublabel">Purchases</li>
                @if($nav->allows('purchase-report'))
                    <li id="purchase-report-menu"><a href="{{route('report.purchase')}}">{{__('db.Purchase Report')}}</a></li>
                @endif
                @if($nav->allows('daily-purchase'))
                    <li id="daily-purchase-report-menu"><a href="{{url('report/daily_purchase/'.date('Y').'/'.date('m'))}}">{{__('db.Daily Purchase')}}</a></li>
                @endif
                @if($nav->allows('monthly-purchase'))
                    <li id="monthly-purchase-report-menu"><a href="{{url('report/monthly_purchase/'.date('Y'))}}">{{__('db.Monthly Purchase')}}</a></li>
                @endif
                <li class="sidebar-sublabel">Customers &amp; Suppliers</li>
                @if($nav->allows('customer-report'))
                    <li id="customer-report-menu"><a href="{{route('report.customer')}}" data-keywords="customer report statement ledger">{{__('db.Customer Report')}}</a></li>
                @endif
                @if($nav->allows('due-report'))
                    <li id="due-report-menu"><a href="{{route('report.customerDueByDate')}}" data-keywords="customer dues receivables">{{__('db.Customer Due Report')}}</a></li>
                @endif
                @if($nav->allows('customer_group'))
                    <li id="customer-group-report-menu"><a href="{{route('report.customer_group')}}" data-keywords="customer group">{{__('db.Customer Group Report')}}</a></li>
                @endif
                @if($nav->allows('supplier-report'))
                    <li id="supplier-report-menu"><a href="{{route('report.supplier')}}" data-keywords="supplier report statement ledger">{{__('db.Supplier Report')}}</a></li>
                @endif
                @if($nav->allows('supplier-due-report'))
                    <li id="supplier-due-report-menu"><a href="{{route('report.supplierDueByDate')}}" data-keywords="supplier dues payables">{{__('db.Supplier Due Report')}}</a></li>
                @endif
                <li id="outstanding-due-report-menu"><a href="{{ route('report.outstandingDues') }}" data-keywords="customer supplier dues receivables payables outstanding">{{ __('db.Outstanding Dues') }}</a></li>
                <li class="sidebar-sublabel">Inventory</li>
                @if($nav->allows('warehouse-stock-report') || $nav->allows('product-report'))
                    <li id="stock-report-menu"><a href="{{route('report.stock')}}" data-keywords="stock report inventory balance valuation godown warehouse">{{__('db.Stock Report')}}</a></li>
                @endif
                @if($nav->allows('product-report'))
                    <li id="product-report-menu"><a href="{{route('report.product')}}">{{__('db.Product Report')}}</a></li>
                @endif
                @if($nav->allows('warehouse-report'))
                    <li id="warehouse-report-menu"><a href="{{route('report.warehouse')}}">{{__('db.Warehouse Report')}}</a></li>
                @endif
                @if($nav->allows('warehouse-stock-report'))
                    <li id="warehouse-stock-report-menu"><a href="{{route('report.warehouseStock')}}">{{__('db.Warehouse Stock Chart')}}</a></li>
                @endif
                <li id="stock-by-lot-menu"><a href="{{route('inventory-reports.stock-by-lot')}}" data-keywords="stock by lot batch inventory">{{__('db.Stock by Lot')}}</a></li>
                <li id="product-lifecycle-report-menu"><a href="{{route('inventory-reports.lifecycle')}}" data-keywords="product lifecycle plc conversion transformation tree">{{__('db.Product Lifecycle')}}</a></li>
                @if($nav->allows('product-expiry-report'))
                    <li id="productExpiry-report-menu"><a href="{{route('report.productExpiry')}}" data-keywords="batch near expiry">{{__('db.Product Expiry Report')}}</a></li>
                @endif
                @if($nav->allows('product-qty-alert'))
                    <li id="qtyAlert-report-menu"><a href="{{route('report.qtyAlert')}}" data-keywords="reorder low stock">{{__('db.Product Quantity Alert')}}</a></li>
                @endif
                <li class="sidebar-sublabel">Users &amp; Audit</li>
                @if($nav->allows('user-report'))
                    <li id="user-report-menu"><a href="{{route('report.user')}}">{{__('db.User Report')}}</a></li>
                @endif
                @if($nav->allows('biller-report'))
                    <li id="biller-report-menu"><a href="{{route('report.biller')}}">{{__('db.Biller Report')}}</a></li>
                @endif
                <li id="cash-register-report-menu"><a href="{{route('cashRegister.index')}}">{{__('db.Cash Register')}}</a></li>
                @if($isAdmin || $role->id <= 2)
                    <li id="activity-log-menu"><a href="{{route('setting.activityLog')}}" data-keywords="audit history">{{__('db.Activity Log')}}</a></li>
                @endif
            </ul>
        </li>
    @endif

    <!-- ORGANIZATION -->
    @if($nav->allows('sidebar_people') || $canHrm)
        <li class="sidebar-heading"><span>Organization</span></li>
    @endif
    @if($nav->allows('sidebar_people'))
        <li>
            <a href="#people" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-user-group"></i>
                <span>{{__('db.People')}}</span>
            </a>
            <ul id="people" class="collapse list-unstyled">
                @if($nav->allows('users-index'))
                    <li id="user-list-menu"><a href="{{route('user.index')}}">{{__('db.User List')}}</a></li>
                @endif
                @if($nav->allows('sale-agents'))
                    <li id="sale-agent-menu"><a href="{{route('sale-agents.index')}}">{{__('db.Sale Agents')}}</a></li>
                @endif
                @if($nav->allows('billers-index'))
                    <li id="biller-list-menu"><a href="{{route('biller.index')}}">{{__('db.Biller List')}}</a></li>
                @endif
            </ul>
        </li>
    @endif
    @if($canHrm)
        <li>
            <a href="#hrm" aria-expanded="false" data-toggle="collapse">
                <i class="dripicons-user-id"></i>
                <span>{{__('db.HRM')}}</span>
            </a>
            <ul id="hrm" class="collapse list-unstyled">
                @if($nav->allows('department'))
                    <li id="dept-menu"><a href="{{route('departments.index')}}">{{__('db.Department')}}</a></li>
                @endif
                @if($nav->allows('designations'))
                    <li id="designations-menu"><a href="{{route('designations.index')}}">{{__('db.Designation')}}</a></li>
                @endif
                @if($nav->allows('shift'))
                    <li id="shift-menu"><a href="{{route('shift.index')}}">{{__('db.Shift')}}</a></li>
                @endif
                @if($nav->allows('employees-index'))
                    <li id="employee-menu"><a href="{{route('employees.index')}}">{{__('db.Employee')}}</a></li>
                @endif
                @if($nav->allows('attendance'))
                    <li id="attendance-menu"><a href="{{route('attendance.index')}}">{{__('db.Attendance')}}</a></li>
                @endif
                @if($nav->allows('holiday'))
                    <li id="holiday-menu"><a href="{{route('holidays.index')}}">{{__('db.Holiday')}}</a></li>
                @endif
                @if($nav->allows('overtime'))
                    <li id="overtime-menu"><a href="{{route('overtime.index')}}">{{__('db.Overtime')}}</a></li>
                @endif
                @if($nav->allows('leave-type'))
                    <li id="leave-type-menu"><a href="{{route('leave-type.index')}}">{{__('db.Leave Type')}}</a></li>
                @endif
                @if($nav->allows('leave'))
                    <li id="leave-menu"><a href="{{route('leave.index')}}">{{__('db.Leaves')}}</a></li>
                @endif
                @if($nav->allows('payroll'))
                    <li id="payroll-menu"><a href="{{route('payroll.index')}}">{{__('db.Payroll')}}</a></li>
                @endif
            </ul>
        </li>
    @endif

    <!-- ADMINISTRATION: one entry; the Settings workspace lists every settings page. -->
    @if($settingsSections)
        <li class="sidebar-heading"><span>Administration</span></li>
        <li id="settings-menu"><a href="{{ route('settings.workspace') }}"><i class="dripicons-gear"></i><span>Settings</span></a></li>
    @endif
    @if(\App\Services\Platform\MenuSwitches::isDeveloper())
        @if(!$settingsSections)<li class="sidebar-heading"><span>Administration</span></li>@endif
        <li id="developer-menu"><a href="{{ route('developer.index') }}"><i class="dripicons-code"></i><span>Developer</span></a></li>
    @endif
</ul>

{{-- Search-only index: settings pages are found by the menu search and mark Settings as current. --}}
<ul id="side-search-index" hidden>
    @foreach($settingsSections as $section)
        @foreach($section['items'] as $item)
            <li><a href="{{ $item['url'] }}" data-nav-owner="settings-menu" data-group="Settings · {{ $section['title'] }}" data-keywords="{{ $item['keywords'] }}">{{ $item['label'] }}</a></li>
        @endforeach
    @endforeach
</ul>
@include('backend.partials.document-shortcuts', ['documentShortcuts' => $documentShortcuts])

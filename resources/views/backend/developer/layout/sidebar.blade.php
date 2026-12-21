@php
    $currentTab = $tab ?? request()->query('tab', 'dashboard');
    $currentSection = $section ?? request()->query('section', 'overview');
    $selCompanyId = $selectedTenant['id'] ?? (request()->integer('company') ?: null);
    $devTotalSubscribers = $stats['tenants_total'] ?? 0;
    $devActivePlans = $stats['plans_active'] ?? 0;
    $devTotalModules = $stats['modules_total'] ?? 45;
    $devAuditCount = $stats['audits_count'] ?? 0;
    $devPendingUsers = $stats['pending_activations_count'] ?? 0;
    $devOffSwitches = $selectedTenant['menu_switches_off'] ?? 0;
    $subLink = fn (string $sec) => route('developer.index', array_filter([
        'tab' => 'tenants',
        'company' => $selCompanyId,
        'section' => $sec,
    ], fn ($v) => $v !== null));
@endphp

<div class="dev-side-search d-print-none" role="search">
    <input type="search" id="dev-menu-search" class="form-control form-control-sm" placeholder="Search menu…" aria-label="Search developer navigation" autocomplete="off">
</div>

<ul id="dev-side-menu" class="side-menu dev-side-menu list-unstyled d-print-none">
    <li class="sidebar-heading"><span>Command Center</span></li>
    <li class="{{ $currentTab === 'dashboard' ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'dashboard']) }}" data-keywords="dashboard overview kpis mrr health">
            <i class="dripicons-meter" aria-hidden="true"></i>
            <span>Dashboard</span>
        </a>
    </li>

    <li class="sidebar-heading"><span>Subscribers</span></li>
    <li class="{{ $currentTab === 'tenants' && $currentSection === 'overview' && !request()->filled('company') ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'tenants', 'section' => 'overview']) }}" data-keywords="subscribers tenants companies groups independent licenses">
            <i class="dripicons-store" aria-hidden="true"></i>
            <span>All Subscribers</span>
            <span class="badge badge-primary float-right">{{ $devTotalSubscribers }}</span>
        </a>
    </li>
    <li class="{{ $currentTab === 'admins' && request()->query('filter') === 'pending' ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'admins', 'filter' => 'pending']) }}" data-keywords="pending activations registrations users approvals">
            <i class="dripicons-user-id" aria-hidden="true"></i>
            <span>Pending Activations</span>
            @if($devPendingUsers > 0)
                <span class="badge badge-warning float-right">{{ $devPendingUsers }}</span>
            @endif
        </a>
    </li>

    @if($selCompanyId)
        <li class="sidebar-heading"><span>Selected Subscriber</span></li>
        <li class="{{ $currentTab === 'tenants' && $currentSection === 'overview' && request()->filled('company') ? 'active' : '' }}" data-sidebar-section="overview">
            <a href="{{ $subLink('overview') }}" data-subtab-link="overview" data-keywords="owner super admin plan quotas contract license">
                <i class="dripicons-briefcase" aria-hidden="true"></i>
                <span>Owner, Plan &amp; Quotas</span>
            </a>
        </li>
        <li class="{{ $currentTab === 'tenants' && $currentSection === 'modules' ? 'active' : '' }}" data-sidebar-section="modules">
            <a href="{{ $subLink('modules') }}" data-subtab-link="modules" data-keywords="modules ai licensing capabilities addons">
                <i class="dripicons-toggles" aria-hidden="true"></i>
                <span>Modules &amp; AI</span>
            </a>
        </li>
        <li class="{{ $currentTab === 'tenants' && $currentSection === 'branches' ? 'active' : '' }}" data-sidebar-section="branches">
            <a href="{{ $subLink('branches') }}" data-subtab-link="branches" data-keywords="branches branch admins locations gates vertical">
                <i class="dripicons-location" aria-hidden="true"></i>
                <span>Branches &amp; Admins</span>
            </a>
        </li>
        <li class="{{ $currentTab === 'tenants' && $currentSection === 'users' ? 'active' : '' }}" data-sidebar-section="users">
            <a href="{{ $subLink('users') }}" data-subtab-link="users" data-keywords="users seats roles access matrix overrides">
                <i class="dripicons-user-group" aria-hidden="true"></i>
                <span>Users &amp; Access</span>
            </a>
        </li>
        <li class="{{ $currentTab === 'tenants' && $currentSection === 'switches' ? 'active' : '' }}" data-sidebar-section="switches">
            <a href="{{ $subLink('switches') }}" data-subtab-link="switches" data-keywords="switches screens routes blocking menus">
                <i class="dripicons-menu" aria-hidden="true"></i>
                <span>Screen Switches</span>
                @if($devOffSwitches > 0)
                    <span class="badge badge-warning float-right">{{ $devOffSwitches }}</span>
                @endif
            </a>
        </li>
    @endif

    <li class="sidebar-heading"><span>Platform Catalog</span></li>
    <li class="{{ $currentTab === 'plans' ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'plans']) }}" data-keywords="plans saas pricing tiers quotas packages">
            <i class="dripicons-tags" aria-hidden="true"></i>
            <span>SaaS Plans</span>
            <span class="badge badge-secondary float-right">{{ $devActivePlans }}</span>
        </a>
    </li>
    <li class="{{ $currentTab === 'modules' ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'modules']) }}" data-keywords="modules catalog capabilities ai erp features">
            <i class="dripicons-view-thumb" aria-hidden="true"></i>
            <span>Module &amp; AI Catalog</span>
            <span class="badge badge-info float-right">{{ $devTotalModules }}</span>
        </a>
    </li>
    <li class="{{ $currentTab === 'admins' && request()->query('filter') !== 'pending' ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'admins']) }}" data-keywords="admin logins owners staff accounts">
            <i class="dripicons-lock" aria-hidden="true"></i>
            <span>Admin Logins</span>
        </a>
    </li>
    <li class="{{ $currentTab === 'audits' ? 'active' : '' }}">
        <a href="{{ route('developer.index', ['tab' => 'audits']) }}" data-keywords="audits logs security timeline history compliance">
            <i class="dripicons-document" aria-hidden="true"></i>
            <span>Audit Log</span>
            @if($devAuditCount > 0)
                <span class="badge badge-secondary float-right">{{ $devAuditCount }}</span>
            @endif
        </a>
    </li>
</ul>

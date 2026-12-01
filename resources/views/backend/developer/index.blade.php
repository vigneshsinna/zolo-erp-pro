@extends('backend.developer.layout.main')

@php
    $badgeClass = fn (string $status): string => match ($status) {
        'active', 'unlicensed_legacy' => 'dev-badge-active',
        'trial' => 'dev-badge-trial',
        'grace' => 'dev-badge-grace',
        'suspended', 'expired', 'cancelled' => 'dev-badge-blocked',
        default => 'dev-badge-neutral',
    };
    $aiModCount = collect($moduleCatalog)->where('group_key', 'ai')->count();
    $groupedTenants = $tenants->whereNotNull('group_id')->groupBy('group_id');
    $independentTenants = $tenants->whereNull('group_id')->values();
@endphp

@section('content')
<div class="dev-shell">
    {{-- Top Navigation Tabs --}}
    <nav class="dev-tabs" aria-label="Developer Portal Sections">
        <a href="{{ route('developer.index', ['tab' => 'dashboard', 'company' => $selectedTenant['id'] ?? null, 'group' => $groupFilter]) }}" class="dev-tab {{ $tab === 'dashboard' ? 'is-active' : '' }}">
            <i class="dripicons-meter" aria-hidden="true"></i> Dashboard
        </a>
        <a href="{{ route('developer.index', ['tab' => 'tenants', 'company' => $selectedTenant['id'] ?? null, 'group' => $groupFilter]) }}" class="dev-tab {{ $tab === 'tenants' ? 'is-active' : '' }}">
            <i class="dripicons-store" aria-hidden="true"></i> Subscribers &amp; Licensing <span class="dev-tab-count">{{ $allTenants->count() }}</span>
        </a>
        <a href="{{ route('developer.index', ['tab' => 'plans', 'company' => $selectedTenant['id'] ?? null, 'group' => $groupFilter]) }}" class="dev-tab {{ $tab === 'plans' ? 'is-active' : '' }}">
            <i class="dripicons-tags" aria-hidden="true"></i> SaaS Plans <span class="dev-tab-count">{{ $plans->count() }}</span>
        </a>
        <a href="{{ route('developer.index', ['tab' => 'modules', 'company' => $selectedTenant['id'] ?? null, 'group' => $groupFilter]) }}" class="dev-tab {{ $tab === 'modules' ? 'is-active' : '' }}">
            <i class="dripicons-view-thumb" aria-hidden="true"></i> Module Catalog <span class="dev-tab-count">{{ $stats['modules_total'] }}</span>
        </a>
        <a href="{{ route('developer.index', ['tab' => 'admins', 'company' => $selectedTenant['id'] ?? null, 'group' => $groupFilter]) }}" class="dev-tab {{ $tab === 'admins' ? 'is-active' : '' }}">
            <i class="dripicons-user-group" aria-hidden="true"></i> Admin Logins <span class="dev-tab-count">{{ $admins->count() }}</span>
        </a>
        <a href="{{ route('developer.index', ['tab' => 'audits', 'company' => $selectedTenant['id'] ?? null, 'group' => $groupFilter]) }}" class="dev-tab {{ $tab === 'audits' ? 'is-active' : '' }}">
            <i class="dripicons-document" aria-hidden="true"></i> License Audit Log <span class="dev-tab-count">{{ $audits->count() }}</span>
        </a>
    </nav>

    {{-- TAB 0: EXECUTIVE LICENSING DASHBOARD --}}
    @if($tab === 'dashboard')
        @include('backend.developer.dashboard')
    @endif

    {{-- TAB 1: MULTIPLE GROUPS, INDEPENDENT COMPANIES & LICENSING --}}
    @if($tab === 'tenants')
        <div class="dev-action-strip">
            <details class="dev-collapsible">
                <summary>+ Provision New Company (Grouped or Independent)</summary>
                <form method="POST" action="{{ route('developer.tenants.store') }}" class="dev-card mt-2">
                    @csrf
                    <h2><i class="dripicons-plus" aria-hidden="true"></i> Onboard Tenant Company</h2>
                    <div class="dev-form-grid">
                        <div class="dev-field">
                            <label>Legal Name *</label>
                            <input name="legal_name" class="form-control" required maxlength="255" placeholder="Acme Opticals Pvt Ltd">
                        </div>
                        <div class="dev-field">
                            <label>Trade / Display Name</label>
                            <input name="trade_name" class="form-control" maxlength="255" placeholder="Acme Opticals">
                        </div>
                        <div class="dev-field">
                            <label>Short Code</label>
                            <input name="code" class="form-control" maxlength="50" placeholder="Auto if blank">
                        </div>
                        <div class="dev-field">
                            <label>Company Group</label>
                            <select name="company_group_id" class="form-control">
                                <option value="">Independent Company (No Group)</option>
                                @foreach($groups as $g)
                                    <option value="{{ $g->id }}" @selected(ctype_digit($groupFilter) && (int) $groupFilter === (int) $g->id)>{{ $g->name }} ({{ $g->code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="dev-field">
                            <label>Industry Vertical *</label>
                            <select name="industry" id="dev-new-industry" class="form-control" required>
                                @foreach($industries as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="dev-field">
                            <label>Business Type</label>
                            <select name="subtype" id="dev-new-subtype" class="form-control"></select>
                        </div>
                        <div class="dev-field">
                            <label>SaaS Plan *</label>
                            <select name="saas_plan" id="dev-new-plan" class="form-control" required>
                                @foreach($plans->where('is_active', true) as $plan)
                                    <option value="{{ $plan->code }}" @selected($plan->code === 'starter')>{{ $plan->name }} ({{ $plan->currency_code }} {{ number_format((float) $plan->price, 0) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="dev-field">
                            <label>Billing Cycle</label>
                            <select name="billing_cycle" id="dev-new-cycle" class="form-control">
                                <option value="">From Plan</option>
                                @foreach(\App\Services\Platform\LicenseService::CYCLES as $cycle)
                                    <option value="{{ $cycle }}">{{ ucfirst($cycle) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="dev-field">
                            <label>Expires On</label>
                            <input type="date" name="expires_at" id="dev-new-expires" class="form-control">
                        </div>
                        <div class="dev-field">
                            <label>Timezone *</label>
                            <input name="timezone" class="form-control" required value="{{ $defaults['timezone'] }}">
                        </div>
                        <div class="dev-field">
                            <label>FY Start *</label>
                            <input type="date" name="fy_start" class="form-control" required value="{{ $defaults['fy_start'] }}">
                        </div>
                        <div class="dev-field">
                            <label>FY End *</label>
                            <input type="date" name="fy_end" class="form-control" required value="{{ $defaults['fy_end'] }}">
                        </div>
                        <div class="dev-field">
                            <label>Initial Admin Name</label>
                            <input name="admin_name" class="form-control" placeholder="Optional admin user">
                        </div>
                        <div class="dev-field">
                            <label>Initial Admin Email</label>
                            <input type="email" name="admin_email" class="form-control" placeholder="admin@tenant.com">
                        </div>
                        <div class="dev-field">
                            <label>Initial Admin Password (8+)</label>
                            <input type="password" name="admin_password" class="form-control" minlength="8" autocomplete="new-password">
                        </div>
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="dripicons-checkmark"></i> Provision Company &amp; Issue License</button>
                    </div>
                </form>
            </details>

            <details class="dev-collapsible">
                <summary><i class="dripicons-folder-open" aria-hidden="true"></i> Manage Company Groups ({{ $groups->count() }} Groups · {{ $independentCount }} Independent)</summary>
                <div class="dev-card mt-2">
                    <form method="POST" action="{{ route('developer.groups.store') }}" class="dev-inline">
                        @csrf
                        <input name="name" class="form-control form-control-sm" placeholder="New Group Name" required maxlength="255">
                        <input name="code" class="form-control form-control-sm" placeholder="Code (optional)" maxlength="50">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="dripicons-plus"></i> Create Group</button>
                    </form>
                    <div class="dev-group-manage-list">
                        @forelse($groups as $grp)
                            @php $grpCount = (int) ($groupedCounts[$grp->id] ?? 0); @endphp
                            <div class="dev-group-manage-row">
                                <form method="POST" action="{{ route('developer.groups.update', $grp->id) }}" class="dev-inline">
                                    @csrf
                                    <input name="name" class="form-control form-control-sm" value="{{ $grp->name }}" required maxlength="255" aria-label="Group name">
                                    <input name="code" class="form-control form-control-sm" value="{{ $grp->code }}" required maxlength="50" aria-label="Group code">
                                    <span class="dev-badge dev-badge-neutral">{{ $grpCount }} {{ \Illuminate\Support\Str::plural('company', $grpCount) }}</span>
                                    <button type="submit" class="btn btn-secondary btn-sm">Rename</button>
                                </form>
                                <form method="POST" action="{{ route('developer.groups.destroy', $grp->id) }}" class="dev-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm" title="Deletes group container and converts members into Independent Companies">Delete Group</button>
                                </form>
                            </div>
                        @empty
                            <p class="dev-muted">No company groups created yet. Independent companies stand alone.</p>
                        @endforelse
                    </div>
                </div>
            </details>
        </div>

        <div class="dev-split">
            {{-- Left Multi-Group + Independent Companies Directory --}}
            <aside class="dev-card">
                <div class="dev-card-head">
                    <h2><i class="dripicons-store" aria-hidden="true"></i> Groups &amp; Companies</h2>
                    <span class="dev-badge dev-badge-neutral">{{ $tenants->count() }}</span>
                </div>

                <div class="dev-group-pills" role="navigation" aria-label="Filter by group">
                    <a href="{{ route('developer.index', ['tab' => 'tenants', 'q' => $search, 'status' => $statusFilter, 'group' => 'all']) }}"
                       class="dev-group-pill {{ $groupFilter === 'all' ? 'is-active' : '' }}">All ({{ $allTenants->count() }})</a>
                    <a href="{{ route('developer.index', ['tab' => 'tenants', 'q' => $search, 'status' => $statusFilter, 'group' => 'independent']) }}"
                       class="dev-group-pill {{ $groupFilter === 'independent' ? 'is-active' : '' }}">Independent ({{ $independentCount }})</a>
                    @foreach($groups as $grp)
                        <a href="{{ route('developer.index', ['tab' => 'tenants', 'q' => $search, 'status' => $statusFilter, 'group' => (string) $grp->id]) }}"
                           class="dev-group-pill {{ $groupFilter === (string) $grp->id ? 'is-active' : '' }}">{{ $grp->name }} ({{ (int) ($groupedCounts[$grp->id] ?? 0) }})</a>
                    @endforeach
                </div>

                <form method="GET" action="{{ route('developer.index') }}" class="dev-filter-form">
                    <input type="hidden" name="tab" value="tenants">
                    <input type="hidden" name="group" value="{{ $groupFilter }}">
                    <div class="dev-filter-row">
                        <input name="q" class="form-control" value="{{ $search }}" placeholder="Search company, code, key...">
                        <select name="status" class="form-control">
                            <option value="all" @selected($statusFilter === 'all')>All status</option>
                            @foreach(['active', 'trial', 'grace', 'suspended', 'expired', 'unlicensed_legacy'] as $st)
                                <option value="{{ $st }}" @selected($statusFilter === $st)>{{ ucfirst(str_replace('_', ' ', $st)) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-secondary btn-sm">Go</button>
                    </div>
                </form>

                <div class="dev-tenant-list">
                    @forelse($groups as $grp)
                        @php $groupMembers = $groupedTenants->get($grp->id, collect()); @endphp
                        @if($groupMembers->isNotEmpty())
                            <div class="dev-dir-section">
                                <div class="dev-dir-heading">
                                    <span>{{ $grp->name }} · <code>{{ $grp->code }}</code></span>
                                    <span>{{ $groupMembers->count() }}</span>
                                </div>
                                @foreach($groupMembers as $t)
                                    @php $isSel = $selectedTenant && (int) $selectedTenant['id'] === (int) $t['id']; @endphp
                                    <a href="{{ route('developer.index', ['tab' => 'tenants', 'company' => $t['id'], 'q' => $search, 'status' => $statusFilter, 'group' => $groupFilter]) }}"
                                       class="dev-tenant-item {{ $isSel ? 'is-selected' : '' }}">
                                        <div class="dev-tenant-top">
                                            <span class="dev-tenant-name">{{ $t['label'] }}</span>
                                            <span class="dev-badge {{ $badgeClass($t['license']['status']) }}">{{ str_replace('_', ' ', $t['license']['status']) }}</span>
                                        </div>
                                        <div class="dev-tenant-meta">
                                            <span>{{ $t['license']['plan']['name'] ?? 'Legacy/Custom' }}</span>
                                            <span>·</span>
                                            <span>{{ $t['licensed_count'] }}/{{ $t['total_modules'] }} modules</span>
                                            <span>·</span>
                                            <span>{{ $t['usage']['users'] }} users</span>
                                        </div>
                                        <div class="dev-tenant-meta">
                                            <code>{{ $t['code'] }}</code>
                                            @if($t['license']['expires_at'])<span>· Exp {{ $t['license']['expires_at'] }}</span>@endif
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    @empty
                    @endforelse

                    @if($independentTenants->isNotEmpty())
                        <div class="dev-dir-section">
                            <div class="dev-dir-heading">
                                <span>Independent Companies</span>
                                <span>{{ $independentTenants->count() }}</span>
                            </div>
                            @foreach($independentTenants as $t)
                                @php $isSel = $selectedTenant && (int) $selectedTenant['id'] === (int) $t['id']; @endphp
                                <a href="{{ route('developer.index', ['tab' => 'tenants', 'company' => $t['id'], 'q' => $search, 'status' => $statusFilter, 'group' => $groupFilter]) }}"
                                   class="dev-tenant-item {{ $isSel ? 'is-selected' : '' }}">
                                    <div class="dev-tenant-top">
                                        <span class="dev-tenant-name">{{ $t['label'] }}</span>
                                        <span class="dev-badge {{ $badgeClass($t['license']['status']) }}">{{ str_replace('_', ' ', $t['license']['status']) }}</span>
                                    </div>
                                    <div class="dev-tenant-meta">
                                        <span>{{ $t['license']['plan']['name'] ?? 'Legacy/Custom' }}</span>
                                        <span>·</span>
                                        <span>{{ $t['licensed_count'] }}/{{ $t['total_modules'] }} modules</span>
                                        <span>·</span>
                                        <span>{{ $t['usage']['users'] }} users</span>
                                    </div>
                                    <div class="dev-tenant-meta">
                                        <code>{{ $t['code'] }}</code>
                                        <span>· Independent</span>
                                        @if($t['license']['expires_at'])<span>· Exp {{ $t['license']['expires_at'] }}</span>@endif
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    @endif

                    @if($tenants->isEmpty())
                        <p class="dev-muted">No matching companies found.</p>
                    @endif
                </div>
            </aside>

            {{-- Right Selected Company Workspace --}}
            @if($selectedTenant)
                @php
                    $selId = $selectedTenant['id'];
                    $lic = $selectedTenant['license'];
                    $usage = $selectedTenant['usage'];
                    $limits = $lic['limits'];
                @endphp
                <div class="dev-detail-stack">
                    {{-- Company Hero Header + Group Assignment --}}
                    <div class="dev-hero">
                        <div>
                            <h2>{{ $selectedTenant['label'] }} <code>{{ $selectedTenant['code'] }}</code></h2>
                            <div class="dev-hero-sub">
                                {{ $selectedTenant['legal_name'] }} · {{ $selectedTenant['industry_label'] }}
                                · {{ $selectedTenant['group_name'] ? 'Group: '.$selectedTenant['group_name'] : 'Independent Company' }}
                                · Plan: <strong>{{ $lic['plan']['name'] ?? ($lic['has_license'] ? 'Custom' : 'Unconstrained Legacy') }}</strong>
                            </div>
                        </div>
                        <div class="dev-hero-actions">
                            <span class="dev-badge {{ $badgeClass($lic['status']) }}">{{ strtoupper(str_replace('_', ' ', $lic['status'])) }}</span>
                            @if($selectedTenant['group_id'] || $eligibleGroups->isNotEmpty())
                                <form method="POST" action="{{ route('developer.tenants.group', $selId) }}" class="dev-hero-group-form">
                                    @csrf
                                    <select name="company_group_id" class="form-control form-control-sm" aria-label="Company group ownership">
                                        <option value="" @selected(!$selectedTenant['group_id'])>Independent Company</option>
                                        @foreach($eligibleGroups as $grp)
                                            <option value="{{ $grp->id }}" @selected((int) ($selectedTenant['group_id'] ?? 0) === (int) $grp->id)>Group: {{ $grp->name }} ({{ $grp->code }})</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn btn-secondary btn-sm">Move</button>
                                </form>
                            @else
                                <span class="dev-badge dev-badge-neutral" title="Isolated Independent Subscriber">Independent Subscriber · Isolated</span>
                            @endif
                            <form method="POST" action="{{ route('developer.tenants.lifecycle', $selId) }}" class="dev-inline">
                                @csrf
                                <input type="hidden" name="action" value="renew">
                                <input type="hidden" name="months" value="1">
                                <button type="submit" class="btn btn-primary btn-sm">+1 Month</button>
                            </form>
                            <form method="POST" action="{{ route('developer.tenants.lifecycle', $selId) }}" class="dev-inline">
                                @csrf
                                <input type="hidden" name="action" value="renew">
                                <input type="hidden" name="months" value="12">
                                <button type="submit" class="btn btn-primary btn-sm">+1 Year</button>
                            </form>
                            @if($lic['is_blocked'])
                                <form method="POST" action="{{ route('developer.tenants.lifecycle', $selId) }}" class="dev-inline">
                                    @csrf
                                    <input type="hidden" name="action" value="activate">
                                    <button type="submit" class="btn btn-success btn-sm">Activate</button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('developer.tenants.lifecycle', $selId) }}" class="dev-inline">
                                    @csrf
                                    <input type="hidden" name="action" value="suspend">
                                    <button type="submit" class="btn btn-danger btn-sm">Suspend</button>
                                </form>
                            @endif
                        </div>
                    </div>

                    @if($lic['banner_warning'])
                        <div class="alert alert-warning mb-0 py-2">{{ $lic['banner_warning'] }}</div>
                    @endif
                    @if($lic['is_blocked'] && $lic['block_reason'])
                        <div class="alert alert-danger mb-0 py-2">Blocked for non-developers: {{ $lic['block_reason'] }}</div>
                    @endif

                    {{-- License Contract & Plan Assignment --}}
                    <div class="dev-card">
                        <div class="dev-card-head">
                            <h2><i class="dripicons-lock" aria-hidden="true"></i> License Contract, Quotas &amp; AI Entitlements</h2>
                            @if($lic['license_key'])
                                <div class="dev-inline">
                                    <span class="dev-key-box" id="dev-license-key">{{ $lic['license_key'] }}</span>
                                    <button type="button" class="btn btn-secondary btn-sm" id="dev-copy-key">Copy</button>
                                    <form method="POST" action="{{ route('developer.tenants.lifecycle', $selId) }}" class="dev-inline">
                                        @csrf
                                        <input type="hidden" name="action" value="regenerate_key">
                                        <button type="submit" class="btn btn-secondary btn-sm">Rotate Key</button>
                                    </form>
                                </div>
                            @endif
                        </div>

                        <form method="POST" action="{{ route('developer.tenants.plan', $selId) }}" id="dev-plan-form">
                            @csrf
                            <div class="dev-form-grid">
                                <div class="dev-field">
                                    <label>Subscription Plan</label>
                                    <select name="saas_plan" id="dev-contract-plan" class="form-control">
                                        <option value="custom" @selected(!$lic['plan'])>Custom (Manual Modules)</option>
                                        @foreach($plans as $plan)
                                            <option value="{{ $plan->code }}" @selected(($lic['plan']['id'] ?? null) === $plan->id)>{{ $plan->name }} ({{ $plan->currency_code }} {{ number_format((float) $plan->price, 0) }}/{{ $plan->billing_cycle }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="dev-field">
                                    <label>Status</label>
                                    <select name="status" id="dev-contract-status" class="form-control">
                                        @foreach(\App\Services\Platform\LicenseService::STATUSES as $st)
                                            <option value="{{ $st }}" @selected(($lic['raw_status'] ?? 'active') === $st)>{{ ucfirst($st) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="dev-field">
                                    <label>Billing Cycle</label>
                                    <select name="billing_cycle" id="dev-contract-cycle" class="form-control">
                                        @foreach(\App\Services\Platform\LicenseService::CYCLES as $cycle)
                                            <option value="{{ $cycle }}" @selected(($lic['billing_cycle'] ?? 'monthly') === $cycle)>{{ ucfirst($cycle) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="dev-field">
                                    <label>Starts At</label>
                                    <input type="date" name="starts_at" id="dev-contract-starts" class="form-control" value="{{ $lic['starts_at'] ?? now()->toDateString() }}">
                                </div>
                                <div class="dev-field">
                                    <label>Expires At (blank = lifetime)</label>
                                    <input type="date" name="expires_at" id="dev-contract-expires" class="form-control" value="{{ $lic['expires_at'] }}">
                                </div>
                                <div class="dev-field">
                                    <label>Grace Ends At</label>
                                    <input type="date" name="grace_ends_at" id="dev-contract-grace" class="form-control" value="{{ $lic['grace_ends_at'] }}">
                                </div>
                            </div>

                            <div class="dev-quota-grid mt-2">
                                @foreach(['users' => 'Max Users', 'branches' => 'Max Branches', 'warehouses' => 'Max Warehouses', 'monthly_invoices' => 'Max Monthly Invoices'] as $qKey => $qLabel)
                                    @php $used = $usage[$qKey]; $max = $limits[$qKey]; $customMax = $lic['custom_limits'][$qKey] ?? null; @endphp
                                    <div class="dev-quota-box" data-quota-key="max_{{ $qKey }}" data-used="{{ $used }}">
                                        <div class="dev-quota-top">
                                            <span>{{ $qLabel }}</span>
                                            <span data-quota-readout>{{ $used }} / {{ $max ?? 'Unlimited' }}</span>
                                        </div>
                                        <progress class="dev-meter {{ $max ? '' : 'is-hidden' }}" data-quota-meter value="{{ $max ? min($used, $max) : 0 }}" max="{{ $max ?: 1 }}"></progress>
                                        <input type="number" min="0" name="max_{{ $qKey }}" class="form-control form-control-sm" data-quota-input value="{{ $customMax }}" placeholder="Override (effective: {{ $max ?? 'Unlimited' }})">
                                    </div>
                                @endforeach
                            </div>

                            @php
                                $aiLimits = $lic['ai_limits'] ?? [];
                                $customAi = $lic['custom_ai_limits'] ?? [];
                                $aiQuotas = [
                                    ['field' => 'ai_monthly_credits', 'key' => 'monthly_credits', 'usage_key' => 'ai_credits_used', 'label' => 'AI Monthly Credits'],
                                    ['field' => 'ai_monthly_media_pages', 'key' => 'monthly_media_pages', 'usage_key' => 'ai_media_pages_used', 'label' => 'AI Media Pages / Mo'],
                                    ['field' => 'ai_max_concurrent_runs', 'key' => 'max_concurrent_runs', 'usage_key' => 'ai_concurrent_runs', 'label' => 'AI Concurrent Runs'],
                                    ['field' => 'ai_daily_token_limit', 'key' => 'daily_token_limit', 'usage_key' => 'ai_daily_tokens_used', 'label' => 'AI Daily Token Limit'],
                                ];
                            @endphp
                            <div class="dev-quota-grid mt-2">
                                @foreach($aiQuotas as $aq)
                                    @php
                                        $aiUsed = (int) ($usage[$aq['usage_key']] ?? 0);
                                        $aiEff = $aiLimits[$aq['key']] ?? null;
                                        $aiCust = $customAi[$aq['key']] ?? null;
                                    @endphp
                                    <div class="dev-quota-box" data-quota-key="{{ $aq['field'] }}" data-used="{{ $aiUsed }}">
                                        <div class="dev-quota-top">
                                            <span>{{ $aq['label'] }}</span>
                                            <span data-quota-readout>{{ number_format($aiUsed) }} / {{ $aiEff === null ? 'Unlimited' : number_format((int) $aiEff) }}</span>
                                        </div>
                                        <progress class="dev-meter {{ ($aiEff !== null && $aiEff > 0) ? '' : 'is-hidden' }}" data-quota-meter value="{{ ($aiEff !== null && $aiEff > 0) ? min($aiUsed, $aiEff) : 0 }}" max="{{ ($aiEff !== null && $aiEff > 0) ? $aiEff : 1 }}"></progress>
                                        <input type="number" min="0" name="{{ $aq['field'] }}" class="form-control form-control-sm" data-quota-input value="{{ $aiCust }}" placeholder="Blank = inherit ({{ $aiEff === null ? 'Unlimited' : $aiEff }})">
                                    </div>
                                @endforeach
                                <div class="dev-quota-box" id="dev-ai-ro-box">
                                    <div class="dev-quota-top">
                                        <span>AI Execution Mode</span>
                                        <span id="dev-ai-ro-label">{{ ($aiLimits['read_only'] ?? true) ? 'Read-Only' : 'Read + Write' }}</span>
                                    </div>
                                    <select name="ai_read_only" id="dev-contract-ai-ro" class="form-control form-control-sm">
                                        @php $custRo = $customAi['read_only'] ?? null; @endphp
                                        <option value="" @selected($custRo === null)>Inherit from plan</option>
                                        <option value="1" @selected($custRo === true)>Force Read-Only AI</option>
                                        <option value="0" @selected($custRo === false)>Allow AI Write Actions</option>
                                    </select>
                                </div>
                            </div>

                            @php $allowedVerticals = $lic['allowed_verticals'] ?? null; @endphp
                            <div class="mt-2">
                                <input type="hidden" name="allowed_verticals_submitted" value="1">
                                <div class="dev-quota-top mb-1">
                                    <span>Licensed Industry Verticals (Leave unticked to allow all verticals)</span>
                                    <span class="dev-muted">{{ $allowedVerticals ? implode(', ', $allowedVerticals) : 'All Verticals Permitted' }}</span>
                                </div>
                                <div class="dev-company-ticks">
                                    @foreach($industries as $vKey => $vLabel)
                                        <label><input type="checkbox" name="allowed_verticals[]" value="{{ $vKey }}" @checked($allowedVerticals && in_array($vKey, $allowedVerticals, true))> {{ $vLabel }}</label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="dev-inline mt-2">
                                <input name="notes" class="form-control form-control-sm" value="{{ $lic['notes'] }}" placeholder="Contract / renewal notes">
                                <label class="mb-0 dev-muted"><input type="checkbox" name="keep_overrides" id="dev-keep-overrides" value="1"> Keep custom module overrides</label>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="dripicons-checkmark"></i> Save Plan, Quotas &amp; Modules</button>
                            </div>
                        </form>
                    </div>

                    {{-- Module Licensing Matrix --}}
                    <form method="POST" action="{{ route('developer.tenants.modules', $selId) }}" class="dev-card" id="dev-modules-form">
                        @csrf
                        <div class="dev-card-head">
                            <div>
                                <h2>
                                    <i class="dripicons-toggles" aria-hidden="true"></i>
                                    Module Licensing
                                    <span class="dev-badge dev-badge-primary" id="dev-mod-count-badge">{{ $selectedTenant['licensed_count'] }}/{{ $selectedTenant['total_modules'] }} licensed</span>
                                </h2>
                                <p class="dev-muted">Controls both navigation availability and server-side capability/API access across ERP and AI modules.</p>
                            </div>
                            <div class="dev-inline">
                                <button type="button" class="btn btn-secondary btn-sm" id="dev-modules-plan">Plan Defaults</button>
                                <button type="button" class="btn btn-secondary btn-sm" id="dev-modules-all">Select All {{ $stats['modules_total'] }}</button>
                                <button type="button" class="btn btn-secondary btn-sm" id="dev-modules-core">Core Only</button>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="dripicons-checkmark"></i> Save Module Licenses</button>
                            </div>
                        </div>

                        <div class="dev-mod-toolbar">
                            <input type="search" id="dev-mod-search" class="form-control dev-mod-search" placeholder="Search modules by name, key, or dependency...">
                            <div class="dev-mod-pills" role="group" aria-label="Filter modules by license state">
                                <button type="button" class="dev-mod-pill is-active" data-mod-filter="all">All ({{ $stats['modules_total'] }})</button>
                                <button type="button" class="dev-mod-pill" data-mod-filter="licensed">Active</button>
                                <button type="button" class="dev-mod-pill" data-mod-filter="locked">Locked</button>
                                <button type="button" class="dev-mod-pill" data-mod-filter="addon">Add-ons</button>
                                <button type="button" class="dev-mod-pill" data-mod-filter="ai">AI Layer</button>
                            </div>
                        </div>

                        <div class="dev-module-groups">
                            @foreach($moduleGroups as $groupKey => $items)
                                @php
                                    $groupActiveCount = $items->filter(fn ($m) => !empty(($lic['modules'][$m['key']]['licensed'] ?? false)))->count();
                                    $hasNonCore = $items->contains(fn ($m) => empty($m['is_core']));
                                @endphp
                                <div class="dev-module-group" data-mod-group="{{ $groupKey }}">
                                    <div class="dev-module-group-head">
                                        <div class="dev-module-group-title">{{ $moduleGroupLabels[$groupKey] ?? ucfirst($groupKey) }}</div>
                                        <div class="dev-group-actions">
                                            <span class="dev-badge dev-badge-neutral" data-group-count>{{ $groupActiveCount }}/{{ $items->count() }}</span>
                                            @if($hasNonCore)
                                                <button type="button" class="dev-group-toggle-btn" data-group-toggle="{{ $groupKey }}">Toggle Group</button>
                                            @endif
                                        </div>
                                    </div>
                                    @foreach($items as $mod)
                                        @php
                                            $mState = $lic['modules'][$mod['key']] ?? ['licensed' => false, 'source' => 'unlicensed', 'expires_at' => null];
                                            $isCore = $mod['is_core'];
                                            $checked = !empty($mState['licensed']);
                                            $src = $mState['source'];
                                            $hasExpiry = !empty($mState['expires_at']);
                                            $srcBadge = match ($src) {
                                                'core' => ['Core', 'dev-badge-neutral'],
                                                'plan' => ['Plan', 'dev-badge-primary'],
                                                'addon' => ['Add-on', 'dev-badge-active'],
                                                'revoked' => ['Revoked', 'dev-badge-blocked'],
                                                'addon_expired' => ['Expired', 'dev-badge-blocked'],
                                                'legacy' => ['Legacy', 'dev-badge-neutral'],
                                                default => ['Locked', 'dev-badge-neutral'],
                                            };
                                        @endphp
                                        <div class="dev-module-row {{ $checked ? 'is-licensed' : 'is-locked' }}"
                                             data-mod-row
                                             data-key="{{ $mod['key'] }}"
                                             data-group="{{ $groupKey }}"
                                             data-source="{{ $src }}"
                                             data-search="{{ strtolower($mod['name'].' '.$mod['key'].' '.implode(' ', $mod['dependencies'])) }}">
                                            <label class="dev-module-check">
                                                <span class="dev-switch">
                                                    <input type="checkbox"
                                                        name="modules[]"
                                                        value="{{ $mod['key'] }}"
                                                        class="dev-mod-cb"
                                                        data-key="{{ $mod['key'] }}"
                                                        data-deps="{{ implode(',', $mod['dependencies']) }}"
                                                        @checked($checked)
                                                        @disabled($isCore)>
                                                    <span class="dev-switch-track" aria-hidden="true"></span>
                                                </span>
                                                <span>
                                                    {{ $mod['name'] }}
                                                    <span class="dev-module-sub">
                                                        <code>{{ $mod['key'] }}</code>
                                                        @if($mod['dependencies']) · Req: {{ implode(', ', $mod['dependencies']) }}@endif
                                                    </span>
                                                </span>
                                            </label>
                                            <div class="dev-module-side">
                                                <span class="dev-badge {{ $srcBadge[1] }}" data-mod-badge>{{ $srcBadge[0] }}</span>
                                                @unless($isCore)
                                                    <button type="button"
                                                        class="dev-expiry-toggle {{ $hasExpiry ? 'has-expiry' : '' }}"
                                                        data-expiry-toggle
                                                        title="Set optional module expiry date">
                                                        {{ $hasExpiry ? 'Exp: '.$mState['expires_at'] : '+ Expiry' }}
                                                    </button>
                                                    <input type="date"
                                                        name="expiries[{{ $mod['key'] }}]"
                                                        class="form-control dev-module-expiry {{ $hasExpiry ? '' : 'is-hidden' }}"
                                                        value="{{ $mState['expires_at'] }}"
                                                        title="Optional add-on expiry date">
                                                @endunless
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                    </form>

                    {{-- Advanced: Screen Switches & Industry Preset (collapsed by default) --}}
                    <details class="dev-collapsible">
                        <summary><i class="dripicons-menu" aria-hidden="true"></i> Advanced: Screen &amp; Menu Route Switches ({{ $selectedTenant['menu_switches_off'] }} off)</summary>
                        <form method="POST" action="{{ route('developer.tenants.switches', $selId) }}" class="dev-card mt-2">
                            @csrf
                            <div class="dev-card-head">
                                <div>
                                    <h2><i class="dripicons-menu" aria-hidden="true"></i> Screen &amp; Menu Switches for {{ $selectedTenant['label'] }}</h2>
                                    <p class="dev-muted">Fine-grained UI route blocker on top of licensed modules. Unticked screens return HTTP 403 for non-developers.</p>
                                </div>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="dripicons-checkmark"></i> Save Screen Switches</button>
                            </div>
                            <div class="dev-section-grid">
                                @foreach($catalog as $section)
                                    @php $sectionOn = !in_array($section['key'], $off, true); @endphp
                                    <fieldset class="dev-section" data-section>
                                        <legend><label><input type="checkbox" name="on[]" value="{{ $section['key'] }}" data-section-toggle @checked($sectionOn)> {{ $section['label'] }}</label></legend>
                                        @foreach($section['items'] as $item)
                                            <label class="dev-item"><input type="checkbox" name="on[]" value="{{ $item['key'] }}" @checked(!in_array($item['key'], $off, true)) @disabled(!$sectionOn)> {{ $item['label'] }}</label>
                                        @endforeach
                                    </fieldset>
                                @endforeach
                            </div>
                        </form>
                    </details>

                    {{-- Strict Branch & Vertical Gating (#branch-gates) --}}
                    <div class="dev-card" id="branch-gates">
                        <div class="dev-card-head">
                            <div>
                                <h2><i class="dripicons-location" aria-hidden="true"></i> Branches, Vertical Locks &amp; Branch Capability Gates</h2>
                                <p class="dev-muted">Monotonically narrow access mode, vertical specialization, seat caps, and module access per physical branch.</p>
                            </div>
                            <form method="POST" action="{{ route('developer.tenants.branches.store', $selId) }}" class="dev-inline">
                                @csrf
                                <input name="code" class="form-control form-control-sm" placeholder="BR-02" required maxlength="50">
                                <input name="name" class="form-control form-control-sm" placeholder="Branch name" required maxlength="255">
                                <button type="submit" class="btn btn-primary btn-sm">+ Add Branch</button>
                            </form>
                        </div>

                        <div class="dev-table-wrap">
                            @foreach($branchUserMatrix['branches'] as $br)
                                <form id="dev-br-gate-{{ $br['id'] }}" method="POST" action="{{ route('developer.tenants.branches.gates', ['company' => $selId, 'branch' => $br['id']]) }}">@csrf</form>
                            @endforeach
                            <table class="table table-sm dev-table">
                                <thead>
                                    <tr>
                                        <th>Branch</th>
                                        <th>Mode &amp; Vertical Specialization</th>
                                        <th>Sub-Quotas</th>
                                        <th>Disabled Modules in Branch</th>
                                        <th>Save</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($branchUserMatrix['branches'] as $br)
                                        @php $fId = 'dev-br-gate-'.$br['id']; @endphp
                                        <tr>
                                            <td>
                                                <strong>{{ $br['name'] }}</strong><br>
                                                <code>{{ $br['code'] }}</code> ·
                                                <span class="dev-muted">{{ $br['users_count'] }} users · {{ $br['warehouses']->count() }} warehouses</span>
                                            </td>
                                            <td>
                                                <div class="dev-inline mb-1">
                                                    <select name="access_mode" form="{{ $fId }}" class="form-control form-control-sm" aria-label="Branch mode">
                                                        @foreach(\App\Services\Platform\EffectiveEntitlementService::BRANCH_MODES as $mode)
                                                            <option value="{{ $mode }}" @selected($br['access_mode'] === $mode)>{{ ucfirst(str_replace('_', ' ', $mode)) }}</option>
                                                        @endforeach
                                                    </select>
                                                    <select name="vertical_profile_key" form="{{ $fId }}" class="form-control form-control-sm" aria-label="Branch vertical">
                                                        <option value="">Inherit Company ({{ $selectedTenant['industry_label'] }})</option>
                                                        @foreach($industries as $vKey => $vLabel)
                                                            @if(!$allowedVerticals || in_array($vKey, $allowedVerticals, true))
                                                                <option value="{{ $vKey }}" @selected($br['vertical_profile_key'] === $vKey)>{{ $vLabel }}</option>
                                                            @endif
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <input name="vertical_subtype" form="{{ $fId }}" class="form-control form-control-sm" value="{{ $br['vertical_subtype'] }}" placeholder="Optional subtype (e.g. optical_retail, lens_manufacturing)">
                                            </td>
                                            <td>
                                                <div class="dev-inline">
                                                    <input type="number" min="0" name="max_users" form="{{ $fId }}" class="form-control form-control-sm" value="{{ $br['max_users'] }}" placeholder="Max Users">
                                                    <input type="number" min="0" name="max_warehouses" form="{{ $fId }}" class="form-control form-control-sm" value="{{ $br['max_warehouses'] }}" placeholder="Max WH">
                                                </div>
                                            </td>
                                            <td>
                                                <div class="dev-company-ticks">
                                                    @foreach(collect($moduleCatalog)->where('is_core', false)->take(12) as $mod)
                                                        @php $isBrDisabled = ($br['capability_overrides'][$mod['key']] ?? null) === 'disable'; @endphp
                                                        <label><input type="checkbox" name="disable_capabilities[]" form="{{ $fId }}" value="{{ $mod['key'] }}" @checked($isBrDisabled)> Block {{ $mod['name'] }}</label>
                                                    @endforeach
                                                </div>
                                            </td>
                                            <td>
                                                <button type="submit" form="{{ $fId }}" class="btn btn-secondary btn-sm">Apply Gate</button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- User x Branch x Role x AI Matrix (#user-matrix) --}}
                    <div class="dev-card" id="user-matrix">
                        <div class="dev-card-head">
                            <div>
                                <h2><i class="dripicons-user-group" aria-hidden="true"></i> User × Branch × Role × Warehouse Matrix</h2>
                                <p class="dev-muted">Strictly binds each user seat to authorized branches, branch-level role overrides, warehouse allow-lists, and AI mode.</p>
                            </div>
                        </div>

                        <div class="dev-table-wrap">
                            @foreach($branchUserMatrix['members'] as $mem)
                                <form id="dev-um-{{ $mem['id'] }}" method="POST" action="{{ route('developer.tenants.users.matrix', ['company' => $selId, 'user' => $mem['id']]) }}">@csrf</form>
                            @endforeach
                            <table class="table table-sm dev-table">
                                <thead>
                                    <tr>
                                        <th>User &amp; Company Seat</th>
                                        <th>AI Policy &amp; Verticals</th>
                                        <th>Branch Grants &amp; Role Overrides</th>
                                        <th>Save</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($branchUserMatrix['members'] as $mem)
                                        @php $uFormId = 'dev-um-'.$mem['id']; @endphp
                                        <tr>
                                            <td>
                                                <strong>{{ $mem['name'] }}</strong><br>
                                                <span class="dev-muted">{{ $mem['email'] }}</span>
                                                <div class="mt-1">
                                                    <label class="mb-0"><input type="checkbox" name="member_active" form="{{ $uFormId }}" value="1" @checked($mem['member_active'])> Active in Company</label>
                                                </div>
                                                <select name="seat_type" form="{{ $uFormId }}" class="form-control form-control-sm mt-1">
                                                    @foreach($seatTypes as $sKey => $sLabel)
                                                        <option value="{{ $sKey }}" @selected($mem['seat_type'] === $sKey)>{{ $sLabel }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <select name="ai_access_mode" form="{{ $uFormId }}" class="form-control form-control-sm mb-1">
                                                    @foreach(\App\Services\Platform\EffectiveEntitlementService::AI_MODES as $aiMode)
                                                        <option value="{{ $aiMode }}" @selected($mem['ai_access_mode'] === $aiMode)>AI: {{ ucfirst(str_replace('_', ' ', $aiMode)) }}</option>
                                                    @endforeach
                                                </select>
                                                <div class="dev-company-ticks">
                                                    @foreach($industries as $vKey => $vLabel)
                                                        <label><input type="checkbox" name="allowed_verticals[]" form="{{ $uFormId }}" value="{{ $vKey }}" @checked($mem['allowed_verticals'] && in_array($vKey, $mem['allowed_verticals'], true))> {{ $vLabel }}</label>
                                                    @endforeach
                                                </div>
                                            </td>
                                            <td>
                                                @foreach($branchUserMatrix['branches'] as $br)
                                                    @php $cub = $mem['branches'][$br['id']] ?? null; @endphp
                                                    <div class="dev-inline mb-1">
                                                        <label class="mb-0"><input type="checkbox" name="branches[{{ $br['id'] }}][assigned]" form="{{ $uFormId }}" value="1" @checked($cub !== null)> <strong>{{ $br['code'] }}</strong></label>
                                                        <label class="mb-0"><input type="checkbox" name="branches[{{ $br['id'] }}][is_active]" form="{{ $uFormId }}" value="1" @checked($cub ? $cub['is_active'] : true)> On</label>
                                                        <select name="branches[{{ $br['id'] }}][role_id_override]" form="{{ $uFormId }}" class="form-control form-control-sm">
                                                            <option value="">Role: Default</option>
                                                            @foreach($roles as $r)
                                                                <option value="{{ $r->id }}" @selected($cub && (int) ($cub['role_id_override'] ?? 0) === (int) $r->id)>{{ $r->name ?? ('Role #'.$r->id) }}</option>
                                                            @endforeach
                                                        </select>
                                                    </div>
                                                @endforeach
                                            </td>
                                            <td>
                                                <button type="submit" form="{{ $uFormId }}" class="btn btn-primary btn-sm">Save Matrix</button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="dev-muted">No non-developer seats assigned to this company yet.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- TAB 2: SAAS PLANS --}}
    @if($tab === 'plans')
        <details class="dev-collapsible">
            <summary>+ Create Custom SaaS License Plan</summary>
            <form method="POST" action="{{ route('developer.plans.store') }}" class="dev-card mt-2">
                @csrf
                <div class="dev-form-grid">
                    <div class="dev-field"><label>Plan Name *</label><input name="name" class="form-control" required placeholder="Opticals Lab Pro"></div>
                    <div class="dev-field"><label>Plan Code</label><input name="code" class="form-control" placeholder="opticals_lab_pro"></div>
                    <div class="dev-field">
                        <label>Billing Cycle</label>
                        <select name="billing_cycle" class="form-control">
                            @foreach(\App\Services\Platform\LicenseService::CYCLES as $cycle)
                                <option value="{{ $cycle }}">{{ ucfirst($cycle) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="dev-field"><label>Price</label><input type="number" step="0.01" min="0" name="price" class="form-control" value="4999"></div>
                    <div class="dev-field"><label>Currency</label><input name="currency_code" class="form-control" value="INR" maxlength="10"></div>
                    <div class="dev-field"><label>Trial Days</label><input type="number" min="0" name="trial_days" class="form-control" value="14"></div>
                    <div class="dev-field"><label>Grace Days</label><input type="number" min="0" name="grace_days" class="form-control" value="7"></div>
                    <div class="dev-field"><label>Max Users (blank/0 = ∞)</label><input type="number" min="0" name="max_users" class="form-control"></div>
                    <div class="dev-field"><label>Max Branches</label><input type="number" min="0" name="max_branches" class="form-control"></div>
                    <div class="dev-field"><label>Max Warehouses</label><input type="number" min="0" name="max_warehouses" class="form-control"></div>
                    <div class="dev-field"><label>Max Monthly Invoices</label><input type="number" min="0" name="max_monthly_invoices" class="form-control"></div>
                    <div class="dev-field"><label>AI Credits/Mo (blank = ∞)</label><input type="number" min="0" name="ai_monthly_credits" class="form-control" value="5000"></div>
                    <div class="dev-field"><label>AI Media Pages/Mo</label><input type="number" min="0" name="ai_monthly_media_pages" class="form-control" value="25"></div>
                    <div class="dev-field"><label>AI Concurrent Runs</label><input type="number" min="0" name="ai_max_concurrent_runs" class="form-control" value="2"></div>
                    <div class="dev-field"><label>AI Daily Tokens (blank = ∞)</label><input type="number" min="0" name="ai_daily_token_limit" class="form-control" value="100000"></div>
                    <div class="dev-field">
                        <label>AI Write Mode</label>
                        <select name="ai_read_only" class="form-control">
                            <option value="1" selected>Read-Only AI (Default)</option>
                            <option value="0">Allow AI Write Actions</option>
                        </select>
                    </div>
                    <div class="dev-field"><label>Description</label><input name="description" class="form-control"></div>
                </div>
                <div class="dev-plan-checkgrid">
                    @foreach($moduleCatalog as $mod)
                        <label>
                            <input type="checkbox" name="modules[]" value="{{ $mod['key'] }}" @checked($mod['is_core']) @disabled($mod['is_core'])>
                            {{ $mod['name'] }}
                        </label>
                    @endforeach
                </div>
                <div><button type="submit" class="btn btn-primary btn-sm">Create SaaS Plan</button></div>
            </form>
        </details>

        <div class="dev-plans-grid">
            @foreach($plans as $plan)
                @php $subs = (int) ($planSubscriberCounts[$plan->id] ?? 0); @endphp
                <form method="POST" action="{{ route('developer.plans.update', $plan->id) }}" class="dev-card">
                    @csrf
                    <div class="dev-card-head">
                        <div>
                            <h2>{{ $plan->name }} <code>{{ $plan->code }}</code></h2>
                            <p class="dev-muted">{{ $subs }} active tenant(s) · {{ count($plan->modules_json ?? []) }}/{{ $stats['modules_total'] }} modules</p>
                        </div>
                        <span class="dev-badge {{ $plan->is_active ? 'dev-badge-active' : 'dev-badge-neutral' }}">{{ $plan->is_active ? 'Active' : 'Archived' }}</span>
                    </div>
                    <div class="dev-form-grid">
                        <div class="dev-field"><label>Name</label><input name="name" class="form-control" value="{{ $plan->name }}" required></div>
                        <div class="dev-field">
                            <label>Cycle</label>
                            <select name="billing_cycle" class="form-control">
                                @foreach(\App\Services\Platform\LicenseService::CYCLES as $cycle)
                                    <option value="{{ $cycle }}" @selected($plan->billing_cycle === $cycle)>{{ ucfirst($cycle) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="dev-field"><label>Price ({{ $plan->currency_code }})</label><input type="number" step="0.01" min="0" name="price" class="form-control" value="{{ $plan->price }}"></div>
                        <div class="dev-field"><label>Grace Days</label><input type="number" min="0" name="grace_days" class="form-control" value="{{ $plan->grace_days }}"></div>
                        <div class="dev-field"><label>Max Users</label><input type="number" min="0" name="max_users" class="form-control" value="{{ $plan->max_users }}" placeholder="∞"></div>
                        <div class="dev-field"><label>Max Branches</label><input type="number" min="0" name="max_branches" class="form-control" value="{{ $plan->max_branches }}" placeholder="∞"></div>
                        <div class="dev-field"><label>Max Warehouses</label><input type="number" min="0" name="max_warehouses" class="form-control" value="{{ $plan->max_warehouses }}" placeholder="∞"></div>
                        <div class="dev-field"><label>Max Invoices/Mo</label><input type="number" min="0" name="max_monthly_invoices" class="form-control" value="{{ $plan->max_monthly_invoices }}" placeholder="∞"></div>
                        <div class="dev-field"><label>AI Credits/Mo</label><input type="number" min="0" name="ai_monthly_credits" class="form-control" value="{{ $plan->ai_monthly_credits }}" placeholder="∞"></div>
                        <div class="dev-field"><label>AI Media Pages/Mo</label><input type="number" min="0" name="ai_monthly_media_pages" class="form-control" value="{{ $plan->ai_monthly_media_pages }}" placeholder="∞"></div>
                        <div class="dev-field"><label>AI Concurrent Runs</label><input type="number" min="0" name="ai_max_concurrent_runs" class="form-control" value="{{ $plan->ai_max_concurrent_runs }}" placeholder="∞"></div>
                        <div class="dev-field"><label>AI Daily Tokens</label><input type="number" min="0" name="ai_daily_token_limit" class="form-control" value="{{ $plan->ai_daily_token_limit }}" placeholder="∞"></div>
                        <div class="dev-field">
                            <label>AI Write Mode</label>
                            <select name="ai_read_only" class="form-control">
                                <option value="1" @selected((bool) $plan->ai_read_only)>Read-Only AI</option>
                                <option value="0" @selected(!(bool) $plan->ai_read_only)>Read + Write</option>
                            </select>
                        </div>
                    </div>
                    <div class="dev-plan-checkgrid">
                        @foreach($moduleCatalog as $mod)
                            <label>
                                <input type="checkbox" name="modules[]" value="{{ $mod['key'] }}" @checked($mod['is_core'] || in_array($mod['key'], $plan->modules_json ?? [], true)) @disabled($mod['is_core'])>
                                {{ $mod['name'] }}
                            </label>
                        @endforeach
                    </div>
                    <div class="dev-inline">
                        <button type="submit" class="btn btn-primary btn-sm">Save Plan</button>
                    </div>
                </form>
            @endforeach
        </div>
    @endif

    {{-- TAB 3: ADMIN LOGINS & PENDING ACTIVATIONS --}}
    @if($tab === 'admins')
        @if($pendingUsers->isNotEmpty())
            <div class="dev-card mb-3">
                <div class="dev-card-head">
                    <h2><i class="dripicons-user-id" aria-hidden="true"></i> Pending Self-Registered User Activations ({{ $pendingUsers->count() }})</h2>
                    <span class="dev-badge dev-badge-warning">Requires Explicit Company &amp; Branch Binding</span>
                </div>
                <div class="dev-table-wrap">
                    @foreach($pendingUsers as $pu)
                        <form id="dev-pending-{{ $pu->id }}" method="POST" action="{{ route('developer.activations.approve', $pu->id) }}">@csrf</form>
                    @endforeach
                    <table class="table table-sm dev-table">
                        <thead><tr><th>User &amp; Registration Company</th><th>Bind to Company &amp; Branch</th><th>Seat &amp; Role</th><th>Action</th></tr></thead>
                        <tbody>
                        @foreach($pendingUsers as $pu)
                            @php $pId = 'dev-pending-'.$pu->id; @endphp
                            <tr>
                                <td>
                                    <strong>{{ $pu->name }}</strong> ({{ $pu->email }})<br>
                                    <span class="dev-muted">Requested Company: {{ $pu->company_name ?: 'Not specified' }}</span>
                                </td>
                                <td>
                                    <select name="company_id" form="{{ $pId }}" class="form-control form-control-sm mb-1" required>
                                        @foreach($allTenants as $t)
                                            <option value="{{ $t['id'] }}" @selected($selectedTenant && (int) $selectedTenant['id'] === (int) $t['id'])>{{ $t['label'] }} ({{ $t['group_name'] ?? 'Independent' }})</option>
                                        @endforeach
                                    </select>
                                    @if($branchUserMatrix['branches']->isNotEmpty())
                                        <div class="dev-company-ticks">
                                            @foreach($branchUserMatrix['branches'] as $br)
                                                <label><input type="checkbox" name="branch_ids[]" form="{{ $pId }}" value="{{ $br['id'] }}" checked> {{ $br['code'] }}</label>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    <select name="seat_type" form="{{ $pId }}" class="form-control form-control-sm mb-1">
                                        @foreach($seatTypes as $sKey => $sLabel)
                                            <option value="{{ $sKey }}" @selected($sKey === 'tenant_admin')>{{ $sLabel }}</option>
                                        @endforeach
                                    </select>
                                    <select name="role_id" form="{{ $pId }}" class="form-control form-control-sm">
                                        <option value="">Keep Registered Role</option>
                                        @foreach($roles as $r)
                                            <option value="{{ $r->id }}" @selected((int) $pu->role_id === (int) $r->id)>{{ $r->name ?? ('Role #'.$r->id) }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    <button type="submit" form="{{ $pId }}" class="btn btn-primary btn-sm">Approve &amp; Bind</button>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="dev-card">
            <div class="dev-card-head">
                <div>
                    <h2><i class="dripicons-user-group" aria-hidden="true"></i> Tenant Admin Logins</h2>
                    <p class="dev-muted">Shows self-registered customer admins (Trial or Razorpay Paid) and manually created admins assigned to companies or groups.</p>
                </div>
                <span class="dev-badge dev-badge-neutral">Cross-Subscriber Assignment Strictly Blocked</span>
            </div>
            <form method="POST" action="{{ route('developer.admins.store') }}" class="dev-add-admin" data-admin-assign-form>
                @csrf
                <div class="dev-field"><label>Name *</label><input name="name" class="form-control" value="{{ old('name') }}" required maxlength="255"></div>
                <div class="dev-field"><label>Email (login) *</label><input name="email" type="email" class="form-control" value="{{ old('email') }}" required maxlength="255"></div>
                <div class="dev-field"><label>Password (8+) *</label><input name="password" type="password" class="form-control" required minlength="8" maxlength="100" autocomplete="new-password"></div>
                <div class="dev-admin-assign-wrap">
                    @if($groups->isNotEmpty())
                        <div class="dev-group-ticks" role="group" aria-label="Company Groups">
                            <span class="dev-muted">Groups:</span>
                            @foreach($groups as $g)
                                <label><input type="checkbox" name="group_ids[]" value="{{ $g->id }}" data-group-tick="{{ $g->id }}" @checked(in_array($g->id, old('group_ids', [])))> {{ $g->name }}</label>
                            @endforeach
                        </div>
                    @endif
                    <div class="dev-company-ticks" role="group" aria-label="Companies">
                        @foreach($allTenants as $t)
                            <label><input type="checkbox" name="company_ids[]" value="{{ $t['id'] }}" data-company-group="{{ $t['group_id'] ?? '' }}" @checked(in_array($t['id'], old('company_ids', [$selectedTenant['id'] ?? 0])))> {{ $t['label'] }}</label>
                        @endforeach
                    </div>
                </div>
                <button class="btn btn-primary btn-sm"><i class="dripicons-plus"></i> Add Admin</button>
            </form>
            <div class="dev-table-wrap">
                <table class="table dev-table">
                    <thead><tr><th>Admin</th><th>Assigned Tenants &amp; Groups</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    @forelse($admins as $admin)
                        @php
                            $mine = $memberships[$admin->id] ?? [];
                            $myGroups = $groupMemberships[$admin->id] ?? [];
                            $reg = $adminRegistrations->get($admin->id);
                        @endphp
                        <tr>
                            <td>
                                <strong>{{ $admin->name }}</strong><br>
                                <span class="dev-muted">{{ $admin->email }}</span>
                                <div class="dev-admin-meta">
                                    @if($reg)
                                        @if($reg->payment_gateway === 'free_trial')
                                            <span class="dev-badge dev-badge-trial">Self-Registered · Trial</span>
                                        @else
                                            <span class="dev-badge dev-badge-active">Self-Registered · Razorpay Paid</span>
                                        @endif
                                        <span class="dev-badge dev-badge-neutral">{{ $industries[$reg->industry] ?? ucfirst($reg->industry) }}</span>
                                        @if($reg->plan)
                                            <span class="dev-badge dev-badge-primary">{{ $reg->plan->name }}</span>
                                        @endif
                                    @else
                                        <span class="dev-badge dev-badge-neutral">Manual Admin</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('developer.admins.companies', $admin->id) }}" class="dev-admin-assign-wrap" data-admin-assign-form>
                                    @csrf
                                    @if($groups->isNotEmpty())
                                        <div class="dev-group-ticks" role="group" aria-label="Groups for {{ $admin->name }}">
                                            <span class="dev-muted">Groups:</span>
                                            @foreach($groups as $g)
                                                <label><input type="checkbox" name="group_ids[]" value="{{ $g->id }}" data-group-tick="{{ $g->id }}" @checked(in_array((int) $g->id, $myGroups, true))> {{ $g->name }}</label>
                                            @endforeach
                                        </div>
                                    @endif
                                    <div class="dev-inline">
                                        <div class="dev-company-ticks">
                                            @foreach($allTenants as $t)
                                                <label title="{{ $t['industry_label'] }} · {{ $t['license']['plan']['name'] ?? 'Custom' }}">
                                                    <input type="checkbox" name="company_ids[]" value="{{ $t['id'] }}" data-company-group="{{ $t['group_id'] ?? '' }}" @checked(in_array((int) $t['id'], $mine, true))>
                                                    {{ $t['label'] }}
                                                </label>
                                            @endforeach
                                        </div>
                                        <button class="btn btn-secondary btn-sm">Save</button>
                                    </div>
                                </form>
                            </td>
                            <td><span class="dev-badge {{ $admin->is_active ? 'dev-badge-active' : 'dev-badge-blocked' }}">{{ $admin->is_active ? 'Active' : 'Blocked' }}</span></td>
                            <td>
                                <div class="dev-admin-actions">
                                    <form method="POST" action="{{ route('developer.admins.password', $admin->id) }}" class="dev-inline">
                                        @csrf
                                        <input name="password" type="password" class="form-control form-control-sm" placeholder="New password" minlength="8" maxlength="100" required autocomplete="new-password">
                                        <button class="btn btn-secondary btn-sm">Set</button>
                                    </form>
                                    <div class="dev-inline">
                                        <form method="POST" action="{{ route('developer.admins.status', $admin->id) }}" class="dev-inline">
                                            @csrf
                                            <button class="btn btn-sm {{ $admin->is_active ? 'btn-danger' : 'btn-primary' }}">{{ $admin->is_active ? 'Block' : 'Activate' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('developer.admins.destroy', $admin->id) }}" class="dev-inline" data-confirm="Delete admin login {{ $admin->name }} ({{ $admin->email }})? They will no longer be able to sign in.">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                        </form>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="dev-muted">No admin logins yet. Add one above.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- TAB 4: MODULE CATALOG REFERENCE --}}
    @if($tab === 'modules')
        <div class="dev-card">
            <div class="dev-card-head">
                <h2><i class="dripicons-view-thumb" aria-hidden="true"></i> Complete ERP &amp; AI Module Catalog ({{ count($moduleCatalog) }} Capabilities)</h2>
                <span class="dev-muted">Single-DB Multi-Company SaaS (`company_id` scoped) · Profiles are capability presets</span>
            </div>
            <div class="dev-table-wrap">
                <table class="table dev-table">
                    <thead><tr><th>Module Key</th><th>Name</th><th>Domain</th><th>Tier</th><th>Dependencies</th><th>Industry Presets</th></tr></thead>
                    <tbody>
                    @foreach($moduleCatalog as $mod)
                        <tr>
                            <td><code>{{ $mod['key'] }}</code></td>
                            <td><strong>{{ $mod['name'] }}</strong></td>
                            <td>{{ $mod['group_label'] }}</td>
                            <td>
                                @if($mod['is_core'])
                                    <span class="dev-badge dev-badge-active">Core (Included)</span>
                                @elseif($mod['is_switchable'])
                                    <span class="dev-badge dev-badge-trial">Licensable · Switchable</span>
                                @else
                                    <span class="dev-badge dev-badge-primary">Licensable Add-on</span>
                                @endif
                            </td>
                            <td>{{ $mod['dependencies'] ? implode(', ', $mod['dependencies']) : '—' }}</td>
                            <td>{{ $mod['profiles'] ? implode(', ', $mod['profiles']) : 'Manual / Plan' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- TAB 5: LICENSE AUDIT LOG --}}
    @if($tab === 'audits')
        <div class="dev-card">
            <h2><i class="dripicons-document" aria-hidden="true"></i> Licensing, Group &amp; Lifecycle Audit Log</h2>
            <div class="dev-table-wrap">
                <table class="table dev-table">
                    <thead><tr><th>Timestamp</th><th>Tenant / Scope</th><th>Action</th><th>Summary</th><th>Actor</th></tr></thead>
                    <tbody>
                    @forelse($audits as $audit)
                        <tr>
                            <td>{{ $audit->created_at?->format('Y-m-d H:i:s') }}</td>
                            <td>{{ $audit->company_id ? ($companyNames[$audit->company_id] ?? '#'.$audit->company_id) : 'Platform Plan' }}</td>
                            <td><span class="dev-badge dev-badge-neutral">{{ $audit->action }}</span></td>
                            <td>{{ $audit->summary }}</td>
                            <td>{{ $audit->actor_id ? ($actorNames[$audit->actor_id] ?? '#'.$audit->actor_id) : 'System' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="dev-muted">No licensing audit events recorded yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    var plansCatalog = @json($plans->keyBy('code'));

    function addDaysIso(dateStr, days) {
        if (!dateStr) return '';
        var d = new Date(dateStr + 'T00:00:00Z');
        if (isNaN(d.getTime())) return '';
        d.setUTCDate(d.getUTCDate() + days);
        return d.toISOString().slice(0, 10);
    }
    function addMonthsIso(dateStr, months) {
        if (!dateStr) return '';
        var d = new Date(dateStr + 'T00:00:00Z');
        if (isNaN(d.getTime())) return '';
        d.setUTCMonth(d.getUTCMonth() + months);
        return d.toISOString().slice(0, 10);
    }
    function computeDates(cycle, startsAt, trialDays, graceDays) {
        if (!startsAt) startsAt = new Date().toISOString().slice(0, 10);
        if (cycle === 'lifetime' || cycle === 'custom') {
            return { startsAt: startsAt, expiresAt: '', graceEndsAt: '' };
        }
        var exp = '';
        if (cycle === 'trial') {
            exp = addDaysIso(startsAt, Math.max(1, parseInt(trialDays || 14, 10)));
        } else if (cycle === 'yearly') {
            exp = addMonthsIso(startsAt, 12);
        } else {
            exp = addMonthsIso(startsAt, 1);
        }
        var grace = exp ? addDaysIso(exp, Math.max(0, parseInt(graceDays || 7, 10))) : '';
        return { startsAt: startsAt, expiresAt: exp, graceEndsAt: grace };
    }

    var themeBtn = document.getElementById('dev-theme-toggle');
    if (themeBtn) {
        themeBtn.addEventListener('click', function () {
            var isDark = document.body.classList.toggle('dark-mode');
            document.cookie = 'theme=' + (isDark ? 'dark' : 'light') + '; path=/; max-age=31536000';
        });
    }
    document.querySelectorAll('[data-section-toggle]').forEach(function (toggle) {
        toggle.addEventListener('change', function () {
            toggle.closest('[data-section]').querySelectorAll('.dev-item input').forEach(function (box) { box.disabled = !toggle.checked; });
        });
    });

    document.querySelectorAll('form[data-confirm]').forEach(function (frm) {
        frm.addEventListener('submit', function (e) {
            if (!window.confirm(frm.getAttribute('data-confirm'))) {
                e.preventDefault();
            }
        });
    });

    var copyBtn = document.getElementById('dev-copy-key');
    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            var keyEl = document.getElementById('dev-license-key');
            if (keyEl && navigator.clipboard) {
                navigator.clipboard.writeText(keyEl.textContent.trim());
                copyBtn.textContent = 'Copied';
                setTimeout(function () { copyBtn.textContent = 'Copy'; }, 1500);
            }
        });
    }

    // Provision New Company form: auto-sync cycle & expiry from selected SaaS Plan.
    var newPlanSel = document.getElementById('dev-new-plan');
    var newCycleSel = document.getElementById('dev-new-cycle');
    var newExpInput = document.getElementById('dev-new-expires');
    if (newPlanSel && newCycleSel && newExpInput) {
        function syncNewTenantPlan() {
            var plan = plansCatalog[newPlanSel.value];
            if (!plan) return;
            var cycle = newCycleSel.value || plan.billing_cycle || 'monthly';
            if (!newCycleSel.dataset.touched) {
                newCycleSel.value = plan.billing_cycle || 'monthly';
                cycle = newCycleSel.value;
            }
            var dates = computeDates(cycle, new Date().toISOString().slice(0, 10), plan.trial_days, plan.grace_days);
            newExpInput.value = dates.expiresAt;
        }
        newPlanSel.addEventListener('change', function () {
            delete newCycleSel.dataset.touched;
            syncNewTenantPlan();
        });
        newCycleSel.addEventListener('change', function () {
            newCycleSel.dataset.touched = '1';
            syncNewTenantPlan();
        });
        syncNewTenantPlan();
    }

    // Module Licensing UI & Live Contract Sync.
    var modForm = document.getElementById('dev-modules-form');
    var modBoxes = modForm ? Array.prototype.slice.call(modForm.querySelectorAll('.dev-mod-cb')) : [];
    var modByKey = {};
    modBoxes.forEach(function (b) { modByKey[b.dataset.key] = b; });

    function refreshModuleUI() {
        if (!modForm) return;
        var activeTotal = 0;
        modBoxes.forEach(function (box) {
            var row = box.closest('[data-mod-row]');
            if (box.checked) activeTotal++;
            if (row) {
                row.classList.toggle('is-licensed', box.checked);
                row.classList.toggle('is-locked', !box.checked);
                var badge = row.querySelector('[data-mod-badge]');
                if (badge && !box.disabled) {
                    if (!box.checked) {
                        badge.textContent = 'Locked';
                        badge.className = 'dev-badge dev-badge-neutral';
                    } else if (badge.textContent === 'Locked' || badge.textContent === 'Revoked') {
                        badge.textContent = 'Licensed';
                        badge.className = 'dev-badge dev-badge-active';
                    }
                }
            }
        });
        var countBadge = document.getElementById('dev-mod-count-badge');
        if (countBadge) {
            countBadge.textContent = activeTotal + '/' + modBoxes.length + ' licensed';
        }
        modForm.querySelectorAll('[data-mod-group]').forEach(function (grp) {
            var cbs = grp.querySelectorAll('.dev-mod-cb');
            var on = 0;
            cbs.forEach(function (c) { if (c.checked) on++; });
            var counter = grp.querySelector('[data-group-count]');
            if (counter) counter.textContent = on + '/' + cbs.length;
        });
        applyModuleFilters();
    }

    var activeModFilter = 'all';
    function applyModuleFilters() {
        if (!modForm) return;
        var searchInput = document.getElementById('dev-mod-search');
        var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
        modForm.querySelectorAll('[data-mod-group]').forEach(function (grp) {
            var visibleRows = 0;
            grp.querySelectorAll('[data-mod-row]').forEach(function (row) {
                var cb = row.querySelector('.dev-mod-cb');
                var isChecked = cb ? cb.checked : false;
                var src = row.dataset.source || '';
                var matchesFilter = activeModFilter === 'all'
                    || (activeModFilter === 'licensed' && isChecked)
                    || (activeModFilter === 'locked' && !isChecked)
                    || (activeModFilter === 'addon' && (src === 'addon' || src === 'addon_expired'))
                    || (activeModFilter === 'ai' && row.dataset.group === 'ai');
                var matchesSearch = !q || (row.dataset.search || '').indexOf(q) !== -1;
                var show = matchesFilter && matchesSearch;
                row.classList.toggle('is-hidden', !show);
                if (show) visibleRows++;
            });
            grp.classList.toggle('is-hidden', visibleRows === 0);
        });
    }

    function applyPlanModulesToMatrix(planCode, badgeMode) {
        if (!modForm) return;
        var plan = plansCatalog[planCode];
        var allowed = {};
        if (plan && Array.isArray(plan.modules_json)) {
            plan.modules_json.forEach(function (k) { allowed[k] = true; });
        }
        modBoxes.forEach(function (box) {
            if (box.disabled) return;
            box.checked = !!allowed[box.dataset.key];
            var row = box.closest('[data-mod-row]');
            var badge = row ? row.querySelector('[data-mod-badge]') : null;
            if (badge && badgeMode) {
                badge.textContent = box.checked ? 'Plan' : 'Locked';
                badge.className = 'dev-badge ' + (box.checked ? 'dev-badge-primary' : 'dev-badge-neutral');
            }
        });
        refreshModuleUI();
    }

    if (modForm) {
        function checkDeps(box) {
            if (!box.checked || !box.dataset.deps) return;
            box.dataset.deps.split(',').forEach(function (dep) {
                if (modByKey[dep] && !modByKey[dep].checked) {
                    modByKey[dep].checked = true;
                    checkDeps(modByKey[dep]);
                }
            });
        }
        modBoxes.forEach(function (box) {
            box.addEventListener('change', function () {
                checkDeps(box);
                refreshModuleUI();
            });
        });

        var allBtn = document.getElementById('dev-modules-all');
        if (allBtn) allBtn.addEventListener('click', function () { modBoxes.forEach(function (b) { b.checked = true; }); refreshModuleUI(); });
        var coreBtn = document.getElementById('dev-modules-core');
        if (coreBtn) coreBtn.addEventListener('click', function () { modBoxes.forEach(function (b) { if (!b.disabled) b.checked = false; }); refreshModuleUI(); });
        var planDefBtn = document.getElementById('dev-modules-plan');
        if (planDefBtn) {
            planDefBtn.addEventListener('click', function () {
                var planSel = document.getElementById('dev-contract-plan');
                if (planSel && planSel.value !== 'custom') {
                    applyPlanModulesToMatrix(planSel.value, true);
                }
            });
        }

        modForm.querySelectorAll('[data-group-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var grp = btn.closest('[data-mod-group]');
                var cbs = Array.prototype.slice.call(grp.querySelectorAll('.dev-mod-cb')).filter(function (c) { return !c.disabled; });
                var anyUnchecked = cbs.some(function (c) { return !c.checked; });
                cbs.forEach(function (c) {
                    c.checked = anyUnchecked;
                    if (anyUnchecked) checkDeps(c);
                });
                refreshModuleUI();
            });
        });

        modForm.querySelectorAll('[data-expiry-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = btn.parentElement.querySelector('.dev-module-expiry');
                if (input) {
                    input.classList.toggle('is-hidden');
                    if (!input.classList.contains('is-hidden')) input.focus();
                }
            });
        });
        modForm.querySelectorAll('.dev-module-expiry').forEach(function (input) {
            input.addEventListener('change', function () {
                var btn = input.parentElement.querySelector('[data-expiry-toggle]');
                if (btn) {
                    btn.textContent = input.value ? ('Exp: ' + input.value) : '+ Expiry';
                    btn.classList.toggle('has-expiry', !!input.value);
                }
            });
        });

        var searchEl = document.getElementById('dev-mod-search');
        if (searchEl) searchEl.addEventListener('input', applyModuleFilters);
        modForm.querySelectorAll('[data-mod-filter]').forEach(function (pill) {
            pill.addEventListener('click', function () {
                activeModFilter = pill.dataset.modFilter || 'all';
                modForm.querySelectorAll('[data-mod-filter]').forEach(function (p) { p.classList.toggle('is-active', p === pill); });
                applyModuleFilters();
            });
        });
    }

    // Selected Tenant Contract Form: reactive auto-assignment of Cycle, Status, Dates, Quotas, AI Entitlements & Modules.
    var planForm = document.getElementById('dev-plan-form');
    if (planForm) {
        var cPlan = document.getElementById('dev-contract-plan');
        var cStatus = document.getElementById('dev-contract-status');
        var cCycle = document.getElementById('dev-contract-cycle');
        var cStarts = document.getElementById('dev-contract-starts');
        var cExpires = document.getElementById('dev-contract-expires');
        var cGrace = document.getElementById('dev-contract-grace');
        var cAiRo = document.getElementById('dev-contract-ai-ro');
        var cAiRoLabel = document.getElementById('dev-ai-ro-label');
        var keepOverrides = document.getElementById('dev-keep-overrides');

        var quotaMap = {
            max_users: 'max_users',
            max_branches: 'max_branches',
            max_warehouses: 'max_warehouses',
            max_monthly_invoices: 'max_monthly_invoices',
            ai_monthly_credits: 'ai_monthly_credits',
            ai_monthly_media_pages: 'ai_monthly_media_pages',
            ai_max_concurrent_runs: 'ai_max_concurrent_runs',
            ai_daily_token_limit: 'ai_daily_token_limit'
        };

        function syncContractDates(plan) {
            var trialDays = plan ? plan.trial_days : 14;
            var graceDays = plan ? plan.grace_days : 7;
            var dates = computeDates(cCycle.value, cStarts.value, trialDays, graceDays);
            cStarts.value = dates.startsAt;
            cExpires.value = dates.expiresAt;
            cGrace.value = dates.graceEndsAt;
        }

        function syncQuotasPreview(plan) {
            planForm.querySelectorAll('[data-quota-key]').forEach(function (box) {
                var key = box.dataset.quotaKey;
                var used = parseInt(box.dataset.used || '0', 10);
                var val = plan ? plan[quotaMap[key]] : null;
                var effText = val === null || val === undefined ? 'Unlimited' : Number(val).toLocaleString();
                var readout = box.querySelector('[data-quota-readout]');
                if (readout) readout.textContent = used.toLocaleString() + ' / ' + effText;
                var meter = box.querySelector('[data-quota-meter]');
                if (meter) {
                    if (val !== null && val !== undefined && Number(val) > 0) {
                        meter.classList.remove('is-hidden');
                        meter.max = Number(val);
                        meter.value = Math.min(used, Number(val));
                    } else {
                        meter.classList.add('is-hidden');
                    }
                }
                var input = box.querySelector('[data-quota-input]');
                if (input) {
                    input.value = '';
                    input.placeholder = (key.indexOf('ai_') === 0 ? 'Blank = inherit (' : 'Override (effective: ') + (val === null || val === undefined ? 'Unlimited' : val) + ')';
                }
            });
            if (cAiRo) cAiRo.value = '';
            if (cAiRoLabel && plan) {
                cAiRoLabel.textContent = plan.ai_read_only ? 'Read-Only' : 'Read + Write';
            }
        }

        cPlan.addEventListener('change', function () {
            var plan = plansCatalog[cPlan.value] || null;
            if (plan) {
                cCycle.value = plan.billing_cycle || 'monthly';
                cStatus.value = (plan.billing_cycle === 'trial' || plan.code === 'trial') ? 'trial' : 'active';
                cStarts.value = new Date().toISOString().slice(0, 10);
                syncContractDates(plan);
                syncQuotasPreview(plan);
                if (!keepOverrides || !keepOverrides.checked) {
                    applyPlanModulesToMatrix(plan.code, true);
                }
            }
        });

        cCycle.addEventListener('change', function () {
            var plan = plansCatalog[cPlan.value] || null;
            if (cCycle.value === 'trial' && cStatus.value === 'active') {
                cStatus.value = 'trial';
            } else if (cCycle.value !== 'trial' && cCycle.value !== 'custom' && cStatus.value === 'trial') {
                cStatus.value = 'active';
            }
            syncContractDates(plan);
        });

        cStatus.addEventListener('change', function () {
            var plan = plansCatalog[cPlan.value] || null;
            if (cStatus.value === 'trial' && cCycle.value !== 'trial') {
                cCycle.value = 'trial';
                syncContractDates(plan);
            } else if (cStatus.value === 'active' && cCycle.value === 'trial') {
                cCycle.value = (plan && plan.billing_cycle !== 'trial') ? plan.billing_cycle : 'monthly';
                syncContractDates(plan);
            }
        });

        cStarts.addEventListener('change', function () {
            syncContractDates(plansCatalog[cPlan.value] || null);
        });
    }

    // Admin Logins: ticking a Company Group auto-ticks member companies in the same form.
    document.querySelectorAll('[data-admin-assign-form]').forEach(function (frm) {
        frm.querySelectorAll('[data-group-tick]').forEach(function (groupCb) {
            groupCb.addEventListener('change', function () {
                var gid = groupCb.dataset.groupTick;
                frm.querySelectorAll('[data-company-group="' + gid + '"]').forEach(function (compCb) {
                    compCb.checked = groupCb.checked;
                });
            });
        });
    });

    var indSel = document.getElementById('dev-new-industry');
    var subSel = document.getElementById('dev-new-subtype');
    if (indSel && subSel) {
        var subtypes = @json($subtypes);
        var subtypeLabels = @json(\App\Services\Industry\IndustryCatalog::SUBTYPE_LABELS);
        function fillSubtypes() {
            subSel.innerHTML = '';
            Object.keys(subtypes[indSel.value] || {}).forEach(function (k) {
                var label = subtypeLabels[k] || k.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
                subSel.appendChild(new Option(label, k));
            });
        }
        indSel.addEventListener('change', fillSubtypes);
        fillSubtypes();
    }
})();
</script>
@endpush

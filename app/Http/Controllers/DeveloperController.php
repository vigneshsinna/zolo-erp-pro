<?php

namespace App\Http\Controllers;

use App\Ai\Services\PlatformAiSettingsService;
use App\Exceptions\CompanyFinancialYearSetupRequired;
use App\Models\Company;
use App\Models\CompanyGroup;
use App\Models\Platform\CompanyLicenseAudit;
use App\Models\Platform\SaasPlan;
use App\Models\User;
use App\Services\Industry\IndustryCatalog;
use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\BranchAccess;
use App\Services\Platform\CapabilityCatalog;
use App\Services\Platform\CapabilityService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Platform\CompanyDirectoryService;
use App\Services\Platform\CompanySetupService;
use App\Services\Platform\DeveloperTenantService;
use App\Services\Platform\EffectiveEntitlementService;
use App\Services\Platform\LicenseService;
use App\Services\Platform\MenuSwitches;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Multi-tenant SaaS Developer Portal: tenant lifecycle, subscription plans, 45-module licensing
 * (37 ERP + 8 AI), ERP & AI resource quotas, per-company screen switches, admin logins, and audit logs.
 */
class DeveloperController extends Controller
{
    public function __construct(
        private LicenseService $licenses,
        private DeveloperTenantService $tenants,
    ) {
    }

    private function authorizeDeveloper(): void
    {
        abort_unless(MenuSwitches::isDeveloper(), 403, 'Only a developer login can open the developer portal.');
    }

    public function index(Request $request, MenuSwitches $switches)
    {
        $this->authorizeDeveloper();
        $this->licenses->ensurePlansSeeded();

        $search = $request->query('q');
        $statusFilter = $request->query('status', 'all');
        $groupFilter = (string) $request->query('group', 'all');
        $tab = in_array($request->query('tab'), ['dashboard', 'tenants', 'plans', 'admins', 'audits', 'modules'], true)
            ? $request->query('tab')
            : ($request->filled('company') || $request->has('tab') ? 'tenants' : 'dashboard');
        $section = in_array($request->query('section'), ['overview', 'modules', 'branches', 'users', 'switches'], true)
            ? $request->query('section')
            : 'overview';

        $tenants = $this->tenants->listTenants($search, $statusFilter, $groupFilter);
        $allTenants = ($search || $statusFilter !== 'all' || $groupFilter !== 'all') ? $this->tenants->listTenants() : $tenants;

        $requestedCompanyId = $request->integer('company') ?: (int) ($request->session()->get('company_id') ?: 0);
        $selectedTenant = $tenants->firstWhere('id', $requestedCompanyId)
            ?? $tenants->first()
            ?? $allTenants->firstWhere('id', $requestedCompanyId)
            ?? $allTenants->first();
        if ($selectedTenant) {
            $this->shareShellContext($request, (int) $selectedTenant['id']);
        }

        $plans = Schema::hasTable('saas_plans')
            ? SaasPlan::orderBy('sort_order')->orderBy('id')->get()
            : collect();
        $planSubscriberCounts = Schema::hasTable('company_licenses')
            ? DB::table('company_licenses')->whereNotNull('saas_plan_id')->groupBy('saas_plan_id')
                ->selectRaw('saas_plan_id, COUNT(*) as total')->pluck('total', 'saas_plan_id')
            : collect();

        $moduleCatalog = $this->licenses->moduleCatalog();
        $moduleGroups = collect($moduleCatalog)->groupBy('group_key');

        $admins = User::where('is_deleted', false)
            ->whereIn('role_id', [1, 2])
            ->when(Schema::hasColumn('users', 'is_developer'), fn ($q) => $q->where('is_developer', false))
            ->orderBy('name')
            ->get();
        $memberships = DB::table('company_user')->whereIn('user_id', $admins->pluck('id'))->get()->groupBy('user_id')
            ->map(fn ($rows) => $rows->pluck('company_id')->map(fn ($id) => (int) $id)->all());
        $groupMemberships = Schema::hasTable('company_group_admins')
            ? DB::table('company_group_admins')->whereIn('user_id', $admins->pluck('id'))->get()->groupBy('user_id')
                ->map(fn ($rows) => $rows->pluck('company_group_id')->map(fn ($id) => (int) $id)->all())
            : collect();
        $adminRegistrations = Schema::hasTable('saas_registration_orders')
            ? \App\Models\Platform\SaasRegistrationOrder::with('plan')
                ->whereIn('user_id', $admins->pluck('id'))
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->get()
                ->unique('user_id')
                ->keyBy('user_id')
            : collect();

        $selectedCompanyId = $selectedTenant['id'] ?? null;
        $catalog = $switches->catalog($this->sidebar($selectedCompanyId));
        $off = $selectedCompanyId ? array_keys($switches->off((int) $selectedCompanyId)) : [];
        $selectedCapabilities = $selectedCompanyId ? app(CapabilityService::class)->snapshot((int) $selectedCompanyId) : [];

        $audits = Schema::hasTable('company_license_audits')
            ? CompanyLicenseAudit::orderByDesc('id')->limit(80)->get()
            : collect();
        $actorNames = User::whereIn('id', $audits->pluck('actor_id')->filter()->unique())->pluck('name', 'id');
        $companyNames = $allTenants->pluck('label', 'id');

        $groups = Schema::hasTable('company_groups')
            ? CompanyGroup::where('status', 'active')->orderBy('name')->get(['id', 'code', 'name'])
            : collect();
        $eligibleGroups = $selectedCompanyId
            ? $this->tenants->eligibleGroupsForCompany((int) $selectedCompanyId)
            : collect();
        $branchUserMatrix = $selectedCompanyId
            ? $this->tenants->companyBranchesAndUsers((int) $selectedCompanyId)
            : ['branches' => collect(), 'warehouses' => collect(), 'members' => collect()];
        $roles = Schema::hasTable('roles')
            ? DB::table('roles')->where('is_active', true)->orderBy('id')
                ->get(Schema::hasColumn('roles', 'name') ? ['id', 'name'] : ['id'])
                ->map(fn ($r) => (object) ['id' => (int) $r->id, 'name' => $r->name ?? ('Role #'.$r->id)])
            : collect();
        $groupedCounts = $allTenants->whereNotNull('group_id')->countBy('group_id');
        $independentCount = $allTenants->whereNull('group_id')->count();

        $currencies = Schema::hasTable('currencies')
            ? DB::table('currencies')->orderBy('code')->get(['id', 'code', 'name'])
            : collect();
        $defaultCurrencyId = Schema::hasTable('currencies')
            ? (DB::table('currencies')->where('code', 'INR')->value('id') ?? $currencies->first()?->id)
            : null;
        $states = array_diff_key(\App\Services\Tax\Gstin::$states, ['97' => 1]);
        $today = CarbonImmutable::now(config('app.timezone', 'UTC'));
        $fyStart = $today->month >= 4 ? $today->setDate($today->year, 4, 1) : $today->setDate($today->year - 1, 4, 1);
        $fifteenDaysLater = $today->addDays(15)->toDateString();

        $mrr = 0.0;
        $renewalWatchlist = collect();
        $quotaHotlist = collect();

        foreach ($allTenants as $t) {
            $lic = $t['license'] ?? null;
            $plan = $lic['plan'] ?? ($t['plan'] ?? null);
            $usage = $t['usage'] ?? [];
            $quotas = $lic['limits'] ?? ($t['quotas'] ?? []);

            // MRR calculation across active/grace licenses
            if ($plan && in_array($lic['status'] ?? '', ['active', 'grace', 'unlicensed_legacy'], true)) {
                $cycle = $lic['billing_cycle'] ?? 'monthly';
                $price = (float) ($plan['price'] ?? 0);
                $mrr += ($cycle === 'yearly') ? ($price / 12) : $price;
            }

            // Renewal & Risk Watchlist
            $exp = $lic['expires_at'] ?? null;
            $status = $lic['status'] ?? 'active';
            if (in_array($status, ['grace', 'trial', 'expired', 'suspended', 'cancelled'], true) || ($exp && $exp <= $fifteenDaysLater)) {
                $renewalWatchlist->push([
                    'id' => $t['id'],
                    'label' => $t['label'],
                    'code' => $t['code'] ?? '',
                    'plan_name' => $plan['name'] ?? 'Enterprise',
                    'status' => $status,
                    'expires_at' => $exp,
                    'grace_ends_at' => $lic['grace_ends_at'] ?? null,
                ]);
            }

            // Quota Saturation Hotlist (>=80%)
            $hotMetrics = [];
            $checkMetric = function($name, $used, $limit) use (&$hotMetrics) {
                if ($limit && $limit > 0 && ($used / $limit) >= 0.8) {
                    $hotMetrics[] = [
                        'name' => $name,
                        'used' => $used,
                        'limit' => $limit,
                        'pct' => (int) round(($used / $limit) * 100),
                    ];
                }
            };
            $checkMetric('Users', $usage['users'] ?? 0, $quotas['users'] ?? ($quotas['max_users'] ?? 0));
            $checkMetric('Branches', $usage['branches'] ?? 0, $quotas['branches'] ?? ($quotas['max_branches'] ?? 0));
            $checkMetric('Warehouses', $usage['warehouses'] ?? 0, $quotas['warehouses'] ?? ($quotas['max_warehouses'] ?? 0));
            $checkMetric('Invoices', $usage['monthly_invoices'] ?? 0, $quotas['monthly_invoices'] ?? ($quotas['max_monthly_invoices'] ?? 0));

            if (!empty($hotMetrics)) {
                $quotaHotlist->push([
                    'id' => $t['id'],
                    'label' => $t['label'],
                    'code' => $t['code'] ?? '',
                    'metrics' => $hotMetrics,
                ]);
            }
        }

        $verticalDistribution = $allTenants->groupBy('industry')->map(function ($items, $key) {
            return [
                'vertical' => $key ?: 'general_trading',
                'count' => $items->count(),
                'users' => $items->sum('usage.users'),
                'branches' => $items->sum('usage.branches'),
            ];
        })->values();

        $pendingActivationsCount = User::where('is_deleted', false)->where('is_active', false)->count();
        $pendingUsers = User::where('is_deleted', false)->where('is_active', false)->orderByDesc('id')->limit(8)->get();

        $stats = [
            'tenants_total' => $allTenants->count(),
            'groups_total' => $groups->count(),
            'independent_total' => $independentCount,
            'tenants_active' => $allTenants->whereIn('license.status', ['active', 'unlicensed_legacy'])->count(),
            'tenants_trial_grace' => $allTenants->whereIn('license.status', ['trial', 'grace'])->count(),
            'tenants_blocked' => $allTenants->whereIn('license.status', ['suspended', 'expired', 'cancelled'])->count(),
            'plans_active' => $plans->where('is_active', true)->count(),
            'modules_total' => count(CapabilityCatalog::DEFINITIONS),
            'total_users' => $allTenants->sum('usage.users'),
            'total_monthly_invoices' => $allTenants->sum('usage.monthly_invoices'),
            'mrr' => $mrr,
            'arr' => $mrr * 12,
            'renewal_alerts_count' => $renewalWatchlist->count(),
            'quota_hotlist_count' => $quotaHotlist->count(),
            'pending_activations_count' => $pendingActivationsCount,
            'audits_count' => $audits->count(),
        ];

        return view('backend.developer.index', [
            'tab' => $tab,
            'section' => $section,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'groupFilter' => $groupFilter,
            'stats' => $stats,
            'tenants' => $tenants,
            'allTenants' => $allTenants,
            'selectedTenant' => $selectedTenant,
            'selectedCapabilities' => $selectedCapabilities,
            'plans' => $plans,
            'planSubscriberCounts' => $planSubscriberCounts,
            'moduleCatalog' => $moduleCatalog,
            'moduleGroups' => $moduleGroups,
            'moduleGroupLabels' => LicenseService::MODULE_GROUPS,
            'admins' => $admins,
            'memberships' => $memberships,
            'groupMemberships' => $groupMemberships,
            'adminRegistrations' => $adminRegistrations,
            'catalog' => $catalog,
            'off' => $off,
            'audits' => $audits,
            'actorNames' => $actorNames,
            'companyNames' => $companyNames,
            'groups' => $groups,
            'eligibleGroups' => $eligibleGroups,
            'branchUserMatrix' => $branchUserMatrix,
            'roles' => $roles,
            'seatTypes' => EffectiveEntitlementService::SEAT_TYPES,
            'groupedCounts' => $groupedCounts,
            'independentCount' => $independentCount,
            'renewalWatchlist' => $renewalWatchlist,
            'quotaHotlist' => $quotaHotlist,
            'verticalDistribution' => $verticalDistribution,
            'pendingUsers' => $pendingUsers,
            'theme' => $_COOKIE['theme'] ?? 'light',
            'currencies' => $currencies,
            'defaultCurrencyId' => $defaultCurrencyId,
            'states' => $states,
            'industries' => collect(CapabilityCatalog::PROFILES)->map(fn ($p) => $p[0])->all(),
            'subtypes' => IndustryCatalog::SUBTYPES,
            'aiEngine' => app(PlatformAiSettingsService::class)->snapshot(),
            'defaults' => [
                'timezone' => config('app.timezone', 'Asia/Kolkata'),
                'fy_start' => $fyStart->toDateString(),
                'fy_end' => $fyStart->addYear()->subDay()->toDateString(),
            ],
        ]);
    }

    public function storeTenant(Request $request)
    {
        $this->authorizeDeveloper();
        $result = $this->tenants->createTenant($request->all(), (int) Auth::id());
        $company = $result['company'];

        return redirect()->route('developer.index', ['company' => $company->id, 'tab' => 'tenants'])
            ->with('message', 'Tenant '.$company->legal_name.' provisioned with '.$result['license']->license_key.'.');
    }

    public function storeGroup(Request $request)
    {
        $this->authorizeDeveloper();
        $group = $this->tenants->createGroup($request->only(['name', 'code']));

        return redirect()->route('developer.index', ['tab' => 'tenants', 'group' => $group->id])
            ->with('message', 'Company group '.$group->name.' created.');
    }

    public function updateGroup(Request $request, int $group, CompanyDirectoryService $directory)
    {
        $this->authorizeDeveloper();
        $saved = $directory->updateGroup((int) Auth::id(), $group, $request->only(['name', 'code']));

        return redirect()->route('developer.index', ['tab' => 'tenants', 'group' => $saved->id])
            ->with('message', 'Company group '.$saved->name.' updated.');
    }

    public function deleteGroup(int $group, CompanyDirectoryService $directory)
    {
        $this->authorizeDeveloper();
        $directory->deleteGroup((int) Auth::id(), $group);

        return redirect()->route('developer.index', ['tab' => 'tenants', 'group' => 'independent'])
            ->with('message', 'Company group removed; member companies moved to Independent Companies.');
    }

    public function assignGroup(Request $request, int $company)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'company_group_id' => 'nullable|integer|exists:company_groups,id',
        ]);
        $updated = $this->tenants->assignCompanyGroup(
            $company,
            !empty($data['company_group_id']) ? (int) $data['company_group_id'] : null,
            (int) Auth::id()
        );

        return redirect()->route('developer.index', ['company' => $updated->id, 'tab' => 'tenants'])
            ->with('message', $updated->group ? "Assigned to group {$updated->group->name}." : 'Moved to Independent Companies.');
    }

    public function assignPlan(Request $request, int $company)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'saas_plan' => 'nullable|string|max:50',
            'billing_cycle' => ['nullable', Rule::in(LicenseService::CYCLES)],
            'status' => ['nullable', Rule::in(LicenseService::STATUSES)],
            'starts_at' => 'nullable|date_format:Y-m-d',
            'expires_at' => 'nullable|date_format:Y-m-d',
            'grace_ends_at' => 'nullable|date_format:Y-m-d',
            'max_users' => 'nullable|integer|min:0',
            'max_branches' => 'nullable|integer|min:0',
            'max_warehouses' => 'nullable|integer|min:0',
            'max_monthly_invoices' => 'nullable|integer|min:0',
            'ai_monthly_credits' => 'nullable|integer|min:0',
            'ai_monthly_media_pages' => 'nullable|integer|min:0',
            'ai_max_concurrent_runs' => 'nullable|integer|min:0',
            'ai_daily_token_limit' => 'nullable|integer|min:0',
            'ai_read_only' => 'nullable|in:0,1',
            'allowed_verticals' => 'nullable|array',
            'allowed_verticals.*' => ['string', Rule::in(array_merge(['*'], array_keys(IndustryCatalog::SUBTYPES)))],
            'keep_overrides' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);

        if ($request->has('allowed_verticals_submitted') && !array_key_exists('allowed_verticals', $data)) {
            $data['allowed_verticals'] = [];
        }

        $license = $this->licenses->assignPlan($company, $data['saas_plan'] ?? null, $data, (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants'])
            ->with('message', 'Plan updated: '.($license->plan?->name ?? 'Custom').' ('.$license->status.').');
    }

    public function updateAiEngine(Request $request, PlatformAiSettingsService $platformAi)
    {
        $this->authorizeDeveloper();
        $before = $platformAi->getOverrides();

        if ($request->input('action') === 'reset') {
            $platformAi->reset((int) Auth::id());
            if (Schema::hasTable('company_license_audits')) {
                CompanyLicenseAudit::create([
                    'company_id' => null,
                    'saas_plan_id' => null,
                    'actor_id' => (int) Auth::id(),
                    'action' => 'ai_engine_updated',
                    'summary' => 'Reset platform AI engine overrides to .env defaults',
                    'before_json' => $before,
                    'after_json' => null,
                    'created_at' => now(),
                ]);
            }

            return redirect()->route('developer.index', ['tab' => 'modules'])
                ->with('message', 'AI engine reset to .env defaults.');
        }

        $data = $request->validate([
            'reasoning_engine' => 'nullable|string|max:180',
            'perception_engine' => 'nullable|string|max:180',
        ]);

        [$rProv, $rMod] = $this->parseEngineChoice($data['reasoning_engine'] ?? null);
        [$pProv, $pMod] = $this->parseEngineChoice($data['perception_engine'] ?? null);

        try {
            $after = $platformAi->save($rProv, $rMod, $pProv, $pMod, (int) Auth::id());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['ai_engine' => $e->getMessage()]);
        }

        if (Schema::hasTable('company_license_audits')) {
            $effR = $after['effective_reasoning']['provider'].'/'.$after['effective_reasoning']['model'];
            $effP = $after['effective_perception']['provider'].'/'.$after['effective_perception']['model'];
            CompanyLicenseAudit::create([
                'company_id' => null,
                'saas_plan_id' => null,
                'actor_id' => (int) Auth::id(),
                'action' => 'ai_engine_updated',
                'summary' => "AI engine set: reasoning={$effR}, perception={$effP}",
                'before_json' => $before,
                'after_json' => $after['overrides'],
                'created_at' => now(),
            ]);
        }

        return redirect()->route('developer.index', ['tab' => 'modules'])
            ->with('message', 'AI engine updated (applies across web & queue workers within 15s).');
    }

    /** @return array{0: ?string, 1: ?string} */
    private function parseEngineChoice(?string $choice): array
    {
        $raw = trim((string) $choice);
        if ($raw === '' || ! str_contains($raw, '|')) {
            return [null, null];
        }
        [$provider, $model] = explode('|', $raw, 2);

        return [trim($provider) ?: null, trim($model) ?: null];
    }

    public function saveModules(Request $request, int $company)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'modules' => 'sometimes|array',
            'modules.*' => 'string|max:100',
            'expiries' => 'sometimes|array',
            'expiries.*' => 'nullable|date_format:Y-m-d',
            'notes' => 'nullable|string|max:255',
        ]);

        $snap = $this->licenses->saveCompanyModules(
            $company,
            $data['modules'] ?? [],
            $data['expiries'] ?? [],
            (int) Auth::id(),
            $data['notes'] ?? null
        );
        $count = count(array_filter($snap['modules'], fn ($m) => !empty($m['licensed'])));

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants', 'section' => 'modules'])
            ->with('message', "Module licenses saved ({$count}/".count(CapabilityCatalog::DEFINITIONS).' modules active).');
    }

    public function lifecycle(Request $request, int $company)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'action' => 'required|in:activate,suspend,renew,regenerate_key,update_quotas',
            'reason' => 'nullable|string|max:500',
            'months' => 'nullable|integer|min:1|max:120',
            'days' => 'nullable|integer|min:1|max:3650',
            'status' => ['nullable', Rule::in(LicenseService::STATUSES)],
            'billing_cycle' => ['nullable', Rule::in(LicenseService::CYCLES)],
            'starts_at' => 'nullable|date_format:Y-m-d',
            'expires_at' => 'nullable|date_format:Y-m-d',
            'grace_ends_at' => 'nullable|date_format:Y-m-d',
            'max_users' => 'nullable|integer|min:0',
            'max_branches' => 'nullable|integer|min:0',
            'max_warehouses' => 'nullable|integer|min:0',
            'max_monthly_invoices' => 'nullable|integer|min:0',
            'ai_monthly_credits' => 'nullable|integer|min:0',
            'ai_monthly_media_pages' => 'nullable|integer|min:0',
            'ai_max_concurrent_runs' => 'nullable|integer|min:0',
            'ai_daily_token_limit' => 'nullable|integer|min:0',
            'ai_read_only' => 'nullable|in:0,1',
            'notes' => 'nullable|string|max:2000',
        ]);

        $license = $this->licenses->updateLifecycle($company, $data['action'], $data, (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants'])
            ->with('message', 'License updated ('.$license->status.', key '.$license->license_key.').');
    }

    public function applyIndustry(Request $request, int $company)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'industry' => ['required', Rule::in(array_keys(IndustryCatalog::SUBTYPES))],
            'subtype' => 'nullable|string|max:50',
        ]);
        $context = $this->resolveCompanyContext($company);
        app(IndustryProfileService::class)->apply($data['industry'], $data['subtype'] ?? null, $context, (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants'])
            ->with('message', 'Industry preset applied within licensed entitlements.');
    }

    public function storeBranch(Request $request, int $company, CompanySetupService $setup)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'code' => 'required|string|max:50|regex:/^[A-Za-z0-9_-]+$/',
            'name' => 'required|string|max:255',
        ]);
        $this->tenants->grantAllDevelopersAccess($company);
        $branch = $setup->branch((int) Auth::id(), $company, [
            'code' => strtoupper($data['code']),
            'name' => $data['name'],
        ]);

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants', 'section' => 'branches'])
            ->with('message', 'Branch '.$branch->name.' ('.$branch->code.') ready.');
    }

    public function updateBranchGate(Request $request, int $company, int $branch)
    {
        $this->authorizeDeveloper();
        $this->tenants->updateBranchGate($company, $branch, $request->all(), (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants', 'section' => 'branches'])
            ->with('message', 'Branch gating rules updated.');
    }

    public function assignOwner(Request $request, int $company)
    {
        $this->authorizeDeveloper();
        $owner = $this->tenants->assignSubscriberOwner($company, $request->all(), (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants', 'section' => 'overview'])
            ->with('message', 'Subscriber owner set to '.$owner->name.' ('.$owner->email.').');
    }

    public function assignBranchAdmin(Request $request, int $company, int $branch)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'role_id' => 'nullable|integer|in:1,2',
        ]);
        $this->tenants->assignBranchAdmin($company, $branch, (int) $data['user_id'], (int) ($data['role_id'] ?? 1), (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants', 'section' => 'branches'])
            ->with('message', 'Branch admin assigned successfully.');
    }

    public function updateUserMatrix(Request $request, int $company, int $user)
    {
        $this->authorizeDeveloper();
        $payload = $request->all();
        if (!$request->has('member_active')) {
            $payload['member_active'] = false;
        }
        $this->tenants->updateUserMatrix($company, $user, $payload, (int) Auth::id());

        return redirect()->route('developer.index', ['company' => $company, 'tab' => 'tenants', 'section' => 'users'])
            ->with('message', 'User branch, role & AI access matrix updated.');
    }

    public function approvePendingUser(Request $request, int $user)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'company_id' => 'required|integer|exists:companies,id',
            'branch_ids' => 'required|array|min:1',
            'branch_ids.*' => 'integer|min:1',
            'role_id' => 'nullable|integer|exists:roles,id',
            'seat_type' => ['nullable', Rule::in(array_keys(EffectiveEntitlementService::SEAT_TYPES))],
        ]);
        $this->tenants->approvePendingUser(
            (int) $data['company_id'],
            $user,
            $data['branch_ids'],
            !empty($data['role_id']) ? (int) $data['role_id'] : null,
            $data['seat_type'] ?? 'standard_operator',
            (int) Auth::id()
        );

        return redirect()->route('developer.index', ['tab' => 'admins', 'filter' => 'pending'])
            ->with('message', 'User activated and bound exclusively to the selected company & branches.');
    }

    public function storePlan(Request $request)
    {
        $this->authorizeDeveloper();
        $plan = $this->licenses->savePlan($this->validatePlan($request), (int) Auth::id());

        return redirect()->route('developer.index', ['tab' => 'plans'])
            ->with('message', 'SaaS plan '.$plan->name.' created.');
    }

    public function updatePlan(Request $request, int $plan)
    {
        $this->authorizeDeveloper();
        $saved = $this->licenses->savePlan($this->validatePlan($request), (int) Auth::id(), $plan);

        return redirect()->route('developer.index', ['tab' => 'plans'])
            ->with('message', 'SaaS plan '.$saved->name.' updated.');
    }

    public function togglePlan(int $plan)
    {
        $this->authorizeDeveloper();
        $record = SaasPlan::findOrFail($plan);
        $record->forceFill(['is_active' => !$record->is_active])->save();

        return redirect()->route('developer.index', ['tab' => 'plans'])
            ->with('message', 'Plan '.$record->name.' is now '.($record->is_active ? 'active' : 'archived').'.');
    }

    public function storeAdmin(Request $request)
    {
        $this->authorizeDeveloper();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('users')->where('is_deleted', false)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->where('is_deleted', false)],
            'password' => 'required|string|min:8|max:100',
            'company_ids' => 'sometimes|array',
            'company_ids.*' => 'integer|exists:companies,id',
            'group_ids' => 'sometimes|array',
            'group_ids.*' => 'integer|exists:company_groups,id',
        ]);
        [$companyIds, $groupIds] = $this->resolveAdminTargets($data['company_ids'] ?? [], $data['group_ids'] ?? []);
        if (empty($companyIds) && empty($groupIds)) {
            throw ValidationException::withMessages(['company_ids' => 'Tick at least one company or company group for the new admin.']);
        }
        $this->tenants->assertSameSubscriberForCompanyIds($companyIds);
        DB::transaction(function () use ($data, $companyIds, $groupIds) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => bcrypt($data['password']),
                'role_id' => 1,
                'is_active' => true,
                'is_deleted' => false,
                'phone' => '',
            ]);
            $this->syncCompanies($user->id, $companyIds, $groupIds);
        });
        CompanyDirectoryService::clearCache();

        return redirect()->route('developer.index', ['tab' => 'admins'])
            ->with('message', 'Admin '.$data['name'].' created. They can sign in with '.$data['email'].'.');
    }

    public function status(Request $request, int $user)
    {
        $this->authorizeDeveloper();
        $admin = $this->admin($user);
        $admin->forceFill(['is_active' => !$admin->is_active])->save();
        CompanyDirectoryService::clearCache();

        return redirect()->route('developer.index', ['tab' => 'admins'])
            ->with('message', $admin->name.' is now '.($admin->is_active ? 'active' : 'blocked from signing in').'.');
    }

    public function password(Request $request, int $user)
    {
        $this->authorizeDeveloper();
        $admin = $this->admin($user);
        $data = $request->validate(['password' => 'required|string|min:8|max:100']);
        $admin->forceFill(['password' => bcrypt($data['password'])])->save();

        return redirect()->route('developer.index', ['tab' => 'admins'])
            ->with('message', 'Password of '.$admin->name.' changed.');
    }

    public function companies(Request $request, int $user)
    {
        $this->authorizeDeveloper();
        $admin = $this->admin($user);
        $data = $request->validate([
            'company_ids' => 'sometimes|array',
            'company_ids.*' => 'integer|exists:companies,id',
            'group_ids' => 'sometimes|array',
            'group_ids.*' => 'integer|exists:company_groups,id',
        ]);
        [$companyIds, $groupIds] = $this->resolveAdminTargets($data['company_ids'] ?? [], $data['group_ids'] ?? []);
        if (empty($companyIds) && empty($groupIds)) {
            throw ValidationException::withMessages(['company_ids' => 'An admin needs at least one company or group. Block or delete the login instead to stop all access.']);
        }
        $this->tenants->assertSameSubscriberForCompanyIds($companyIds);
        DB::transaction(fn () => $this->syncCompanies($admin->id, $companyIds, $groupIds));
        CompanyDirectoryService::clearCache();

        return redirect()->route('developer.index', ['tab' => 'admins'])
            ->with('message', 'Tenants & groups of '.$admin->name.' updated.');
    }

    public function destroyAdmin(int $user)
    {
        $this->authorizeDeveloper();
        $admin = $this->admin($user);
        abort_if((int) Auth::id() === (int) $admin->id, 422, 'You cannot delete your own login.');

        DB::transaction(function () use ($admin) {
            DB::table('company_user_branches')->where('user_id', $admin->id)->delete();
            DB::table('company_user')->where('user_id', $admin->id)->delete();
            if (Schema::hasTable('company_group_admins')) {
                DB::table('company_group_admins')->where('user_id', $admin->id)->delete();
            }
            $admin->forceFill([
                'is_active' => false,
                'is_deleted' => true,
            ])->save();

            if (Schema::hasTable('company_license_audits')) {
                CompanyLicenseAudit::create([
                    'company_id' => null,
                    'saas_plan_id' => null,
                    'actor_id' => (int) Auth::id(),
                    'action' => 'admin_deleted',
                    'summary' => "Deleted tenant admin login {$admin->name} ({$admin->email})",
                    'before_json' => ['user_id' => $admin->id, 'email' => $admin->email],
                    'created_at' => now(),
                ]);
            }
        });
        app(BranchAccess::class)->forget();
        CompanyDirectoryService::clearCache();

        return redirect()->route('developer.index', ['tab' => 'admins'])
            ->with('message', 'Admin login '.$admin->name.' deleted.');
    }

    public function switches(Request $request, MenuSwitches $switches, ?int $company = null)
    {
        $this->authorizeDeveloper();
        $companyId = $company ?: $request->integer('company_id') ?: ($request->attributes->get(CompanyContext::class)?->companyId ?? 0);
        if (!$companyId) {
            $companyId = (int) ($request->session()->get('company_id') ?: Company::query()->value('id'));
        }
        abort_unless($companyId > 0, 409, 'Choose a company first.');

        $data = $request->validate([
            'on' => 'sometimes|array',
            'on.*' => 'string|max:120',
            'branch_id' => 'nullable|integer|min:1',
            'role_id' => 'nullable|integer|min:1',
        ]);
        $catalog = $switches->catalog($this->sidebar($companyId));
        $keys = [];
        foreach ($catalog as $section) {
            $keys[] = $section['key'];
            foreach ($section['items'] as $item) {
                $keys[] = $item['key'];
            }
        }
        $off = array_values(array_diff($keys, $data['on'] ?? []));
        $branchId = !empty($data['branch_id']) ? (int) $data['branch_id'] : null;
        $roleId = !empty($data['role_id']) ? (int) $data['role_id'] : null;
        $switches->save($companyId, $off, $catalog, (int) Auth::id(), $branchId, $roleId);

        return redirect()->route('developer.index', ['company' => $companyId, 'tab' => 'tenants', 'section' => 'switches'])
            ->with('message', 'Screen switches saved for this company. Everyone except developers sees the change on their next page.');
    }

    private function validatePlan(Request $request): array
    {
        return $request->validate([
            'code' => 'nullable|string|max:50',
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'billing_cycle' => ['required', Rule::in(LicenseService::CYCLES)],
            'price' => 'nullable|numeric|min:0',
            'currency_code' => 'nullable|string|max:10',
            'trial_days' => 'nullable|integer|min:0|max:365',
            'grace_days' => 'nullable|integer|min:0|max:365',
            'max_users' => 'nullable|integer|min:0',
            'max_branches' => 'nullable|integer|min:0',
            'max_warehouses' => 'nullable|integer|min:0',
            'max_monthly_invoices' => 'nullable|integer|min:0',
            'ai_monthly_credits' => 'nullable|integer|min:0',
            'ai_monthly_media_pages' => 'nullable|integer|min:0',
            'ai_max_concurrent_runs' => 'nullable|integer|min:0',
            'ai_daily_token_limit' => 'nullable|integer|min:0',
            'ai_read_only' => 'nullable|boolean',
            'modules' => 'sometimes|array',
            'modules.*' => 'string|max:100',
            'is_active' => 'sometimes|boolean',
        ]);
    }

    private function admin(int $id): User
    {
        $user = User::where('is_deleted', false)->whereIn('role_id', [1, 2])->findOrFail($id);
        abort_if((bool) ($user->is_developer ?? false), 403, 'A developer login is managed with the erp:developer command, not here.');

        return $user;
    }

    /**
     * Expand selected group IDs into member companies and return [companyIds, groupIds].
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function resolveAdminTargets(array $companyIds, array $groupIds): array
    {
        $groupIds = array_values(array_unique(array_filter(array_map('intval', $groupIds))));
        $companyIds = array_values(array_unique(array_filter(array_map('intval', $companyIds))));

        if (!empty($groupIds) && Schema::hasColumn('companies', 'company_group_id')) {
            $groupCompanies = Company::whereIn('company_group_id', $groupIds)
                ->where('status', 'active')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $companyIds = array_values(array_unique(array_merge($companyIds, $groupCompanies)));
        }

        return [$companyIds, $groupIds];
    }

    private function syncCompanies(int $userId, array $companyIds, array $groupIds = []): void
    {
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));
        $groupIds = array_values(array_unique(array_map('intval', $groupIds)));

        DB::table('company_user_branches')->where('user_id', $userId)->whereNotIn('company_id', $companyIds)->delete();
        DB::table('company_user')->where('user_id', $userId)->whereNotIn('company_id', $companyIds)->delete();
        $hasDefault = DB::table('company_user')->where('user_id', $userId)->where('is_default', true)->exists();
        foreach ($companyIds as $i => $companyId) {
            if (!DB::table('company_user')->where(['company_id' => $companyId, 'user_id' => $userId])->exists()) {
                DB::table('company_user')->insert([
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'is_default' => !$hasDefault && $i === 0,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]);
            }
            foreach (DB::table('company_branches')->where('company_id', $companyId)->where('is_active', true)->pluck('id') as $branchId) {
                DB::table('company_user_branches')->updateOrInsert(
                    ['company_id' => $companyId, 'user_id' => $userId, 'branch_id' => $branchId],
                    ['updated_at' => now(), 'created_at' => now()]
                );
            }
        }
        if (Schema::hasTable('company_group_admins')) {
            DB::table('company_group_admins')->where('user_id', $userId)->whereNotIn('company_group_id', $groupIds)->delete();
            foreach ($groupIds as $groupId) {
                DB::table('company_group_admins')->updateOrInsert(
                    ['company_group_id' => $groupId, 'user_id' => $userId],
                    ['updated_at' => now(), 'created_at' => now()]
                );
            }
        }
        app(BranchAccess::class)->forget();
    }

    private function shareShellContext(Request $request, int $companyId): void
    {
        try {
            $context = $this->resolveCompanyContext($companyId);
            $request->attributes->set(CompanyContext::class, $context);
        } catch (CompanyFinancialYearSetupRequired|ValidationException|AuthorizationException) {
            // Developer Portal remains accessible even when a tenant is suspended or lacks an open FY.
        }
    }

    private function resolveCompanyContext(int $companyId): CompanyContext
    {
        $this->tenants->grantAllDevelopersAccess($companyId);
        $branchId = DB::table('company_branches')->where('company_id', $companyId)->where('is_active', true)->orderBy('id')->value('id');
        $yearId = DB::table('fiscal_years')->where('company_id', $companyId)->orderByDesc('start_date')->value('id');
        return app(CompanyContextResolver::class)->resolve((int) Auth::id(), $companyId, $branchId ? (int) $branchId : null, $yearId ? (int) $yearId : null);
    }

    private function sidebar(?int $companyId = null): string
    {
        $req = request();
        $previous = $req->attributes->get(CompanyContext::class);
        if ($companyId) {
            $this->shareShellContext($req, $companyId);
        }
        try {
            return view('backend.layout.sidebar')->render();
        } finally {
            if ($previous) {
                $req->attributes->set(CompanyContext::class, $previous);
            } else {
                $req->attributes->remove(CompanyContext::class);
            }
        }
    }
}

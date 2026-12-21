<?php

namespace App\Services\Platform;

use App\Models\Company;
use App\Models\CompanyGroup;
use App\Models\User;
use App\Services\Industry\IndustryCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Platform-level multi-tenant lifecycle orchestration for the Developer Portal.
 * Reuses CompanyDirectoryService provisioning and binds SaaS plan licensing + developer/admin access.
 */
class DeveloperTenantService
{
    public function __construct(
        private CompanyDirectoryService $directory,
        private LicenseService $licenses,
    ) {
    }

    public function listTenants(?string $search = null, ?string $status = null, ?string $groupFilter = null): Collection
    {
        $companies = Company::with('group')->orderBy('trade_name')->orderBy('legal_name')->get();
        $names = $companies->countBy(fn ($c) => $c->trade_name ?: $c->legal_name);
        $profiles = Schema::hasTable('company_industry_settings')
            ? DB::table('company_industry_settings')->get()->keyBy('company_id')
            : collect();
        $switchesCount = Schema::hasTable('company_menu_switches')
            ? DB::table('company_menu_switches')->groupBy('company_id')->selectRaw('company_id, COUNT(*) as total')->pluck('total', 'company_id')
            : collect();

        $hasOwnerCol = Schema::hasColumn('companies', 'owner_user_id');
        $ownerUserIds = $hasOwnerCol
            ? $companies->pluck('owner_user_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all()
            : [];
        $ownerUsers = $ownerUserIds !== []
            ? DB::table('users')->whereIn('id', $ownerUserIds)->where('is_deleted', false)
                ->get(['id', 'name', 'email', 'role_id'])->keyBy('id')
            : collect();

        $fallbackOwners = collect();
        if (Schema::hasTable('company_user') && Schema::hasTable('users')) {
            $hasSeatCol = Schema::hasColumn('company_user', 'seat_type');
            $hasDevCol = Schema::hasColumn('users', 'is_developer');
            $hasCuActiveCol = Schema::hasColumn('company_user', 'is_active');
            $fallbackQuery = DB::table('company_user as cu')
                ->join('users as u', 'u.id', '=', 'cu.user_id')
                ->where('u.is_deleted', false)
                ->when($hasDevCol, fn ($q) => $q->where('u.is_developer', false))
                ->when($hasCuActiveCol, fn ($q) => $q->where('cu.is_active', true))
                ->where(function ($q) use ($hasSeatCol) {
                    $q->whereIn('u.role_id', [1, 2]);
                    if ($hasSeatCol) {
                        $q->orWhere('cu.seat_type', 'tenant_admin');
                    }
                })
                ->orderByRaw('CASE WHEN u.role_id = 1 THEN 0 WHEN u.role_id = 2 THEN 1 ELSE 2 END')
                ->orderBy('u.id')
                ->select(['cu.company_id', 'u.id', 'u.name', 'u.email', 'u.role_id']);
            foreach ($fallbackQuery->get() as $row) {
                if (!$fallbackOwners->has($row->company_id)) {
                    $fallbackOwners->put($row->company_id, $row);
                }
            }
        }

        $totalModules = count(CapabilityCatalog::DEFINITIONS);

        return $companies->map(function (Company $company) use ($names, $profiles, $switchesCount, $totalModules, $hasOwnerCol, $ownerUsers, $fallbackOwners) {
            $baseName = $company->trade_name ?: $company->legal_name;
            $label = $baseName.(($names[$baseName] ?? 0) > 1 ? ' #'.$company->id : '');
            $license = $this->licenses->snapshot($company->id);
            $usage = $this->licenses->quotaUsage($company->id);
            $profile = $profiles->get($company->id);
            $licensedModules = count(array_filter($license['modules'], fn ($m) => !empty($m['licensed'])));

            $ownerRow = ($hasOwnerCol && $company->owner_user_id)
                ? $ownerUsers->get((int) $company->owner_user_id)
                : null;
            if (!$ownerRow) {
                $ownerRow = $fallbackOwners->get($company->id);
            }
            $ownerRoleId = $ownerRow ? (int) $ownerRow->role_id : null;
            $ownerRoleLabel = match ($ownerRoleId) {
                1 => 'Super Admin',
                2 => 'Owner',
                default => $ownerRow ? 'Admin' : 'Unassigned',
            };

            return [
                'id' => $company->id,
                'code' => $company->code,
                'label' => $label,
                'trade_name' => $company->trade_name,
                'legal_name' => $company->legal_name,
                'company_status' => $company->status,
                'group_id' => $company->company_group_id ? (int) $company->company_group_id : null,
                'group_name' => $company->group?->name,
                'group_code' => $company->group?->code,
                'owner_user_id' => $ownerRow ? (int) $ownerRow->id : null,
                'owner_name' => $ownerRow?->name,
                'owner_email' => $ownerRow?->email,
                'owner_role_id' => $ownerRoleId,
                'owner_role_label' => $ownerRoleLabel,
                'industry' => $profile->profile_key ?? 'general_trading',
                'industry_label' => CapabilityCatalog::PROFILES[$profile->profile_key ?? 'general_trading'][0] ?? 'General Trading',
                'subtype' => $profile->subtype ?? null,
                'license' => $license,
                'usage' => $usage,
                'licensed_count' => $licensedModules,
                'total_modules' => $totalModules,
                'menu_switches_off' => (int) ($switchesCount[$company->id] ?? 0),
            ];
        })->filter(function (array $row) use ($search, $status, $groupFilter) {
            if ($search !== null && trim($search) !== '') {
                $needle = mb_strtolower(trim($search));
                $haystack = mb_strtolower(implode(' ', [
                    $row['label'],
                    $row['legal_name'],
                    $row['code'],
                    $row['group_name'] ?? 'Independent',
                    $row['license']['license_key'] ?? '',
                    $row['license']['plan']['name'] ?? '',
                ]));
                if (!str_contains($haystack, $needle)) {
                    return false;
                }
            }
            if ($status !== null && $status !== '' && $status !== 'all') {
                if (($row['license']['status'] ?? '') !== $status) {
                    return false;
                }
            }
            if ($groupFilter !== null && $groupFilter !== '' && $groupFilter !== 'all') {
                if ($groupFilter === 'independent') {
                    return $row['group_id'] === null;
                }
                if (ctype_digit($groupFilter)) {
                    return $row['group_id'] === (int) $groupFilter;
                }
            }
            return true;
        })->values();
    }

    /**
     * Provision a brand-new tenant company with branch, FY, warehouse, chart of accounts, starter masters,
     * initial SaaS license, optional initial tenant admin user, and automatic developer memberships.
     */
    public function createTenant(array $data, int $actor): array
    {
        $this->licenses->ensurePlansSeeded();
        $validated = validator($data, [
            'legal_name' => 'required|string|max:255',
            'trade_name' => 'nullable|string|max:255',
            'code' => 'nullable|string|max:50|regex:/^[A-Za-z0-9_-]+$/',
            'company_group_id' => 'nullable|integer|exists:company_groups,id',
            'industry' => ['required', Rule::in(array_keys(IndustryCatalog::SUBTYPES))],
            'subtype' => 'nullable|string|max:50',
            'state_code' => 'nullable|string|max:20',
            'base_currency_id' => 'nullable|integer|exists:currencies,id',
            'timezone' => 'required|string|max:100',
            'fy_start' => 'required|date_format:Y-m-d',
            'fy_end' => 'required|date_format:Y-m-d|after:fy_start',
            'saas_plan' => 'nullable|string|max:50',
            'billing_cycle' => ['nullable', Rule::in(LicenseService::CYCLES)],
            'expires_at' => 'nullable|date_format:Y-m-d',
            'admin_name' => ['nullable', 'required_with:admin_email', 'string', 'max:255', Rule::unique('users', 'name')->where('is_deleted', false)],
            'admin_email' => ['nullable', 'required_with:admin_name', 'email', 'max:255', Rule::unique('users', 'email')->where('is_deleted', false)],
            'admin_password' => 'nullable|required_with:admin_email|string|min:8|max:100',
        ])->validate();

        $result = DB::transaction(function () use ($validated, $data, $actor) {
            $company = $this->directory->createCompany($actor, [
                'company_group_id' => $validated['company_group_id'] ?? null,
                'legal_name' => $validated['legal_name'],
                'trade_name' => $validated['trade_name'] ?? null,
                'code' => $validated['code'] ?? '',
                'industry' => $validated['industry'],
                'subtype' => $validated['subtype'] ?? null,
                'state_code' => $validated['state_code'] ?? null,
                'base_currency_id' => $validated['base_currency_id'] ?? null,
                'timezone' => $validated['timezone'],
                'fy_start' => $validated['fy_start'],
                'fy_end' => $validated['fy_end'],
            ]);

            $this->grantAllDevelopersAccess($company->id);

            $planCode = $validated['saas_plan'] ?? 'starter';
            $license = $this->licenses->assignPlan($company->id, $planCode, [
                'billing_cycle' => $validated['billing_cycle'] ?? null,
                'expires_at' => $validated['expires_at'] ?? null,
                'max_users' => $data['max_users'] ?? null,
                'max_branches' => $data['max_branches'] ?? null,
                'max_warehouses' => $data['max_warehouses'] ?? null,
                'max_monthly_invoices' => $data['max_monthly_invoices'] ?? null,
                'notes' => 'Provisioned via Developer Portal',
            ], $actor);

            $admin = null;
            if (!empty($validated['admin_email'])) {
                $admin = User::create([
                    'name' => $validated['admin_name'],
                    'email' => $validated['admin_email'],
                    'password' => bcrypt($validated['admin_password']),
                    'role_id' => 1,
                    'is_active' => true,
                    'is_deleted' => false,
                    'phone' => '',
                ]);
                $this->grantUserToCompany($admin->id, $company->id, true, 'tenant_admin');
                if (Schema::hasColumn('companies', 'owner_user_id') && !$company->owner_user_id) {
                    $company->forceFill(['owner_user_id' => $admin->id])->save();
                }
            }

            if (array_key_exists('allowed_verticals', $data)) {
                $this->licenses->assignPlan($company->id, $planCode, [
                    'billing_cycle' => $validated['billing_cycle'] ?? null,
                    'expires_at' => $validated['expires_at'] ?? null,
                    'allowed_verticals' => $data['allowed_verticals'],
                ], $actor);
            }

            return ['company' => $company, 'license' => $license, 'admin' => $admin];
        });
        CompanyDirectoryService::clearCache();

        return $result;
    }

    public function createGroup(array $data): CompanyGroup
    {
        $code = strtoupper(trim((string) ($data['code'] ?? ''))) ?: strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($data['name'] ?? 'GRP')));
        $validated = validator(['name' => $data['name'] ?? '', 'code' => $code], [
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50|regex:/^[A-Z0-9_-]+$/|unique:company_groups,code',
        ])->validate();

        $group = CompanyGroup::create($validated + ['status' => 'active']);
        CompanyDirectoryService::clearCache();

        return $group;
    }

    /**
     * Groups that can safely contain this company without mixing separate commercial subscribers.
     *
     * @return Collection<int, CompanyGroup>
     */
    public function eligibleGroupsForCompany(int $companyId): Collection
    {
        if (!Schema::hasTable('company_groups')) {
            return collect();
        }
        $company = Company::find($companyId);
        if (!$company) {
            return collect();
        }

        return CompanyGroup::where('status', 'active')
            ->orderBy('name')
            ->get()
            ->filter(fn (CompanyGroup $group) => $this->canAssignCompanyToGroup($company, $group))
            ->values();
    }

    public function canAssignCompanyToGroup(Company $company, CompanyGroup $group): bool
    {
        if ((int) $company->company_group_id === (int) $group->id) {
            return true;
        }

        $hasOwnerCols = Schema::hasColumn('company_groups', 'owner_user_id') && Schema::hasColumn('companies', 'owner_user_id');
        if ($hasOwnerCols && $group->owner_user_id !== null && $company->owner_user_id !== null) {
            return (int) $group->owner_user_id === (int) $company->owner_user_id;
        }

        $groupMemberCount = Company::where('company_group_id', $group->id)->count();
        if ($groupMemberCount === 0) {
            if ($hasOwnerCols && $group->owner_user_id !== null && $company->owner_user_id !== null && (int) $group->owner_user_id !== (int) $company->owner_user_id) {
                return false;
            }
            return true;
        }

        // Occupied groups belonging to another subscriber must never absorb unrelated independent companies.
        if ($hasOwnerCols && $company->owner_user_id !== null && $group->owner_user_id !== null) {
            return (int) $company->owner_user_id === (int) $group->owner_user_id;
        }

        return false;
    }

    /** Block assigning one non-developer login across distinct subscriber tenants or groups. */
    public function assertSameSubscriberForCompanyIds(array $companyIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $companyIds), fn ($id) => $id > 0)));
        if (count($ids) <= 1) {
            return;
        }
        $companies = Company::whereIn('id', $ids)->get(['id', 'company_group_id', 'legal_name']);
        $groupIds = $companies->pluck('company_group_id')->filter()->unique()->values();
        $hasIndependent = $companies->contains(fn ($c) => $c->company_group_id === null);

        if ($groupIds->count() > 1 || ($groupIds->count() === 1 && $hasIndependent)) {
            throw ValidationException::withMessages([
                'company_ids' => 'Cross-subscriber isolation: a non-developer user cannot span different company groups or mix an independent company into another group subscriber.',
            ]);
        }
        if ($groupIds->isEmpty() && $companies->count() > 1) {
            throw ValidationException::withMessages([
                'company_ids' => 'Cross-subscriber isolation: independent companies represent separate subscribers. Group them under one shared Company Group first.',
            ]);
        }
    }

    /** Move a tenant company into a parent group or detach it as an Independent Company (null). */
    public function assignCompanyGroup(int $companyId, ?int $groupId, int $actor): Company
    {
        $company = Company::findOrFail($companyId);
        $group = $groupId ? CompanyGroup::where('status', 'active')->findOrFail($groupId) : null;
        if ($group && !$this->canAssignCompanyToGroup($company, $group)) {
            throw new AuthorizationException("Cross-subscriber transfer blocked: group '{$group->name}' belongs to a different subscriber.");
        }
        $beforeGroupId = $company->company_group_id;

        DB::transaction(function () use ($company, $group, $actor, $beforeGroupId) {
            $company->forceFill(['company_group_id' => $group?->id])->save();
            if ($group && Schema::hasColumn('company_groups', 'owner_user_id') && Schema::hasColumn('companies', 'owner_user_id')
                && !$group->owner_user_id && $company->owner_user_id) {
                $group->forceFill(['owner_user_id' => $company->owner_user_id])->save();
            }
            if ($group && Schema::hasTable('company_group_admins')) {
                foreach (DB::table('company_group_admins')->where('company_group_id', $group->id)->pluck('user_id') as $adminId) {
                    $this->grantUserToCompany((int) $adminId, $company->id, false);
                }
            }
            $this->grantAllDevelopersAccess($company->id);
            $this->recordLicenseAudit($company->id, $group?->id, null, null, $actor, 'group_updated',
                $group ? "Assigned company to group {$group->name} ({$group->code})" : 'Detached company to Independent Company',
                ['company_group_id' => $beforeGroupId], ['company_group_id' => $group?->id]);
        });

        CompanyDirectoryService::clearCache();
        $this->licenses->forgetCompany($company->id);

        return $company->fresh('group');
    }

    /** @return array{owner_user_id: ?int, branches: Collection, warehouses: Collection, members: Collection} */
    public function companyBranchesAndUsers(int $companyId): array
    {
        $hasAccessMode = Schema::hasColumn('company_branches', 'access_mode');
        $hasBranchVert = Schema::hasColumn('company_branches', 'vertical_profile_key');
        $hasBranchCaps = Schema::hasTable('company_branch_capabilities');
        $hasCuActive = Schema::hasColumn('company_user', 'is_active');
        $hasCubActive = Schema::hasColumn('company_user_branches', 'is_active');
        $hasCubRole = Schema::hasColumn('company_user_branches', 'role_id_override');
        $ownerUserId = Schema::hasColumn('companies', 'owner_user_id')
            ? (DB::table('companies')->where('id', $companyId)->value('owner_user_id'))
            : null;
        $ownerUserId = $ownerUserId !== null ? (int) $ownerUserId : null;

        $branches = DB::table('company_branches')
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->get();

        $warehouses = DB::table('warehouses')
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->get(['id', 'branch_id', 'name', 'is_active']);

        $branchCaps = $hasBranchCaps
            ? DB::table('company_branch_capabilities')->where('company_id', $companyId)->get()->groupBy('branch_id')
                ->map(fn ($rows) => $rows->pluck('mode', 'capability_key')->all())
            : collect();

        $branchUserCounts = DB::table('company_user_branches as access')
            ->join('users', 'users.id', '=', 'access.user_id')
            ->where('access.company_id', $companyId)
            ->where('users.is_deleted', false)
            ->where('users.is_active', true)
            ->when(Schema::hasColumn('users', 'is_developer'), fn ($q) => $q->where('users.is_developer', false))
            ->when($hasCubActive, fn ($q) => $q->where('access.is_active', true))
            ->groupBy('access.branch_id')
            ->selectRaw('access.branch_id, COUNT(DISTINCT access.user_id) as total')
            ->pluck('total', 'branch_id');

        $members = DB::table('company_user as cu')
            ->join('users as u', 'u.id', '=', 'cu.user_id')
            ->where('cu.company_id', $companyId)
            ->where('u.is_deleted', false)
            ->when(Schema::hasColumn('users', 'is_developer'), fn ($q) => $q->where('u.is_developer', false))
            ->orderBy('u.name')
            ->select([
                'u.id', 'u.name', 'u.email', 'u.phone', 'u.role_id as global_role_id', 'u.is_active as user_active',
                'cu.is_default', 'cu.role_id_override',
            ])
            ->when($hasCuActive, fn ($q) => $q->addSelect(['cu.is_active as member_active', 'cu.seat_type', 'cu.ai_access_mode', 'cu.allowed_verticals_json']))
            ->get();

        $cubRows = DB::table('company_user_branches')
            ->where('company_id', $companyId)
            ->get()
            ->groupBy('user_id')
            ->map(function ($rows) use ($hasCubActive, $hasCubRole) {
                return $rows->mapWithKeys(function ($r) use ($hasCubActive, $hasCubRole) {
                    return [(int) $r->branch_id => [
                        'is_active' => $hasCubActive ? (bool) $r->is_active : true,
                        'role_id_override' => $hasCubRole && $r->role_id_override !== null ? (int) $r->role_id_override : null,
                        'allowed_warehouse_ids' => property_exists($r, 'allowed_warehouse_ids_json') && $r->allowed_warehouse_ids_json !== null
                            ? json_decode((string) $r->allowed_warehouse_ids_json, true) : null,
                        'capability_denials' => property_exists($r, 'capability_denials_json') && $r->capability_denials_json !== null
                            ? json_decode((string) $r->capability_denials_json, true) : [],
                    ]];
                });
            });

        $enrichedMembers = $members->map(function ($m) use ($cubRows, $hasCuActive, $ownerUserId) {
            return [
                'id' => (int) $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'phone' => $m->phone,
                'global_role_id' => (int) $m->global_role_id,
                'user_active' => (bool) $m->user_active,
                'member_active' => $hasCuActive ? (bool) $m->member_active : true,
                'seat_type' => $hasCuActive ? ($m->seat_type ?: 'standard_operator') : 'standard_operator',
                'ai_access_mode' => $hasCuActive ? ($m->ai_access_mode ?: 'inherit') : 'inherit',
                'allowed_verticals' => $hasCuActive && $m->allowed_verticals_json ? json_decode((string) $m->allowed_verticals_json, true) : null,
                'is_owner' => $ownerUserId !== null && (int) $m->id === $ownerUserId,
                'branches' => $cubRows->get((int) $m->id, collect()),
            ];
        });

        $enrichedBranches = $branches->map(function ($b) use ($warehouses, $branchCaps, $branchUserCounts, $enrichedMembers, $hasAccessMode, $hasBranchVert) {
            $branchId = (int) $b->id;
            $branchAdmins = $enrichedMembers->filter(function ($mem) use ($branchId) {
                if (!$mem['user_active'] || !$mem['member_active']) {
                    return false;
                }
                $cub = $mem['branches'][$branchId] ?? null;
                if (!$cub || !$cub['is_active']) {
                    return false;
                }
                $effRole = $cub['role_id_override'] ?? $mem['global_role_id'];
                return in_array((int) $effRole, [1, 2], true) || $mem['seat_type'] === 'branch_manager';
            })->map(function ($mem) use ($branchId) {
                $cub = $mem['branches'][$branchId];
                return [
                    'id' => $mem['id'],
                    'name' => $mem['name'],
                    'email' => $mem['email'],
                    'role_id' => (int) ($cub['role_id_override'] ?? $mem['global_role_id']),
                    'is_owner' => $mem['is_owner'],
                ];
            })->values()->all();

            return [
                'id' => $branchId,
                'code' => $b->code,
                'name' => $b->name,
                'is_active' => (bool) $b->is_active,
                'access_mode' => $hasAccessMode ? ($b->access_mode ?: 'active') : 'active',
                'vertical_profile_key' => $hasBranchVert ? ($b->vertical_profile_key ?: null) : null,
                'vertical_subtype' => $hasBranchVert ? ($b->vertical_subtype ?: null) : null,
                'max_users' => property_exists($b, 'max_users') ? $b->max_users : null,
                'max_warehouses' => property_exists($b, 'max_warehouses') ? $b->max_warehouses : null,
                'suspension_reason' => property_exists($b, 'suspension_reason') ? $b->suspension_reason : null,
                'warehouses' => $warehouses->where('branch_id', $b->id)->values(),
                'users_count' => (int) ($branchUserCounts[$b->id] ?? 0),
                'capability_overrides' => $branchCaps->get($b->id, []),
                'branch_admins' => $branchAdmins,
            ];
        });

        return [
            'owner_user_id' => $ownerUserId,
            'branches' => $enrichedBranches,
            'warehouses' => $warehouses,
            'members' => $enrichedMembers,
        ];
    }

    /**
     * Designate a Subscriber Owner / Super Admin for a tenant company (either promote an existing
     * member or create a new login bound exclusively to this subscriber).
     */
    public function assignSubscriberOwner(int $companyId, array $data, int $actor): User
    {
        $company = Company::findOrFail($companyId);
        $ownerRoleId = in_array((int) ($data['owner_role_id'] ?? 1), [1, 2], true) ? (int) ($data['owner_role_id'] ?? 1) : 1;

        if (!empty($data['user_id'])) {
            $user = User::where('is_deleted', false)->findOrFail((int) $data['user_id']);
            abort_if((bool) ($user->is_developer ?? false), 403, 'Developer logins cannot be assigned as subscriber owners.');
            abort_unless(DB::table('company_user')->where('company_id', $companyId)->where('user_id', $user->id)->exists(), 422, 'Selected user does not belong to this subscriber.');

            DB::transaction(function () use ($company, $user, $ownerRoleId, $actor) {
                $user->forceFill(['role_id' => $ownerRoleId, 'is_active' => true])->save();
                if (Schema::hasColumn('companies', 'owner_user_id')) {
                    $company->forceFill(['owner_user_id' => $user->id])->save();
                }

                $cuUpdate = ['updated_at' => now(), 'role_id_override' => null];
                if (Schema::hasColumn('company_user', 'is_active')) {
                    $cuUpdate['is_active'] = true;
                }
                if (Schema::hasColumn('company_user', 'seat_type')) {
                    $cuUpdate['seat_type'] = 'tenant_admin';
                }
                DB::table('company_user')->where('company_id', $company->id)->where('user_id', $user->id)->update($cuUpdate);

                foreach (DB::table('company_branches')->where('company_id', $company->id)->where('is_active', true)->pluck('id') as $branchId) {
                    $cubRow = ['updated_at' => now(), 'created_at' => now()];
                    if (Schema::hasColumn('company_user_branches', 'is_active')) {
                        $cubRow['is_active'] = true;
                    }
                    if (Schema::hasColumn('company_user_branches', 'role_id_override')) {
                        $cubRow['role_id_override'] = null;
                    }
                    DB::table('company_user_branches')->updateOrInsert(
                        ['company_id' => $company->id, 'user_id' => $user->id, 'branch_id' => $branchId],
                        $cubRow
                    );
                }

                $roleLabel = $ownerRoleId === 1 ? 'Super Admin' : 'Owner';
                $this->recordLicenseAudit($company->id, null, null, $user->id, $actor, 'subscriber_owner_assigned',
                    "Assigned {$user->name} ({$user->email}) as Subscriber {$roleLabel}", null, ['user_id' => $user->id, 'role_id' => $ownerRoleId]);
            });
        } else {
            $validated = validator($data, [
                'name' => ['required', 'string', 'max:255', Rule::unique('users', 'name')->where('is_deleted', false)],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->where('is_deleted', false)],
                'password' => 'required|string|min:8|max:100',
            ])->validate();

            $user = DB::transaction(function () use ($company, $validated, $ownerRoleId, $actor) {
                $this->licenses->assertCanAddUser($company->id);
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => bcrypt($validated['password']),
                    'role_id' => $ownerRoleId,
                    'is_active' => true,
                    'is_deleted' => false,
                    'phone' => '',
                ]);
                $this->grantUserToCompany($user->id, $company->id, true, 'tenant_admin');
                if (Schema::hasColumn('companies', 'owner_user_id')) {
                    $company->forceFill(['owner_user_id' => $user->id])->save();
                }

                $roleLabel = $ownerRoleId === 1 ? 'Super Admin' : 'Owner';
                $this->recordLicenseAudit($company->id, null, null, $user->id, $actor, 'subscriber_owner_assigned',
                    "Created Subscriber {$roleLabel} {$user->name} ({$user->email})", null, ['user_id' => $user->id, 'role_id' => $ownerRoleId]);

                return $user;
            });
        }

        app(BranchAccess::class)->forget();
        CompanyDirectoryService::clearCache();
        $this->licenses->forgetCompany($companyId);

        return $user;
    }

    /**
     * Grant an existing company member Branch Admin (or Branch Owner) authority for one specific branch
     * without elevating their role on other branches.
     */
    public function assignBranchAdmin(int $companyId, int $branchId, int $userId, int $roleId, int $actor): void
    {
        $branch = \App\Models\CompanyBranch::where('company_id', $companyId)->findOrFail($branchId);
        $user = User::where('is_deleted', false)->where('is_active', true)->findOrFail($userId);
        abort_if((bool) ($user->is_developer ?? false), 403, 'Developer logins cannot be assigned as branch admins.');
        abort_unless(DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->exists(), 422, 'Selected user does not belong to this subscriber.');
        if (!in_array($roleId, [1, 2], true)) {
            throw ValidationException::withMessages(['role_id' => 'Branch admin role must be Admin (1) or Owner (2).']);
        }

        DB::transaction(function () use ($companyId, $branch, $user, $roleId, $actor) {
            if (Schema::hasTable('company_licenses')) {
                DB::table('company_licenses')->where('company_id', $companyId)->lockForUpdate()->first();
            }
            $alreadyOnBranch = DB::table('company_user_branches')
                ->where(['company_id' => $companyId, 'branch_id' => $branch->id, 'user_id' => $user->id])
                ->exists();
            if (!$alreadyOnBranch) {
                $this->licenses->assertCanAddUserToBranch($companyId, $branch->id);
            }

            $cubRow = ['updated_at' => now(), 'created_at' => now()];
            if (Schema::hasColumn('company_user_branches', 'is_active')) {
                $cubRow['is_active'] = true;
            }
            if (Schema::hasColumn('company_user_branches', 'role_id_override')) {
                $cubRow['role_id_override'] = $roleId;
            }
            DB::table('company_user_branches')->updateOrInsert(
                ['company_id' => $companyId, 'user_id' => $user->id, 'branch_id' => $branch->id],
                $cubRow
            );

            if (Schema::hasColumn('company_user', 'seat_type')) {
                $currentSeat = DB::table('company_user')->where('company_id', $companyId)->where('user_id', $user->id)->value('seat_type');
                if ($currentSeat === null || $currentSeat === 'standard_operator') {
                    DB::table('company_user')->where('company_id', $companyId)->where('user_id', $user->id)
                        ->update(['seat_type' => 'branch_manager', 'updated_at' => now()]);
                }
            }

            $roleLabel = $roleId === 1 ? 'Branch Admin' : 'Branch Owner';
            $this->recordLicenseAudit($companyId, null, $branch->id, $user->id, $actor, 'branch_admin_assigned',
                "Assigned {$user->name} as {$roleLabel} for branch {$branch->name} ({$branch->code})",
                null, ['branch_id' => $branch->id, 'user_id' => $user->id, 'role_id_override' => $roleId]);
        });

        app(BranchAccess::class)->forget();
        CompanyDirectoryService::clearCache();
        $this->licenses->forgetCompany($companyId);
    }

    public function updateBranchGate(int $companyId, int $branchId, array $data, int $actor): void
    {
        $branch = \App\Models\CompanyBranch::where('company_id', $companyId)->findOrFail($branchId);
        $validVerticals = array_keys(IndustryCatalog::SUBTYPES);
        $validated = validator($data, [
            'access_mode' => ['required', Rule::in(EffectiveEntitlementService::BRANCH_MODES)],
            'vertical_profile_key' => ['nullable', Rule::in($validVerticals)],
            'vertical_subtype' => 'nullable|string|max:50',
            'max_users' => 'nullable|integer|min:0',
            'max_warehouses' => 'nullable|integer|min:0',
            'suspension_reason' => 'nullable|string|max:500',
            'disable_capabilities' => 'sometimes|array',
            'disable_capabilities.*' => 'string|max:100',
            'enable_capabilities' => 'sometimes|array',
            'enable_capabilities.*' => 'string|max:100',
        ])->validate();

        $profileKey = $validated['vertical_profile_key'] ?? null;
        if ($profileKey && !$this->licenses->allowsVertical($companyId, $profileKey)) {
            throw new AuthorizationException("Vertical '{$profileKey}' is not licensed for this company.");
        }
        $subtype = $validated['vertical_subtype'] ?? null;
        if ($profileKey && $subtype && !isset(IndustryCatalog::SUBTYPES[$profileKey][$subtype])) {
            throw ValidationException::withMessages(['vertical_subtype' => 'Selected subtype does not belong to branch vertical.']);
        }

        DB::transaction(function () use ($companyId, $branch, $validated, $profileKey, $subtype, $actor) {
            $before = $branch->only(['access_mode', 'vertical_profile_key', 'vertical_subtype', 'max_users', 'max_warehouses']);
            $updates = [];
            if (Schema::hasColumn('company_branches', 'access_mode')) {
                $updates['access_mode'] = $validated['access_mode'];
                $updates['suspended_at'] = $validated['access_mode'] === 'suspended' ? now() : null;
                $updates['suspension_reason'] = $validated['access_mode'] === 'suspended' ? ($validated['suspension_reason'] ?? 'Suspended by developer') : null;
            }
            if (Schema::hasColumn('company_branches', 'vertical_profile_key')) {
                $updates['vertical_profile_key'] = $profileKey;
                $updates['vertical_subtype'] = $subtype;
            }
            if (Schema::hasColumn('company_branches', 'max_users')) {
                $updates['max_users'] = !empty($validated['max_users']) ? (int) $validated['max_users'] : null;
                $updates['max_warehouses'] = !empty($validated['max_warehouses']) ? (int) $validated['max_warehouses'] : null;
            }
            if ($updates) {
                $branch->forceFill($updates)->save();
            }

            if (Schema::hasTable('company_branch_capabilities') && (array_key_exists('disable_capabilities', $validated) || array_key_exists('enable_capabilities', $validated))) {
                DB::table('company_branch_capabilities')->where('company_id', $companyId)->where('branch_id', $branch->id)->delete();
                foreach ($validated['disable_capabilities'] ?? [] as $capKey) {
                    if (isset(CapabilityCatalog::DEFINITIONS[$capKey]) && empty(CapabilityCatalog::DEFINITIONS[$capKey][2])) {
                        DB::table('company_branch_capabilities')->insert([
                            'company_id' => $companyId, 'branch_id' => $branch->id, 'capability_key' => $capKey,
                            'mode' => 'disable', 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
                foreach ($validated['enable_capabilities'] ?? [] as $capKey) {
                    if (isset(CapabilityCatalog::DEFINITIONS[$capKey]) && $this->licenses->allowsCapability($capKey, $companyId)) {
                        DB::table('company_branch_capabilities')->updateOrInsert(
                            ['branch_id' => $branch->id, 'capability_key' => $capKey],
                            ['company_id' => $companyId, 'mode' => 'enable', 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now()]
                        );
                    }
                }
            }

            $this->recordLicenseAudit($companyId, null, $branch->id, null, $actor, 'branch_gate_updated',
                "Updated branch {$branch->name} ({$branch->code}) gate [{$validated['access_mode']}]",
                $before, $updates);
        });

        app(BranchAccess::class)->forget();
        CompanyDirectoryService::clearCache();
        $this->licenses->forgetCompany($companyId);
    }

    public function updateUserMatrix(int $companyId, int $userId, array $data, int $actor): void
    {
        $user = User::where('is_deleted', false)->findOrFail($userId);
        abort_if((bool) ($user->is_developer ?? false), 403, 'Developer logins are managed via CLI.');
        abort_unless(DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->exists(), 404);

        $validated = validator($data, [
            'member_active' => 'sometimes|boolean',
            'global_role_id' => 'nullable|integer|exists:roles,id',
            'seat_type' => ['sometimes', Rule::in(array_keys(EffectiveEntitlementService::SEAT_TYPES))],
            'ai_access_mode' => ['sometimes', Rule::in(EffectiveEntitlementService::AI_MODES)],
            'allowed_verticals' => 'nullable|array',
            'allowed_verticals.*' => Rule::in(array_keys(IndustryCatalog::SUBTYPES)),
            'branches' => 'sometimes|array',
        ])->validate();

        DB::transaction(function () use ($companyId, $userId, $user, $validated, $actor) {
            $company = Company::find($companyId);
            if ($company && Schema::hasTable('company_licenses')) {
                DB::table('company_licenses')->where('company_id', $companyId)->lockForUpdate()->first();
            }

            if (!empty($validated['global_role_id']) && DB::table('roles')->where('id', (int) $validated['global_role_id'])->where('is_active', true)->exists()) {
                $user->forceFill(['role_id' => (int) $validated['global_role_id']])->save();
            }

            if (Schema::hasColumn('company_user', 'is_active')) {
                $cuUpdate = ['updated_at' => now()];
                if (array_key_exists('member_active', $validated)) {
                    $cuUpdate['is_active'] = (bool) $validated['member_active'];
                }
                if (array_key_exists('seat_type', $validated)) {
                    $cuUpdate['seat_type'] = $validated['seat_type'];
                }
                if (array_key_exists('ai_access_mode', $validated)) {
                    $cuUpdate['ai_access_mode'] = $validated['ai_access_mode'];
                }
                if (array_key_exists('allowed_verticals', $validated)) {
                    $verts = array_values(array_unique(array_filter($validated['allowed_verticals'] ?? [])));
                    $cuUpdate['allowed_verticals_json'] = $verts ? json_encode($verts) : null;
                }
                DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->update($cuUpdate);
            }

            $validBranchIds = DB::table('company_branches')->where('company_id', $companyId)->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($validated['branches'] ?? [] as $branchId => $cfg) {
                $bid = (int) $branchId;
                if (!in_array($bid, $validBranchIds, true)) {
                    continue;
                }
                $assigned = !empty($cfg['assigned']);
                if (!$assigned) {
                    DB::table('company_user_branches')->where(['company_id' => $companyId, 'user_id' => $userId, 'branch_id' => $bid])->delete();
                    continue;
                }
                $row = ['updated_at' => now(), 'created_at' => now()];
                if (Schema::hasColumn('company_user_branches', 'is_active')) {
                    $row['is_active'] = array_key_exists('is_active', $cfg) ? (bool) $cfg['is_active'] : true;
                    $row['role_id_override'] = !empty($cfg['role_id_override']) ? (int) $cfg['role_id_override'] : null;
                    $whIds = array_values(array_filter(array_map('intval', (array) ($cfg['allowed_warehouse_ids'] ?? []))));
                    $row['allowed_warehouse_ids_json'] = array_key_exists('allowed_warehouse_ids', $cfg) && $whIds !== [] ? json_encode($whIds) : null;
                    $denials = array_values(array_filter((array) ($cfg['capability_denials'] ?? [])));
                    $row['capability_denials_json'] = $denials !== [] ? json_encode($denials) : null;
                }
                DB::table('company_user_branches')->updateOrInsert(
                    ['company_id' => $companyId, 'user_id' => $userId, 'branch_id' => $bid],
                    $row
                );
            }

            $this->recordLicenseAudit($companyId, null, null, $userId, $actor, 'user_matrix_updated',
                "Updated access matrix for user #{$userId} in company #{$companyId}", null, $validated);
        });

        app(BranchAccess::class)->forget();
        CompanyDirectoryService::clearCache();
        $this->licenses->forgetCompany($companyId);
    }

    public function approvePendingUser(int $companyId, int $userId, array $branchIds, ?int $roleId, string $seatType, int $actor): void
    {
        $user = User::where('is_deleted', false)->findOrFail($userId);
        abort_if((bool) ($user->is_developer ?? false), 403);
        $validBranches = DB::table('company_branches')->where('company_id', $companyId)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosenBranches = array_values(array_intersect(array_map('intval', $branchIds), $validBranches));
        if ($chosenBranches === []) {
            throw ValidationException::withMessages(['branch_ids' => 'Select at least one active branch of this company.']);
        }

        DB::transaction(function () use ($companyId, $user, $chosenBranches, $roleId, $seatType, $actor) {
            if (Schema::hasTable('company_licenses')) {
                DB::table('company_licenses')->where('company_id', $companyId)->lockForUpdate()->first();
            }
            $this->licenses->assertCanAddUser($companyId);
            foreach ($chosenBranches as $bid) {
                $this->licenses->assertCanAddUserToBranch($companyId, $bid);
            }

            $updates = ['is_active' => true];
            if ($roleId && DB::table('roles')->where('id', $roleId)->where('is_active', true)->exists()) {
                $updates['role_id'] = $roleId;
            }
            $user->forceFill($updates)->save();

            DB::table('company_user')->updateOrInsert(
                ['company_id' => $companyId, 'user_id' => $user->id],
                array_filter([
                    'is_default' => !DB::table('company_user')->where('user_id', $user->id)->where('is_default', true)->exists(),
                    'is_active' => Schema::hasColumn('company_user', 'is_active') ? true : null,
                    'seat_type' => Schema::hasColumn('company_user', 'seat_type') ? $seatType : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ], fn ($v) => $v !== null)
            );
            foreach ($chosenBranches as $bid) {
                DB::table('company_user_branches')->updateOrInsert(
                    ['company_id' => $companyId, 'user_id' => $user->id, 'branch_id' => $bid],
                    ['created_at' => now(), 'updated_at' => now()]
                );
            }
            $this->recordLicenseAudit($companyId, null, null, $user->id, $actor, 'user_activated',
                "Activated pending user {$user->name} ({$user->email}) into company #{$companyId}", null, ['branches' => $chosenBranches]);
        });

        app(BranchAccess::class)->forget();
        CompanyDirectoryService::clearCache();
        $this->licenses->forgetCompany($companyId);
    }

    public function grantAllDevelopersAccess(int $companyId): void
    {
        if (!Schema::hasColumn('users', 'is_developer')) {
            return;
        }
        $developerIds = User::where('is_deleted', false)->where('is_developer', true)->pluck('id');
        $changed = false;
        foreach ($developerIds as $devId) {
            if ($this->grantUserToCompany((int) $devId, $companyId, false)) {
                $changed = true;
            }
        }
        if ($changed) {
            CompanyDirectoryService::clearCache();
        }
    }

    private function grantUserToCompany(int $userId, int $companyId, bool $isDefault, string $seatType = 'standard_operator'): bool
    {
        $changed = false;
        if (!DB::table('company_user')->where(['company_id' => $companyId, 'user_id' => $userId])->exists()) {
            $hasDefault = DB::table('company_user')->where('user_id', $userId)->where('is_default', true)->exists();
            $row = [
                'company_id' => $companyId,
                'user_id' => $userId,
                'is_default' => $isDefault && !$hasDefault,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('company_user', 'seat_type')) {
                $row['seat_type'] = $seatType;
            }
            DB::table('company_user')->insert($row);
            $changed = true;
        }
        foreach (DB::table('company_branches')->where('company_id', $companyId)->where('is_active', true)->pluck('id') as $branchId) {
            if (!DB::table('company_user_branches')->where(['company_id' => $companyId, 'user_id' => $userId, 'branch_id' => $branchId])->exists()) {
                DB::table('company_user_branches')->insert([
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'branch_id' => $branchId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $changed = true;
            }
        }

        return $changed;
    }

    private function recordLicenseAudit(
        ?int $companyId,
        ?int $groupId,
        ?int $branchId,
        ?int $targetUserId,
        int $actor,
        string $action,
        string $summary,
        ?array $before,
        ?array $after,
    ): void {
        if (!Schema::hasTable('company_license_audits')) {
            return;
        }
        $row = [
            'company_id' => $companyId,
            'actor_id' => $actor,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 255),
            'before_json' => $before ? json_encode($before) : null,
            'after_json' => $after ? json_encode($after) : null,
            'created_at' => now(),
        ];
        if (Schema::hasColumn('company_license_audits', 'company_group_id')) {
            $row['company_group_id'] = $groupId;
            $row['branch_id'] = $branchId;
            $row['target_user_id'] = $targetUserId;
            $row['ip_address'] = request()?->ip();
        }
        DB::table('company_license_audits')->insert($row);
    }
}

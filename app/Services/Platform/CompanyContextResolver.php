<?php

namespace App\Services\Platform;

use App\Models\Accounting\FiscalYear;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyContextResolver
{
    public function resolve(
        int $userId,
        ?int $companyId = null,
        ?int $branchId = null,
        ?int $financialYearId = null,
        ?string $businessDate = null,
    ): CompanyContext {
        $company = $this->authorizedCompany($userId, $companyId);
        $companyId = $company->id;

        $conn = DB::connection();
        $schema = app(\App\Support\Database\SchemaCache::class);

        $branches = $company->branches()->where('is_active', true)
            ->when($schema->hasColumn($conn, 'company_branches', 'access_mode'), fn ($q) => $q->where('access_mode', '!=', 'suspended'))
            ->whereIn('id', DB::table('company_user_branches')->select('branch_id')
                ->where('company_id', $companyId)->where('user_id', $userId)
                ->when($schema->hasColumn($conn, 'company_user_branches', 'is_active'), fn ($q) => $q->where('is_active', true)));
        if ($branchId === null) {
            $authorized = (clone $branches)->get();
            if ($authorized->count() !== 1) {
                throw ValidationException::withMessages(['branch_id' => 'Select an authorized branch.']);
            }
            $branchId = $authorized->sole()->id;
        } elseif (!(clone $branches)->whereKey($branchId)->exists()) {
            throw new AuthorizationException('Branch access denied.');
        }

        $user = User::find($userId);
        if ($user && !MenuSwitches::isDeveloper($user) && $schema->hasColumn($conn, 'company_user', 'allowed_verticals_json')) {
            $membership = DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->first();
            if ($membership && $membership->allowed_verticals_json !== null) {
                $allowedVerts = json_decode((string) $membership->allowed_verticals_json, true);
                if (is_array($allowedVerts) && !in_array('*', $allowedVerts, true)) {
                    $branchVert = $schema->hasColumn($conn, 'company_branches', 'vertical_profile_key')
                        ? DB::table('company_branches')->where('company_id', $companyId)->where('id', $branchId)->value('vertical_profile_key')
                        : null;
                    $activeVertical = $branchVert ?: ($schema->hasTable($conn, 'company_industry_settings')
                        ? DB::table('company_industry_settings')->where('company_id', $companyId)->value('profile_key')
                        : null) ?: 'general_trading';
                    if (!in_array($activeVertical, $allowedVerts, true)) {
                        throw new AuthorizationException("Access to vertical '{$activeVertical}' is restricted for your account.");
                    }
                }
            }
        }

        $years = $company->fiscalYears();
        if ($financialYearId !== null) {
            $year = $years->whereKey($financialYearId)->first();
            if (!$year) {
                throw new AuthorizationException('Financial year access denied.');
            }
            if ($businessDate !== null) {
                $this->assertWithinYear($year, $this->date($businessDate));
            }
        } else {
            $date = $businessDate === null ? CarbonImmutable::now($company->timezone)->toDateString() : $this->date($businessDate);
            $matches = $years->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->get();
            if ($matches->count() !== 1) {
                throw new \App\Exceptions\CompanyFinancialYearSetupRequired($companyId);
            }
            $year = $matches->sole();
        }

        // Historical reads are allowed even when the year is closed.
        return new CompanyContext($companyId, $branchId, $year->id);
    }

    /** Revalidate explicit or request context for every service caller, including non-HTTP jobs. */
    public function forActor(?CompanyContext $context = null, ?int $userId = null): CompanyContext
    {
        $authenticatedId = auth()->id();
        if ($authenticatedId && $userId && (int) $authenticatedId !== $userId) {
            throw new AuthorizationException('Posting actor must match the authenticated user.');
        }
        $userId = $userId ?: $authenticatedId;
        if (!$userId) {
            throw new AuthorizationException('An authorized posting actor is required.');
        }
        $context ??= request()->attributes->get(CompanyContext::class);
        if (!$context && (request()->hasHeader('X-Company-ID') || request()->hasHeader('X-Branch-ID')
            || request()->hasHeader('X-Financial-Year-ID'))) {
            throw new AuthorizationException('Request context must be authorized by company middleware.');
        }
        return $this->resolve($userId, $context?->companyId, $context?->branchId, $context?->financialYearId);
    }

    /** Company authorization is also available before a branch/FY is configured. */
    public function authorizedCompany(int $userId, ?int $companyId = null): Company
    {
        $user = User::find($userId);
        if (!$user || !$user->is_active || $user->is_deleted) {
            throw new AuthorizationException('Active user required for company access.');
        }
        $memberships = DB::table('company_user')->where('user_id', $userId);
        if ($companyId === null) {
            $defaults = (clone $memberships)->where('is_default', true)->pluck('company_id');
            if ($defaults->count() !== 1) {
                throw ValidationException::withMessages(['company_id' => 'Select a company with an authorized membership.']);
            }
            $companyId = (int) $defaults->sole();
        }
        if (!(clone $memberships)->where('company_id', $companyId)->exists()) {
            throw new AuthorizationException('Company access denied.');
        }
        $conn = DB::connection();
        $schema = app(\App\Support\Database\SchemaCache::class);
        if ($schema->hasColumn($conn, 'company_user', 'is_active') && !MenuSwitches::isDeveloper($user)) {
            $memberActive = (clone $memberships)->where('company_id', $companyId)->value('is_active');
            if ($memberActive !== null && !(bool) $memberActive) {
                throw new AuthorizationException('User access to this company is suspended.');
            }
        }
        $company = Company::whereKey($companyId)->where('status', 'active')->first();
        if (!$company) {
            throw new AuthorizationException('Company access denied.');
        }
        if (!MenuSwitches::isDeveloper($user)) {
            $license = app(LicenseService::class)->snapshot($company->id);
            if ($license['is_blocked']) {
                throw new \App\Exceptions\CompanyLicenseBlockedException(
                    $company->id,
                    (string) $license['status'],
                    (string) ($license['block_reason'] ?: 'Company license is not active.')
                );
            }
        }
        if (!in_array($company->timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages(['company_id' => 'Company timezone requires valid setup.']);
        }

        return $company;
    }

    public function canManageFinancialYears(int $userId, int $companyId, ?int $branchId = null): bool
    {
        $membership = DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->first();
        $user = User::find($userId);
        if (!$membership || !$user || !$user->is_active || $user->is_deleted) {
            return false;
        }
        $conn = DB::connection();
        $schema = app(\App\Support\Database\SchemaCache::class);
        if ($schema->hasColumn($conn, 'company_user', 'is_active') && isset($membership->is_active) && !$membership->is_active && !MenuSwitches::isDeveloper($user)) {
            return false;
        }
        $branchId ??= request()->attributes->get(CompanyContext::class)?->branchId;
        $roleId = app(EffectiveEntitlementService::class)->effectiveRoleId($userId, $companyId, $branchId);
        // Existing RoleController/SettingController reserve administration for Admin/Owner (1/2).
        return in_array($roleId, [1, 2], true)
            && DB::table('roles')->where('id', $roleId)->where('is_active', true)->exists();
    }

    public function assertWriteAllowed(CompanyContext $context, ?int $actorId = null): void
    {
        $conn = DB::connection();
        $schema = app(\App\Support\Database\SchemaCache::class);
        $actorId ??= auth()->id();
        if ($actorId && MenuSwitches::isDeveloper(User::find($actorId))) {
            return;
        }
        if ($schema->hasColumn($conn, 'company_branches', 'access_mode')) {
            $mode = DB::table('company_branches')->where('company_id', $context->companyId)->where('id', $context->branchId)->value('access_mode');
            if ($mode === 'read_only') {
                throw new AuthorizationException('This branch is in read-only mode. Write transactions are disabled.');
            }
            if ($mode === 'suspended') {
                throw new AuthorizationException('This branch is suspended by the platform administrator.');
            }
        }
        if ($actorId && $schema->hasColumn($conn, 'company_user', 'seat_type')) {
            $seat = DB::table('company_user')->where('company_id', $context->companyId)->where('user_id', $actorId)->value('seat_type');
            if ($seat === 'auditor_readonly') {
                throw new AuthorizationException('Auditor seats are read-only and cannot post transactions.');
            }
        }
    }

    public function assertPostingDate(CompanyContext $context, string $businessDate): void
    {
        $year = FiscalYear::where('company_id', $context->companyId)->whereKey($context->financialYearId)->lockForUpdate()->first();
        if (!$year) {
            throw new AuthorizationException('Financial year access denied.');
        }
        $date = $this->date($businessDate);
        $this->assertWithinYear($year, $date);
        if ($year->is_closed || $year->status !== 'open' || ($year->lock_date && $date <= $year->lock_date->toDateString())) {
            throw ValidationException::withMessages(['business_date' => 'Financial year or business date is locked for posting.']);
        }
    }

    private function date(string $value): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            || (int) $parts[1] < 1000
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw ValidationException::withMessages(['business_date' => 'Business date must be a valid YYYY-MM-DD date.']);
        }

        return $value;
    }

    private function assertWithinYear(FiscalYear $year, string $date): void
    {
        if ($date < $year->start_date->toDateString() || $date > $year->end_date->toDateString()) {
            throw ValidationException::withMessages(['business_date' => 'Business date is outside the selected financial year.']);
        }
    }
}

<?php

namespace App\Services\Platform;

use App\Services\Industry\IndustryCatalog;
use App\Support\Database\SchemaCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Authoritative multi-axis entitlement resolver enforcing monotonic narrowing across:
 *   Subscriber / License -> Vertical -> Company -> Branch -> User Seat.
 */
class EffectiveEntitlementService
{
    public const SEAT_TYPES = [
        'tenant_admin' => 'Tenant Admin',
        'branch_manager' => 'Branch Manager',
        'standard_operator' => 'Standard Operator',
        'pos_cashier' => 'POS Cashier',
        'warehouse_clerk' => 'Warehouse Clerk',
        'accountant' => 'Accountant',
        'auditor_readonly' => 'Auditor (Read-Only)',
    ];

    public const BRANCH_MODES = ['active', 'read_only', 'suspended'];

    public const AI_MODES = ['inherit', 'none', 'read_only', 'governed_write'];

    private array $requestMemo = [];
    private array $versionMemo = [];

    public function forget(): void
    {
        $this->requestMemo = [];
        $this->versionMemo = [];
    }

    public function resolve(int $userId, int $companyId, int $branchId): EffectiveEntitlement
    {
        if (DB::transactionLevel() > 0) {
            return $this->compute($userId, $companyId, $branchId, $this->entitlementVersion($companyId));
        }

        $version = $this->entitlementVersion($companyId);
        $memoKey = "{$companyId}:{$branchId}:{$userId}:v{$version}";
        if (isset($this->requestMemo[$memoKey])) {
            return $this->requestMemo[$memoKey];
        }

        if (app()->runningUnitTests()) {
            return $this->requestMemo[$memoKey] = $this->compute($userId, $companyId, $branchId, $version);
        }

        $conn = DB::connection();
        $idHash = substr(hash('sha256', json_encode([$conn->getName(), $conn->getDatabaseName()])), 0, 12);
        $cacheKey = "entitlement:{$idHash}:c{$companyId}:b{$branchId}:u{$userId}:v{$version}";

        return $this->requestMemo[$memoKey] = Cache::remember(
            $cacheKey,
            300,
            fn () => $this->compute($userId, $companyId, $branchId, $version)
        );
    }

    public function effectiveRoleId(int $userId, int $companyId, ?int $branchId = null): int
    {
        $conn = DB::connection();
        $schema = app(SchemaCache::class);

        if ($branchId && $schema->hasTable($conn, 'company_user_branches') && $schema->hasColumn($conn, 'company_user_branches', 'role_id_override')) {
            $branchRole = DB::table('company_user_branches')
                ->where('company_id', $companyId)
                ->where('user_id', $userId)
                ->where('branch_id', $branchId)
                ->value('role_id_override');
            if ($branchRole !== null) {
                return (int) $branchRole;
            }
        }

        if ($schema->hasTable($conn, 'company_user')) {
            $companyRole = DB::table('company_user')
                ->where('company_id', $companyId)
                ->where('user_id', $userId)
                ->value('role_id_override');
            if ($companyRole !== null) {
                return (int) $companyRole;
            }
        }

        return (int) (DB::table('users')->where('id', $userId)->value('role_id') ?? 0);
    }

    public function entitlementVersion(int $companyId): int
    {
        if (isset($this->versionMemo[$companyId])) {
            return $this->versionMemo[$companyId];
        }
        $conn = DB::connection();
        $schema = app(SchemaCache::class);
        if (!$schema->hasTable($conn, 'company_licenses') || !$schema->hasColumn($conn, 'company_licenses', 'entitlement_version')) {
            return $this->versionMemo[$companyId] = 1;
        }

        return $this->versionMemo[$companyId] = (int) (DB::table('company_licenses')->where('company_id', $companyId)->value('entitlement_version') ?? 1);
    }

    public function bumpVersion(int $companyId): void
    {
        $this->requestMemo = [];
        $this->versionMemo = [];
        $conn = DB::connection();
        $schema = app(SchemaCache::class);
        if ($schema->hasTable($conn, 'company_licenses') && $schema->hasColumn($conn, 'company_licenses', 'entitlement_version')) {
            DB::table('company_licenses')->where('company_id', $companyId)->increment('entitlement_version');
        }
    }

    private function compute(int $userId, int $companyId, int $branchId, int $version): EffectiveEntitlement
    {
        $conn = DB::connection();
        $schema = app(SchemaCache::class);
        $licenses = app(LicenseService::class);

        $companySnap = app(CapabilityService::class)->companyLevelSnapshot($companyId);
        $licenseSnap = $licenses->snapshot($companyId);

        // 1. Vertical resolution: branch override -> company industry setting -> general_trading
        $companyProfile = $schema->hasTable($conn, 'company_industry_settings')
            ? DB::table('company_industry_settings')->where('company_id', $companyId)->first(['profile_key', 'subtype'])
            : null;
        $branch = $schema->hasTable($conn, 'company_branches')
            ? DB::table('company_branches')->where('company_id', $companyId)->where('id', $branchId)->first()
            : null;

        $branchVertical = ($branch && $schema->hasColumn($conn, 'company_branches', 'vertical_profile_key'))
            ? ($branch->vertical_profile_key ?: null)
            : null;
        $branchSubtype = ($branch && $schema->hasColumn($conn, 'company_branches', 'vertical_subtype'))
            ? ($branch->vertical_subtype ?: null)
            : null;

        $verticalKey = $branchVertical ?: ($companyProfile?->profile_key ?: 'general_trading');
        $verticalSubtype = $branchSubtype ?: ($companyProfile?->subtype ?: null);
        $branchAccessMode = ($branch && $schema->hasColumn($conn, 'company_branches', 'access_mode'))
            ? ($branch->access_mode ?: 'active')
            : 'active';

        // 2. Membership & User Branch overrides
        $membership = $schema->hasTable($conn, 'company_user')
            ? DB::table('company_user')->where('company_id', $companyId)->where('user_id', $userId)->first()
            : null;
        $userBranch = $schema->hasTable($conn, 'company_user_branches')
            ? DB::table('company_user_branches')->where('company_id', $companyId)->where('user_id', $userId)->where('branch_id', $branchId)->first()
            : null;

        $effectiveRoleId = $this->effectiveRoleId($userId, $companyId, $branchId);
        $seatType = ($membership && $schema->hasColumn($conn, 'company_user', 'seat_type'))
            ? ($membership->seat_type ?: 'standard_operator')
            : 'standard_operator';

        // 3. AI access mode clamped monotonically by license
        $companyAiReadOnly = (bool) ($licenseSnap['ai_limits']['read_only'] ?? true);
        $aiEnabledCompany = !empty($companySnap['ai.copilot']['enabled']);
        $userAiMode = ($membership && $schema->hasColumn($conn, 'company_user', 'ai_access_mode'))
            ? ($membership->ai_access_mode ?: 'inherit')
            : 'inherit';

        if (!$aiEnabledCompany || $userAiMode === 'none') {
            $aiAccessMode = 'none';
        } elseif ($branchAccessMode !== 'active' || $seatType === 'auditor_readonly' || $companyAiReadOnly || $userAiMode === 'read_only') {
            $aiAccessMode = 'read_only';
        } else {
            $aiAccessMode = !empty($companySnap['ai.actions']['enabled']) ? 'governed_write' : 'read_only';
        }

        // 4. Allowed warehouse intersection
        $allowedWarehouses = null;
        if ($userBranch && $schema->hasColumn($conn, 'company_user_branches', 'allowed_warehouse_ids_json')
            && $userBranch->allowed_warehouse_ids_json !== null) {
            $decoded = json_decode((string) $userBranch->allowed_warehouse_ids_json, true);
            if (is_array($decoded)) {
                $allowedWarehouses = array_values(array_map('intval', $decoded));
            }
        }

        // 5. Branch capability overrides & user capability denials
        $branchOverrides = [];
        if ($schema->hasTable($conn, 'company_branch_capabilities')) {
            $branchOverrides = DB::table('company_branch_capabilities')
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->pluck('mode', 'capability_key')
                ->all();
        }

        $userDenials = [];
        if ($userBranch && $schema->hasColumn($conn, 'company_user_branches', 'capability_denials_json')
            && !empty($userBranch->capability_denials_json)) {
            $decoded = json_decode((string) $userBranch->capability_denials_json, true);
            if (is_array($decoded)) {
                $userDenials = array_flip($decoded);
            }
        }

        // Optional branch subtype narrowing: when a branch explicitly specifies a different subtype from company,
        // non-core capabilities from OTHER subtypes of that vertical are suppressed unless explicitly enabled on branch.
        $branchSubtypeAllowed = null;
        if ($branchSubtype && isset(IndustryCatalog::SUBTYPES[$verticalKey][$branchSubtype])) {
            $basePreset = CapabilityCatalog::PROFILES[$verticalKey][1] ?? [];
            $subtypeExtras = IndustryCatalog::SUBTYPES[$verticalKey][$branchSubtype] ?? [];
            $branchSubtypeAllowed = array_flip(array_merge($basePreset, $subtypeExtras));
        }

        $verticalAllowed = $licenses->allowsVertical($companyId, $verticalKey);
        if ($membership && $schema->hasColumn($conn, 'company_user', 'allowed_verticals_json')
            && $membership->allowed_verticals_json !== null) {
            $userVerticals = json_decode((string) $membership->allowed_verticals_json, true);
            if (is_array($userVerticals) && !in_array('*', $userVerticals, true) && !in_array($verticalKey, $userVerticals, true)) {
                $verticalAllowed = false;
            }
        }

        $states = [];
        foreach (CapabilityCatalog::DEFINITIONS as $key => $def) {
            $isCore = (bool) ($def[2] ?? false);
            $companyEnabled = !empty($companySnap[$key]['enabled']);
            $companyLicensed = $licenses->allowsCapability($key, $companyId);

            if (!$companyLicensed) {
                $states[$key] = ['enabled' => false, 'reason' => 'Not licensed in company plan/contract'];
                continue;
            }
            if (!$verticalAllowed && !$isCore) {
                $states[$key] = ['enabled' => false, 'reason' => "Vertical '{$verticalKey}' not licensed"];
                continue;
            }
            if ($branchAccessMode === 'suspended' && !$isCore) {
                $states[$key] = ['enabled' => false, 'reason' => 'Branch is suspended'];
                continue;
            }

            $overrideMode = $branchOverrides[$key] ?? null;
            if ($overrideMode === 'disable' && !$isCore) {
                $states[$key] = ['enabled' => false, 'reason' => 'Disabled for this branch'];
                continue;
            }
            if (isset($userDenials[$key]) && !$isCore) {
                $states[$key] = ['enabled' => false, 'reason' => 'Denied for user in this branch'];
                continue;
            }
            if ($aiAccessMode === 'none' && str_starts_with($key, 'ai.')) {
                $states[$key] = ['enabled' => false, 'reason' => 'AI disabled for user seat'];
                continue;
            }
            if ($aiAccessMode === 'read_only' && $key === 'ai.actions') {
                $states[$key] = ['enabled' => false, 'reason' => 'Read-only AI policy active'];
                continue;
            }

            if ($overrideMode === 'enable') {
                $states[$key] = ['enabled' => true, 'reason' => null];
                continue;
            }

            if (!$companyEnabled) {
                $states[$key] = ['enabled' => false, 'reason' => 'Disabled in company settings'];
                continue;
            }

            if ($branchSubtypeAllowed !== null && !$isCore && $this->isSubtypeControlled($verticalKey, $key) && !isset($branchSubtypeAllowed[$key])) {
                $states[$key] = ['enabled' => false, 'reason' => "Not part of branch subtype '{$branchSubtype}'"];
                continue;
            }

            $states[$key] = ['enabled' => true, 'reason' => null];
        }

        // Monotonic dependency check after branch/user narrowing
        foreach (CapabilityCatalog::DEFINITIONS as $key => $def) {
            if (!$this->depsEnabled($key, $states)) {
                $states[$key] = ['enabled' => false, 'reason' => 'Missing required dependency: '.implode(', ', $def[1] ?? [])];
            }
        }

        return new EffectiveEntitlement(
            companyId: $companyId,
            branchId: $branchId,
            userId: $userId,
            verticalKey: $verticalKey,
            verticalSubtype: $verticalSubtype,
            effectiveRoleId: $effectiveRoleId,
            seatType: $seatType,
            branchAccessMode: $branchAccessMode,
            aiAccessMode: $aiAccessMode,
            capabilityStates: $states,
            allowedWarehouseIds: $allowedWarehouses,
            entitlementVersion: $version,
        );
    }

    private function isSubtypeControlled(string $verticalKey, string $capabilityKey): bool
    {
        foreach (IndustryCatalog::SUBTYPES[$verticalKey] ?? [] as $caps) {
            if (in_array($capabilityKey, $caps, true)) {
                return true;
            }
        }

        return false;
    }

    private function depsEnabled(string $key, array $states): bool
    {
        foreach (CapabilityCatalog::DEFINITIONS[$key][1] ?? [] as $dep) {
            if (empty($states[$dep]['enabled']) || !$this->depsEnabled($dep, $states)) {
                return false;
            }
        }

        return true;
    }
}

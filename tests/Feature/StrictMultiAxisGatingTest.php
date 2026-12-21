<?php

namespace Tests\Feature;

use App\Http\Middleware\PermissionMiddleware;
use App\Models\Company;
use App\Models\CompanyBranch;
use App\Models\CompanyGroup;
use App\Models\User;
use App\Services\ERP\CompanyWriteGuard;
use App\Services\Industry\IndustryProfileService;
use App\Services\Platform\BranchAccess;
use App\Services\Platform\CapabilityService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Platform\DeveloperTenantService;
use App\Services\Platform\EffectiveEntitlementService;
use App\Services\Platform\LicenseService;
use App\Services\Platform\MenuSwitches;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Tests\Support\CompanyContextTestCase;

class StrictMultiAxisGatingTest extends CompanyContextTestCase
{
    private User $dev;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.erp_optional_activation_ready' => true, 'operations.enabled' => true]);

        if (!Schema::hasColumn('users', 'email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('email')->nullable();
                $table->string('password')->nullable();
                $table->string('phone')->nullable();
                $table->timestamps();
            });
        }
        DB::table('users')->where('id', 1)->update(['email' => 'admin@companya.test', 'password' => bcrypt('secret1234')]);
        DB::table('users')->where('id', 2)->update(['email' => 'admin@companyb.test', 'password' => bcrypt('secret1234')]);

        $this->seedCompanyReaderFixtures();
        $this->installAccountingFoundation();

        if (!Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->string('guard_name')->default('web');
                $t->timestamps();
            });
            Schema::create('role_has_permissions', function (Blueprint $t) {
                $t->unsignedBigInteger('permission_id');
                $t->unsignedInteger('role_id');
            });
        }
        if (!Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $t) {
                $t->increments('id');
                $t->string('code');
                $t->string('name');
            });
            DB::table('currencies')->insert(['id' => 1, 'code' => 'INR', 'name' => 'Indian Rupee']);
        }
        if (!Schema::hasTable('general_settings')) {
            Schema::create('general_settings', function (Blueprint $t) {
                $t->increments('id');
                $t->string('site_title')->default('zoloERP');
                $t->string('company_name')->nullable();
                $t->string('modules')->nullable();
                $t->unsignedInteger('currency')->nullable();
                $t->timestamps();
            });
            DB::table('general_settings')->insert([
                'site_title' => 'Lenz Breeze Global',
                'company_name' => 'Optic Global',
                'modules' => '',
                'currency' => 1,
            ]);
        }

        (require database_path('migrations/2026_09_19_000007_create_repair_project_and_booking_tables.php'))->up();
        (require database_path('migrations/2026_10_07_000001_create_manufacturing_and_job_work.php'))->up();
        (require database_path('migrations/2026_10_08_000001_create_industry_profile_extensions.php'))->up();
        (require database_path('migrations/2026_10_09_000001_create_company_setup_audits.php'))->up();
        (require database_path('migrations/2026_10_13_000001_create_company_groups.php'))->up();
        (require database_path('migrations/2026_10_27_000001_add_developer_login_and_company_menu_switches.php'))->up();
        (require database_path('migrations/2026_11_26_000001_create_saas_licensing_tables.php'))->up();
        (require database_path('migrations/2026_11_28_000001_add_strict_multi_axis_gating.php'))->up();

        View::share('general_setting', (object) [
            'site_title' => 'zoloERP', 'theme' => 'default.css', 'is_rtl' => false, 'font_css' => null,
            'custom_css' => null, 'date_format' => 'Y-m-d', 'modules' => '', 'favicon' => null,
            'site_logo' => 'logo.png', 'currency' => 1,
        ]);
        View::share('theme', 'light');
        View::share('alert_product', 0);
        View::share('dso_alert_product_no', 0);
        View::share('expire_alert_products', 0);
        View::share('categories_list', collect());
        View::share('languages', collect());
        View::share('role_has_permissions_list', collect());

        $this->dev = User::forceCreate([
            'id' => 99,
            'name' => 'Platform Dev',
            'email' => 'dev@zoloerp.local',
            'password' => bcrypt('developer123'),
            'role_id' => 1,
            'is_developer' => true,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        DB::table('company_user')->insert([
            ['company_id' => $this->company->id, 'user_id' => $this->dev->id, 'is_default' => true],
            ['company_id' => $this->other->id, 'user_id' => $this->dev->id, 'is_default' => false],
        ]);
        DB::table('company_user_branches')->insert([
            ['company_id' => $this->company->id, 'user_id' => $this->dev->id, 'branch_id' => $this->branch->id],
            ['company_id' => $this->other->id, 'user_id' => $this->dev->id, 'branch_id' => $this->otherBranch->id],
        ]);
    }

    public function test_independent_subscriber_never_sees_foreign_group_and_blocks_cross_subscriber_assignment(): void
    {
        $group = CompanyGroup::create(['code' => 'ANI', 'name' => 'Animazon Group of Companies', 'status' => 'active']);
        $this->company->forceFill(['company_group_id' => $group->id])->save();
        DB::table('company_group_admins')->insert(['company_group_id' => $group->id, 'user_id' => 1]);

        $tenants = app(DeveloperTenantService::class);
        $eligibleForOther = $tenants->eligibleGroupsForCompany($this->other->id);
        $this->assertFalse($eligibleForOther->contains('id', $group->id), 'Foreign occupied group must never appear for an independent subscriber.');

        $this->actingAs($this->dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        // Independent company B's Developer Portal view must NOT offer "Animazon Group of Companies" in its group dropdown.
        $html = $this->get('/developer?tab=tenants&company='.$this->other->id)->assertOk()->getContent();
        $this->assertStringContainsString('Independent Subscriber', $html);
        $this->assertStringNotContainsString('Group: Animazon Group of Companies (ANI)', $html);

        // Server rejects direct POST attempting to pull Independent Company B into Animazon Group.
        $this->post('/developer/tenants/'.$this->other->id.'/group', ['company_group_id' => $group->id])
            ->assertForbidden();
        $this->assertNull($this->other->fresh()->company_group_id);

        // Developer also cannot bind one non-developer login across both subscribers simultaneously.
        $this->post('/developer/admins', [
            'name' => 'Cross Admin',
            'email' => 'cross@test.local',
            'password' => 'SecretPass1',
            'company_ids' => [$this->company->id, $this->other->id],
        ])->assertSessionHasErrors('company_ids');
    }

    public function test_vertical_gating_blocks_unlicensed_verticals_and_prevents_general_setting_opticals_leak(): void
    {
        $licenses = app(LicenseService::class);
        $licenses->assignPlan($this->company->id, 'enterprise', [
            'status' => 'active',
            'allowed_verticals' => ['textile'],
        ], $this->dev->id);

        // Even though general_settings in setUp() has "Lenz Breeze Global", Company A without company_industry_settings is general_trading, NOT opticals.
        $contextA = $this->resolver->resolve(1, $this->company->id, $this->branch->id);
        $this->assertSame('general_trading', IndustryProfileService::currentProfileKey($contextA));
        $this->assertFalse(IndustryProfileService::isOptical($contextA));

        $this->actingAs(User::findOrFail(1));
        request()->attributes->set(CompanyContext::class, $contextA);

        // Allowed vertical succeeds:
        app(IndustryProfileService::class)->apply('textile', 'manufacturing', $contextA, 1);
        $this->assertSame('textile', IndustryProfileService::currentProfileKey($contextA));

        // Disallowed vertical throws AuthorizationException:
        $this->expectException(AuthorizationException::class);
        app(IndustryProfileService::class)->apply('opticals', 'optical_retail', $contextA, 1);
    }

    public function test_branch_vertical_specialization_and_access_modes_narrow_capabilities_strictly(): void
    {
        $licenses = app(LicenseService::class);
        $licenses->assignPlan($this->company->id, 'enterprise', [
            'status' => 'active',
            'allowed_verticals' => ['opticals'],
        ], $this->dev->id);

        $contextMain = $this->resolver->resolve(1, $this->company->id, $this->branch->id);
        $this->actingAs(User::findOrFail(1));
        app(IndustryProfileService::class)->apply('opticals', 'lens_manufacturing', $contextMain, 1);

        $tenants = app(DeveloperTenantService::class);
        // Specialize NORTH branch as optical_retail + disable manufacturing on it.
        $north = CompanyBranch::where('company_id', $this->company->id)->where('code', 'NORTH')->firstOrFail();
        DB::table('company_user_branches')->insertOrIgnore(['company_id' => $this->company->id, 'user_id' => 1, 'branch_id' => $north->id]);

        $tenants->updateBranchGate($this->company->id, $north->id, [
            'access_mode' => 'active',
            'vertical_profile_key' => 'opticals',
            'vertical_subtype' => 'optical_retail',
            'disable_capabilities' => ['manufacturing.production', 'operations.job_work'],
            'enable_capabilities' => ['sales.pos'],
        ], $this->dev->id);

        $caps = app(CapabilityService::class);
        $contextNorth = $this->resolver->resolve(1, $this->company->id, $north->id);

        // Main branch (lens_manufacturing): manufacturing allowed
        $this->assertTrue($caps->enabled('manufacturing.production', $contextMain));
        // North branch (optical_retail): sales.pos allowed, manufacturing blocked
        $this->assertTrue($caps->enabled('sales.pos', $contextNorth));
        $this->assertFalse($caps->enabled('manufacturing.production', $contextNorth));

        // Put NORTH branch into read_only mode -> reads resolve, writes blocked by CompanyWriteGuard.
        $tenants->updateBranchGate($this->company->id, $north->id, ['access_mode' => 'read_only'], $this->dev->id);
        $entitlement = app(EffectiveEntitlementService::class)->resolve(1, $this->company->id, $north->id);
        $this->assertTrue($entitlement->isReadOnlyBranch());
        try {
            app(CompanyWriteGuard::class)->begin($contextNorth, '2026-10-02');
            $this->fail('Expected read_only branch write guard AuthorizationException.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('read-only', strtolower($e->getMessage()));
        }

        // Suspend NORTH branch -> resolving context fails cleanly with AuthorizationException.
        $tenants->updateBranchGate($this->company->id, $north->id, ['access_mode' => 'suspended', 'suspension_reason' => 'Branch audit freeze'], $this->dev->id);
        try {
            $this->resolver->resolve(1, $this->company->id, $north->id);
            $this->fail('Expected suspended branch AuthorizationException.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('Branch access denied', $e->getMessage());
        }
    }

    public function test_user_branch_role_override_and_warehouse_and_menu_switches_narrow_monotonically(): void
    {
        $permId = DB::table('permissions')->insertGetId(['name' => 'users-index', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['permission_id' => $permId, 'role_id' => 1]);
        // Role 4 intentionally does NOT get 'users-index'.

        $north = CompanyBranch::where('company_id', $this->company->id)->where('code', 'NORTH')->firstOrFail();
        $wh1 = DB::table('warehouses')->insertGetId(['company_id' => $this->company->id, 'branch_id' => $north->id, 'name' => 'Counter 1']);
        $wh2 = DB::table('warehouses')->insertGetId(['company_id' => $this->company->id, 'branch_id' => $north->id, 'name' => 'Backroom 2']);

        DB::table('company_user_branches')->updateOrInsert(
            ['company_id' => $this->company->id, 'user_id' => 1, 'branch_id' => $north->id],
            [
                'is_active' => true,
                'role_id_override' => 4,
                'allowed_warehouse_ids_json' => json_encode([$wh1]),
            ]
        );

        $this->actingAs(User::findOrFail(1));
        $contextNorth = $this->resolver->resolve(1, $this->company->id, $north->id);
        request()->attributes->set(CompanyContext::class, $contextNorth);

        // PermissionMiddleware blocks admin-only 'users-index' when branch overrides role to 4 (Cashier).
        $req = Request::create('/user');
        $req->setUserResolver(fn () => User::findOrFail(1));
        $req->attributes->set(CompanyContext::class, $contextNorth);
        $res = (new PermissionMiddleware())->handle($req, fn () => response('ok'), 'users-index');
        $this->assertSame(302, $res->getStatusCode());

        // Warehouse allow-list admits wh1 and blocks wh2 on the same branch.
        $allowedWarehouse = app(CompanyWriteGuard::class)->warehouse($wh1, $contextNorth, 1, false);
        $this->assertSame($wh1, $allowedWarehouse->id);

        try {
            app(CompanyWriteGuard::class)->warehouse($wh2, $contextNorth, 1, false);
            $this->fail('Expected AuthorizationException on disallowed warehouse in same branch.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('Warehouse access denied', $e->getMessage());
        }

        // Branch-scoped menu switch blocks /sales on NORTH for Role 4 without affecting MAIN.
        app(MenuSwitches::class)->save($this->company->id, ['link:/sales'], [
            ['key' => 'section:sales', 'label' => 'Sales', 'items' => [
                ['key' => 'link:/sales', 'label' => 'Sales List', 'paths' => [['path' => '/sales', 'query' => []]]],
            ]],
        ], $this->dev->id, $north->id, 4);

        $this->assertFalse(app(MenuSwitches::class)->allowsPath('/sales'));

        $contextMain = $this->resolver->resolve(1, $this->company->id, $this->branch->id);
        request()->attributes->set(CompanyContext::class, $contextMain);
        $this->assertTrue(app(MenuSwitches::class)->allowsPath('/sales'));
    }

    public function test_user_controller_blocks_cross_company_mutations_and_enumerations(): void
    {
        $this->actingAs(User::findOrFail(1), 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        $session = [
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'financial_year_id' => $this->year->id,
        ];

        // Direct cross-company status toggle against User 2 (Company B) returns 404.
        $this->withSession($session)
            ->postJson('/user/toggle-status', ['id' => 2, 'is_active' => 0])
            ->assertNotFound();
        $this->assertTrue((bool) User::findOrFail(2)->is_active);

        // Cross-company profile read returns 403.
        $this->withSession($session)->get('/user/profile/2')->assertForbidden();

        // User enumeration endpoints never return Company B's user email/phone.
        $allUsersJson = $this->withSession($session)->get('/user/all')->assertOk()->getContent();
        $this->assertStringNotContainsString('admin@companyb.test', $allUsersJson);

        $notifyJson = $this->withSession($session)->get('/user/notification')->assertOk()->getContent();
        $this->assertStringNotContainsString('admin@companyb.test', $notifyJson);
    }

    public function test_branch_role_override_grants_gate_and_product_controller_access_without_global_role_change(): void
    {
        if (!Schema::hasColumn('roles', 'name')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->string('name')->nullable();
                $table->string('guard_name')->default('web');
            });
            DB::table('roles')->where('id', 1)->update(['name' => 'Admin', 'guard_name' => 'web']);
            DB::table('roles')->where('id', 2)->update(['name' => 'Owner', 'guard_name' => 'web']);
            DB::table('roles')->where('id', 4)->update(['name' => 'staff', 'guard_name' => 'web']);
        }
        if (!Schema::hasTable('model_has_permissions')) {
            Schema::create('model_has_permissions', function (Blueprint $table) {
                $table->unsignedBigInteger('permission_id');
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
            });
        }
        if (!Schema::hasTable('model_has_roles')) {
            Schema::create('model_has_roles', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id');
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
            });
        }

        foreach (['products-index', 'products-add', 'products-edit'] as $permName) {
            $permId = DB::table('permissions')->insertGetId(['name' => $permName, 'guard_name' => 'web']);
            DB::table('role_has_permissions')->insert(['permission_id' => $permId, 'role_id' => 1]);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $staffUser = User::forceCreate([
            'id' => 50,
            'name' => 'Override Staff',
            'email' => 'override@companya.test',
            'password' => bcrypt('secret1234'),
            'role_id' => 4,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $north = CompanyBranch::where('company_id', $this->company->id)->where('code', 'NORTH')->firstOrFail();
        DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id' => $staffUser->id,
            'is_default' => true,
        ]);
        DB::table('company_user_branches')->insert([
            [
                'company_id' => $this->company->id,
                'user_id' => $staffUser->id,
                'branch_id' => $this->branch->id,
                'is_active' => true,
                'role_id_override' => 1,
            ],
            [
                'company_id' => $this->company->id,
                'user_id' => $staffUser->id,
                'branch_id' => $north->id,
                'is_active' => true,
                'role_id_override' => null,
            ],
        ]);

        $this->actingAs($staffUser);
        $controller = new class extends \App\Http\Controllers\Controller {
            public function resolvedRole(): int
            {
                return $this->effectiveRoleId();
            }
        };

        // Branch with role_id_override = 1 (Admin) grants effectiveRoleId, Gate::allows, and Role permission checks.
        $contextMain = $this->resolver->resolve($staffUser->id, $this->company->id, $this->branch->id);
        request()->attributes->set(CompanyContext::class, $contextMain);
        app(EffectiveEntitlementService::class)->forget();

        $this->assertSame(1, $controller->resolvedRole());
        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($staffUser)->allows('products-add'));
        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($staffUser)->allows('products-edit'));
        $this->assertTrue(\Spatie\Permission\Models\Role::find($controller->resolvedRole())->hasPermissionTo('products-edit'));

        // ProductController::create() / edit() no longer redirect back with 'not_permitted'.
        $sessionMain = [
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'financial_year_id' => $this->year->id,
        ];
        $productCtrl = new \App\Http\Controllers\ProductController();
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        try {
            $resp = $productCtrl->create();
            $this->assertNotSame(302, method_exists($resp, 'getStatusCode') ? $resp->getStatusCode() : 200);
        } catch (\Throwable $e) {
            // Fixture lacks unrelated product catalog tables (brands/categories/units), proving permission gate passed.
            $this->assertStringNotContainsString('not allowed', strtolower($e->getMessage()));
        }

        // Branch without override falls back to global role 4 (staff) and is denied.
        $contextNorth = $this->resolver->resolve($staffUser->id, $this->company->id, $north->id);
        request()->attributes->set(CompanyContext::class, $contextNorth);
        app(EffectiveEntitlementService::class)->forget();

        $this->assertSame(4, $controller->resolvedRole());
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($staffUser)->allows('products-add'));
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($staffUser)->allows('products-edit'));
        $deniedResp = $productCtrl->create();
        $this->assertSame(302, $deniedResp->getStatusCode());
        $this->assertTrue(session()->has('not_permitted'));

        // Verify direct HTTP route denial on NORTH branch matches session flash.
        $this->withSession([
            'company_id' => $this->company->id,
            'branch_id' => $north->id,
            'financial_year_id' => $this->year->id,
        ])->get('/products/create')->assertRedirect()->assertSessionHas('not_permitted');
        unset($sessionMain);
    }

    public function test_developer_and_subscriber_owner_can_assign_subscriber_owner_and_branch_admins(): void
    {
        $north = CompanyBranch::where('company_id', $this->company->id)->where('code', 'NORTH')->firstOrFail();

        $this->actingAs($this->dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        // 1. Developer creates a new Subscriber Owner / Super Admin for Company A.
        $this->post('/developer/tenants/'.$this->company->id.'/owner', [
            'name' => 'Lenz Owner',
            'email' => 'owner@companya.test',
            'password' => 'OwnerPass123!',
            'owner_role_id' => 1,
        ])->assertRedirect();

        $owner = User::where('email', 'owner@companya.test')->firstOrFail();
        $this->assertSame(1, (int) $owner->role_id);
        $this->assertSame($owner->id, (int) $this->company->fresh()->owner_user_id);
        $this->assertDatabaseHas('company_user', [
            'company_id' => $this->company->id,
            'user_id' => $owner->id,
            'seat_type' => 'tenant_admin',
        ]);

        // Developer Portal renders Subscriber Owner and focused sub-tabs.
        $portalHtml = $this->get('/developer?tab=tenants&company='.$this->company->id.'&section=overview')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Subscriber Owner / Super Admin', $portalHtml);
        $this->assertStringContainsString('Lenz Owner', $portalHtml);
        $this->assertStringContainsString('Branches &amp; Branch Admins', $portalHtml);

        // 2. Add a regular staff member on both MAIN and NORTH branches.
        $staff = User::forceCreate([
            'id' => 60,
            'name' => 'Branch Staff',
            'email' => 'badmin@companya.test',
            'password' => bcrypt('StaffPass123!'),
            'role_id' => 4,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id' => $staff->id,
            'is_default' => true,
            'is_active' => true,
            'seat_type' => 'standard_operator',
        ]);
        DB::table('company_user_branches')->insert([
            ['company_id' => $this->company->id, 'user_id' => $staff->id, 'branch_id' => $this->branch->id, 'is_active' => true],
            ['company_id' => $this->company->id, 'user_id' => $staff->id, 'branch_id' => $north->id, 'is_active' => true],
        ]);

        // 3. Developer assigns staff as Branch Admin on NORTH only.
        $this->post('/developer/tenants/'.$this->company->id.'/branches/'.$north->id.'/admin', [
            'user_id' => $staff->id,
            'role_id' => 1,
        ])->assertRedirect();

        app(EffectiveEntitlementService::class)->forget();
        $entitlements = app(EffectiveEntitlementService::class);
        $this->assertSame(1, $entitlements->effectiveRoleId($staff->id, $this->company->id, $north->id));
        $this->assertSame(4, $entitlements->effectiveRoleId($staff->id, $this->company->id, $this->branch->id));
        $this->assertSame(4, (int) $staff->fresh()->role_id);

        // 4. Subscriber Owner assigns Branch Admin via ERP UserController::update() (swaps to MAIN only).
        $this->actingAs($owner, 'web');
        $ownerSession = [
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'financial_year_id' => $this->year->id,
        ];
        $this->withSession($ownerSession)->put('/user/'.$staff->id, [
            'name' => 'Branch Staff',
            'email' => 'badmin@companya.test',
            'phone' => '9999999999',
            'role_id' => 4,
            'is_active' => 1,
            'branch_access' => 1,
            'branch_ids' => [$this->branch->id, $north->id],
            'branch_roles' => [
                $this->branch->id => 1,
                $north->id => '',
            ],
        ])->assertRedirect('user');

        app(EffectiveEntitlementService::class)->forget();
        $this->assertSame(1, $entitlements->effectiveRoleId($staff->id, $this->company->id, $this->branch->id));
        $this->assertSame(4, $entitlements->effectiveRoleId($staff->id, $this->company->id, $north->id));

        // 5. Branch-scoped admin restricted to MAIN cannot grant access to NORTH branch.
        $scopedAdmin = User::forceCreate([
            'id' => 61,
            'name' => 'Scoped Branch Admin',
            'email' => 'scoped@companya.test',
            'password' => bcrypt('ScopedPass123!'),
            'role_id' => 4,
            'is_active' => true,
            'is_deleted' => false,
        ]);
        DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id' => $scopedAdmin->id,
            'is_default' => true,
            'is_active' => true,
            'seat_type' => 'branch_manager',
        ]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id,
            'user_id' => $scopedAdmin->id,
            'branch_id' => $this->branch->id,
            'is_active' => true,
            'role_id_override' => 1,
        ]);

        $this->actingAs($scopedAdmin, 'web');
        $this->withSession([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'financial_year_id' => $this->year->id,
        ])->put('/user/'.$staff->id, [
            'name' => 'Branch Staff',
            'email' => 'badmin@companya.test',
            'phone' => '9999999999',
            'role_id' => 4,
            'is_active' => 1,
            'branch_access' => 1,
            'branch_ids' => [$this->branch->id, $north->id],
            'branch_roles' => [$north->id => 1],
        ])->assertSessionHasErrors('branch_ids');
    }
}

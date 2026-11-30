<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Platform\CompanyLicenseAudit;
use App\Models\Platform\SaasPlan;
use App\Models\User;
use App\Services\ERP\SaleService;
use App\Services\Platform\CapabilityCatalog;
use App\Services\Platform\CapabilityService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyDirectoryService;
use App\Services\Platform\CompanySetupService;
use App\Services\Platform\LicenseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CompanyContextTestCase;

class DeveloperLicensingPortalTest extends CompanyContextTestCase
{
    private CompanyContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config(['app.erp_optional_activation_ready' => true]);

        if (!Schema::hasColumn('users', 'email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('email')->nullable();
                $table->string('password')->nullable();
                $table->string('phone')->nullable();
                $table->string('company_name')->nullable();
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
        (require database_path('migrations/2026_09_19_000007_create_repair_project_and_booking_tables.php'))->up();
        (require database_path('migrations/2026_10_07_000001_create_manufacturing_and_job_work.php'))->up();
        (require database_path('migrations/2026_10_08_000001_create_industry_profile_extensions.php'))->up();
        (require database_path('migrations/2026_10_09_000001_create_company_setup_audits.php'))->up();
        (require database_path('migrations/2026_10_13_000001_create_company_groups.php'))->up();
        (require database_path('migrations/2026_10_16_000001_add_profile_to_companies.php'))->up();
        (require database_path('migrations/2026_10_27_000001_add_developer_login_and_company_menu_switches.php'))->up();
        (require database_path('migrations/2026_11_26_000001_create_saas_licensing_tables.php'))->up();
        (require database_path('migrations/2026_11_29_000001_create_saas_registration_orders_table.php'))->up();

        foreach (['address' => fn (Blueprint $t) => $t->text('address')->nullable(), 'is_active' => fn (Blueprint $t) => $t->boolean('is_active')->default(true)] as $col => $add) {
            if (!Schema::hasColumn('warehouses', $col)) {
                Schema::table('warehouses', $add);
            }
        }
        if (!Schema::hasColumn('units', 'unit_code')) {
            Schema::table('units', function (Blueprint $t) {
                $t->string('unit_code')->nullable();
                $t->string('unit_name')->nullable();
                $t->string('base_unit')->nullable();
                $t->string('operator')->nullable();
                $t->double('operation_value')->nullable();
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }
        if (!Schema::hasColumn('billers', 'company_id')) {
            Schema::table('billers', function (Blueprint $t) {
                $t->unsignedBigInteger('company_id')->nullable();
                $t->boolean('is_active')->default(true);
            });
        }
        if (!Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table) {
                $table->increments('id');
                $table->string('code');
                $table->string('name');
            });
            DB::table('currencies')->insert(['id' => 1, 'code' => 'INR', 'name' => 'Indian Rupee']);
        }
        if (!Schema::hasTable('general_settings')) {
            Schema::create('general_settings', function (Blueprint $table) {
                $table->increments('id');
                $table->string('site_title')->default('zoloERP');
                $table->string('modules')->nullable();
                $table->unsignedInteger('currency')->nullable();
                $table->string('theme')->default('default.css');
                $table->boolean('is_rtl')->default(false);
                $table->text('font_css')->nullable();
                $table->timestamps();
            });
            DB::table('general_settings')->insert(['site_title' => 'zoloERP', 'modules' => '', 'currency' => 1]);
        }

        View::share('general_setting', (object) [
            'site_title' => 'zoloERP',
            'theme' => 'default.css',
            'is_rtl' => false,
            'font_css' => null,
            'custom_css' => null,
            'date_format' => 'Y-m-d',
            'modules' => '',
            'favicon' => null,
            'site_logo' => 'logo.png',
            'currency' => 1,
        ]);
        View::share('theme', 'light');
        View::share('alert_product', 0);
        View::share('dso_alert_product_no', 0);
        View::share('expire_alert_products', 0);
        View::share('categories_list', collect());
        View::share('languages', collect());
        View::share('role_has_permissions_list', collect());

        $this->context = $this->resolver->resolve(1);
    }

    private function makeDeveloperUser(): User
    {
        $dev = User::forceCreate([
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
            ['company_id' => $this->company->id, 'user_id' => $dev->id, 'is_default' => true],
            ['company_id' => $this->other->id, 'user_id' => $dev->id, 'is_default' => false],
        ]);
        DB::table('company_user_branches')->insert([
            ['company_id' => $this->company->id, 'user_id' => $dev->id, 'branch_id' => $this->branch->id],
            ['company_id' => $this->other->id, 'user_id' => $dev->id, 'branch_id' => $this->otherBranch->id],
        ]);

        return $dev;
    }

    public function test_migration_is_idempotent_and_seeds_all_five_saas_plans(): void
    {
        (require database_path('migrations/2026_11_26_000001_create_saas_licensing_tables.php'))->up();
        $this->assertSame(5, SaasPlan::count());
        $enterprise = SaasPlan::where('code', 'enterprise')->firstOrFail();
        $this->assertCount(count(CapabilityCatalog::DEFINITIONS), $enterprise->modules_json);
    }

    public function test_non_developer_cannot_open_developer_portal_or_mutate_licenses(): void
    {
        $this->actingAs(User::findOrFail(1), 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        $this->get('/developer')->assertForbidden();
        $this->post('/developer/tenants/'.$this->company->id.'/plan', ['saas_plan' => 'enterprise'])->assertForbidden();
        $this->post('/developer/plans', ['name' => 'Hack Plan', 'billing_cycle' => 'monthly'])->assertForbidden();
    }

    public function test_developer_portal_renders_all_tabs_and_all_37_modules(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        $tenantsHtml = $this->get('/developer?tab=tenants&company='.$this->company->id)->assertOk();
        $tenantsHtml->assertSee('Developer Portal')->assertSee('Module Licensing');
        foreach (array_keys(CapabilityCatalog::DEFINITIONS) as $key) {
            $tenantsHtml->assertSee($key);
        }

        $this->get('/developer?tab=plans')->assertOk()->assertSee('Enterprise All-Modules');
        $this->get('/developer?tab=admins')->assertOk()->assertSee('Tenant Admin Logins');
        $this->get('/developer?tab=modules')->assertOk()->assertSee('Complete ERP & AI Module Catalog');
        $this->get('/developer?tab=audits')->assertOk()->assertSee('Licensing, Group &amp; Lifecycle Audit Log', false);
    }

    public function test_plan_assignment_and_module_licensing_enforce_api_and_lock_company_admin_bypass(): void
    {
        $dev = $this->makeDeveloperUser();
        $licenses = app(LicenseService::class);
        $capabilities = app(CapabilityService::class);

        // Assign Starter plan (does not include manufacturing.production or operations.water_logistics).
        $licenses->assignPlan($this->company->id, 'starter', [], $dev->id);

        $this->assertTrue($capabilities->enabled('core.sales', $this->company->id));
        $this->assertTrue($capabilities->enabled('sales.pos', $this->company->id));
        $this->assertFalse($capabilities->enabled('manufacturing.production', $this->company->id));
        $this->assertFalse($capabilities->enabled('operations.water_logistics', $this->company->id));

        // Company admin cannot self-enable an unlicensed module via API or legacy addon toggle.
        Sanctum::actingAs(User::findOrFail(1));
        $this->putJson('/api/v1/company-context/capabilities/manufacturing.production', ['enabled' => true])->assertForbidden();
        $this->getJson('/api/v1/company-context/license')->assertOk()->assertJsonPath('data.license.plan.code', 'starter');

        $this->actingAs(User::findOrFail(1), 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        $this->postJson('/addon/toggle', ['key' => 'water_logistics'])->assertForbidden();

        // Developer grants operations.water_logistics as add-on (automatically grants dependency sales.route_distribution).
        $this->actingAs($dev, 'web');
        $this->post('/developer/tenants/'.$this->company->id.'/modules', [
            'modules' => ['sales.pos', 'operations.water_logistics'],
            'expiries' => ['operations.water_logistics' => '2026-10-10'],
        ])->assertRedirect();

        Cache::flush();
        $this->assertTrue($capabilities->enabled('operations.water_logistics', $this->company->id));
        $this->assertTrue($capabilities->enabled('sales.route_distribution', $this->company->id));
        $this->assertFalse($capabilities->enabled('sales.gift_cards', $this->company->id));

        // Expired add-on override automatically stops working without affecting other licensed modules.
        $this->actingAs($dev, 'web');
        $this->post('/developer/tenants/'.$this->company->id.'/modules', [
            'modules' => ['sales.pos', 'operations.water_logistics'],
            'expiries' => ['operations.water_logistics' => '2026-10-01'],
        ])->assertRedirect();

        Cache::flush();
        $this->assertFalse($capabilities->enabled('operations.water_logistics', $this->company->id));
        $this->assertTrue($capabilities->enabled('sales.pos', $this->company->id));
    }

    public function test_suspended_and_expired_licenses_block_tenant_users_while_grace_warns(): void
    {
        $dev = $this->makeDeveloperUser();
        $licenses = app(LicenseService::class);

        // 1. Grace period: expired 2026-10-01, grace_ends_at 2026-10-05 (now is 2026-10-03).
        $licenses->assignPlan($this->company->id, 'starter', [
            'expires_at' => '2026-10-01',
            'grace_ends_at' => '2026-10-05',
        ], $dev->id);

        $graceSnap = $licenses->snapshot($this->company->id);
        $this->assertSame('grace', $graceSnap['status']);
        $this->assertFalse($graceSnap['is_blocked']);
        $this->assertNotNull($graceSnap['banner_warning']);

        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/v1/company-context/license')->assertOk()->assertJsonPath('data.license.status', 'grace');

        // 2. Expired past grace: blocked (403) for company admin, developer still opens /developer!
        $licenses->assignPlan($this->company->id, 'starter', [
            'expires_at' => '2026-09-25',
            'grace_ends_at' => '2026-10-01',
        ], $dev->id);

        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/v1/company-context/license')->assertForbidden()->assertJsonPath('license_status', 'expired');

        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        $this->get('/developer?company='.$this->company->id)->assertOk()->assertSee('EXPIRED');

        // 3. Developer renews +1 month -> tenant immediately unblocked.
        $this->post('/developer/tenants/'.$this->company->id.'/lifecycle', [
            'action' => 'renew',
            'months' => 1,
        ])->assertRedirect();

        Cache::flush();
        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/v1/company-context/license')->assertOk()->assertJsonPath('data.license.status', 'active');

        // 4. Suspend blocks tenant user on both API and web (rendering blocked screen); developer stays allowed.
        $licenses->updateLifecycle($this->company->id, 'suspend', ['reason' => 'Non-payment'], $dev->id);
        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/v1/company-context/license')->assertForbidden()->assertJsonPath('license_status', 'suspended');
        $this->actingAs(User::findOrFail(1), 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        $this->get('/workspace')->assertForbidden()->assertSee('access paused')->assertSee('Non-payment');
    }

    public function test_quota_limits_block_exceeding_users_branches_warehouses_and_monthly_invoices(): void
    {
        $dev = $this->makeDeveloperUser();
        $licenses = app(LicenseService::class);

        $licenses->assignPlan($this->company->id, 'starter', [
            'max_users' => 1,
            'max_branches' => 2,
            'max_warehouses' => 2,
            'max_monthly_invoices' => 1,
        ], $dev->id);

        // Branch limit (MAIN + NORTH already exist from seedCompanyReaderFixtures).
        try {
            app(CompanySetupService::class)->branch(1, $this->company->id, ['code' => 'BR2', 'name' => 'Second Branch']);
            $this->fail('Expected branch quota ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Branch limit reached', $e->getMessage());
        }

        // Warehouse limit (warehouses 1 & 3 already exist on company A).
        DB::table('warehouses')->whereIn('id', [1, 3])->update(['company_id' => $this->company->id, 'is_active' => true]);
        try {
            app(CompanySetupService::class)->location(1, $this->company->id, [
                'branch_id' => $this->branch->id,
                'name' => 'Second Warehouse',
                'address' => 'Test',
            ]);
            $this->fail('Expected warehouse quota ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Warehouse', $e->getMessage());
        }

        // User seat limit (User 1 is already active non-developer member; Dev 99 does NOT consume seat quota).
        $this->actingAs(User::findOrFail(1), 'web');
        request()->attributes->set(CompanyContext::class, $this->context);
        try {
            $licenses->assertCanAddUser($this->company->id);
            $this->fail('Expected user seat quota ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('User seat limit reached', $e->getMessage());
        }

        // Monthly invoice quota (1 sale in current month blocks 2nd).
        DB::table('sales')->insert([
            'reference_no' => 'INV-QUOTA-1',
            'user_id' => 1,
            'company_id' => $this->company->id,
            'warehouse_id' => 1,
            'customer_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 100,
            'grand_total' => 100,
            'sale_status' => 1,
            'payment_status' => 1,
            'created_at' => '2026-10-02 10:00:00',
        ]);
        try {
            app(SaleService::class)->createSale([
                'customer_id' => 1,
                'warehouse_id' => 1,
                'items' => [['product_id' => 1, 'qty' => 1, 'net_unit_price' => 10]],
            ], 1, $this->context);
            $this->fail('Expected monthly invoice quota ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Monthly sales invoice quota reached', $e->getMessage());
        }
    }

    public function test_developer_can_provision_new_tenant_company_with_license_and_admin(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        $response = $this->post('/developer/tenants', [
            'legal_name' => 'Nova Optics Lab Pvt Ltd',
            'trade_name' => 'Nova Optics',
            'code' => 'NOVAOPT',
            'industry' => 'opticals',
            'subtype' => 'lens_manufacturing',
            'saas_plan' => 'enterprise',
            'billing_cycle' => 'yearly',
            'timezone' => 'Asia/Kolkata',
            'fy_start' => '2026-04-01',
            'fy_end' => '2027-03-31',
            'admin_name' => 'Nova Admin',
            'admin_email' => 'nova@optics.test',
            'admin_password' => 'Passw0rd123',
        ]);
        $response->assertRedirect();

        $nova = Company::where('code', 'NOVAOPT')->firstOrFail();
        $snap = app(LicenseService::class)->snapshot($nova->id);
        $this->assertSame('active', $snap['status']);
        $this->assertSame('enterprise', $snap['plan']['code']);
        $this->assertTrue(app(CapabilityService::class)->enabled('service.warranty_amc', $nova->id));

        $admin = User::where('email', 'nova@optics.test')->firstOrFail();
        $this->assertTrue(DB::table('company_user')->where('company_id', $nova->id)->where('user_id', $admin->id)->exists());
        $this->assertTrue(DB::table('company_user')->where('company_id', $nova->id)->where('user_id', $dev->id)->exists());
        $this->assertTrue(CompanyLicenseAudit::where('company_id', $nova->id)->where('action', 'plan_assigned')->exists());
    }

    public function test_developer_can_create_custom_saas_plan(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        $this->post('/developer/plans', [
            'name' => 'Water Fleet Special',
            'code' => 'water_fleet',
            'billing_cycle' => 'monthly',
            'price' => 3499,
            'currency_code' => 'INR',
            'trial_days' => 7,
            'grace_days' => 5,
            'max_users' => 15,
            'max_branches' => 3,
            'max_warehouses' => 4,
            'max_monthly_invoices' => 3000,
            'modules' => ['operations.water_logistics'],
        ])->assertRedirect();

        $plan = SaasPlan::where('code', 'water_fleet')->firstOrFail();
        $this->assertContains('operations.water_logistics', $plan->modules_json);
        // Dependencies (sales.route_distribution -> core.sales, core.inventory) are auto-included.
        $this->assertContains('sales.route_distribution', $plan->modules_json);
        $this->assertContains('core.sales', $plan->modules_json);
    }

    public function test_ai_modules_and_credit_quotas_are_licensed_and_synced_cleanly(): void
    {
        $this->assertCount(45, CapabilityCatalog::DEFINITIONS);
        foreach (['ai.copilot', 'ai.actions', 'ai.multimodal', 'ai.documents', 'ai.workflows', 'ai.operations', 'ai.schedules', 'ai.mcp'] as $aiKey) {
            $this->assertArrayHasKey($aiKey, CapabilityCatalog::DEFINITIONS);
        }

        $licenses = app(LicenseService::class);
        $licenses->ensurePlansSeeded();

        $enterprise = SaasPlan::where('code', 'enterprise')->firstOrFail();
        $this->assertCount(45, $enterprise->modules_json);
        $this->assertSame(100000, (int) $enterprise->ai_monthly_credits);
        $this->assertFalse((bool) $enterprise->ai_read_only);

        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        $html = $this->get('/developer?company=1&tab=tenants')->assertOk()->getContent();
        $this->assertStringContainsString('AI Operating Layer &amp; Copilot', $html);
        $this->assertStringContainsString('ai.copilot', $html);
        $this->assertStringContainsString('ai_monthly_credits', $html);
        $this->assertStringContainsString('Select All 45', $html);

        // Assign Growth plan with custom AI credit override and read+write allowed.
        // Growth includes read-only AI (copilot, documents, multimodal) and excludes ai.actions/workflows.
        $this->post('/developer/tenants/1/plan', [
            'saas_plan' => 'growth',
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'ai_monthly_credits' => 15000,
            'ai_monthly_media_pages' => 80,
            'ai_max_concurrent_runs' => 4,
            'ai_daily_token_limit' => 250000,
            'ai_read_only' => '0',
        ])->assertRedirect();

        $aiGrowth = $licenses->aiEntitlement(1);
        $this->assertTrue($aiGrowth['is_active']);
        $this->assertSame('growth', $aiGrowth['plan_sku']);
        $this->assertSame(15000, $aiGrowth['included_monthly_credits']);
        $this->assertSame(80, $aiGrowth['monthly_media_pages']);
        $this->assertSame(4, $aiGrowth['max_concurrent_runs']);
        $this->assertSame(250000, $aiGrowth['daily_token_limit']);
        // Even if ai_read_only=0 is set on license, read_only stays true because growth lacks ai.actions.
        $this->assertTrue($aiGrowth['read_only']);
        $this->assertTrue($aiGrowth['modules']['ai.copilot']);
        $this->assertTrue($aiGrowth['modules']['ai.documents']);
        $this->assertTrue($aiGrowth['modules']['ai.multimodal']);
        $this->assertFalse($aiGrowth['modules']['ai.actions']);
        $this->assertFalse($aiGrowth['modules']['ai.workflows']);

        // Industry Pro includes ai.actions and allows read+write AI; explicit 0 credit limit stays 0.
        $this->post('/developer/tenants/1/plan', [
            'saas_plan' => 'industry_pro',
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'ai_monthly_credits' => '0',
            'ai_read_only' => '',
        ])->assertRedirect();
        $aiPro = $licenses->aiEntitlement(1);
        $this->assertSame(0, $aiPro['included_monthly_credits']);
        $this->assertFalse($aiPro['read_only']);
        $this->assertTrue($aiPro['modules']['ai.actions']);
        $this->assertTrue($aiPro['modules']['ai.workflows']);
        $this->assertFalse($aiPro['modules']['ai.mcp']);

        // Custom SaaS plan auto-includes ai.copilot when ai.actions is checked.
        $this->post('/developer/plans', [
            'name' => 'AI Copilot Addon Plan',
            'code' => 'ai_addon_plan',
            'billing_cycle' => 'monthly',
            'price' => 2999,
            'ai_monthly_credits' => 8000,
            'ai_monthly_media_pages' => 40,
            'ai_max_concurrent_runs' => 3,
            'ai_daily_token_limit' => 120000,
            'ai_read_only' => false,
            'modules' => ['ai.actions'],
        ])->assertRedirect();

        $addonPlan = SaasPlan::where('code', 'ai_addon_plan')->firstOrFail();
        $this->assertContains('ai.actions', $addonPlan->modules_json);
        $this->assertContains('ai.copilot', $addonPlan->modules_json);
        $this->assertSame(8000, (int) $addonPlan->ai_monthly_credits);

        // Simulate merged AI tables and verify sync + live credit/media metering + suspend killswitch.
        Schema::create('ai_feature_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->unique();
            $table->boolean('enabled')->default(false);
            $table->boolean('read_only')->default(true);
            $table->boolean('multimodal_enabled')->default(false);
            $table->unsignedInteger('daily_token_limit')->default(100000);
            $table->unsignedInteger('daily_media_upload_limit')->default(25);
            $table->unsignedInteger('monthly_budget_minor')->default(0);
            $table->unsignedSmallInteger('retention_days')->default(30);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('ai_credit_ledger', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('kind');
            $table->integer('amount_credits');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('ai_media_assets', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedSmallInteger('page_count')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        DB::table('ai_credit_ledger')->insert([
            'id' => 'led-1',
            'company_id' => 1,
            'kind' => 'usage_debit',
            'amount_credits' => -425,
            'created_at' => now(),
        ]);
        DB::table('ai_media_assets')->insert([
            'id' => 'med-1',
            'company_id' => 1,
            'page_count' => 12,
            'created_at' => now(),
        ]);

        $usage = $licenses->quotaUsage(1);
        $this->assertSame(425, $usage['ai_credits_used']);
        $this->assertSame(12, $usage['ai_media_pages_used']);

        // Assigning Industry Pro syncs ai_feature_settings with enabled=1, read_only=0, multimodal=1.
        $licenses->assignPlan(1, 'industry_pro', ['status' => 'active'], $dev->id);
        $fs = DB::table('ai_feature_settings')->where('company_id', 1)->first();
        $this->assertNotNull($fs);
        $this->assertSame(1, (int) $fs->enabled);
        $this->assertSame(0, (int) $fs->read_only);
        $this->assertSame(1, (int) $fs->multimodal_enabled);
        $this->assertSame(500000, (int) $fs->daily_token_limit);

        // Revoking ai.actions forces ai_feature_settings.read_only=1 even though ai.copilot stays on.
        $licenses->saveCompanyModules(1, ['ai.copilot'], [], $dev->id);
        $fsAfter = DB::table('ai_feature_settings')->where('company_id', 1)->first();
        $this->assertSame(1, (int) $fsAfter->enabled);
        $this->assertSame(1, (int) $fsAfter->read_only);
        $this->assertSame(0, (int) $fsAfter->multimodal_enabled);

        // API license endpoint includes AI entitlement & live AI usage before suspension.
        Sanctum::actingAs(User::findOrFail(1));
        $api = $this->getJson('/api/v1/company-context/license');
        $api->assertOk()
            ->assertJsonPath('data.ai.plan_sku', 'industry_pro')
            ->assertJsonPath('data.ai.is_blocked', false)
            ->assertJsonPath('data.usage.ai_credits_used', 425)
            ->assertJsonPath('data.usage.ai_media_pages_used', 12);
        $this->assertTrue($api->json('data.ai.modules')['ai.copilot']);

        // Suspending tenant flips ai_feature_settings.enabled=0 and blocks API; reactivating restores enabled=1.
        $this->actingAs($dev, 'web');
        $this->post('/developer/tenants/1/lifecycle', ['action' => 'suspend', 'reason' => 'AI billing overdue'])->assertRedirect();
        $this->assertSame(0, (int) DB::table('ai_feature_settings')->where('company_id', 1)->value('enabled'));

        Sanctum::actingAs(User::findOrFail(1));
        $this->getJson('/api/v1/company-context/license')->assertForbidden()->assertJsonPath('license_status', 'suspended');

        $this->actingAs($dev, 'web');
        $this->post('/developer/tenants/1/lifecycle', ['action' => 'activate'])->assertRedirect();
        $this->assertSame(1, (int) DB::table('ai_feature_settings')->where('company_id', 1)->value('enabled'));
    }

    public function test_developer_portal_renders_standalone_shell_and_manages_groups_and_independent_companies(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        // Standalone shell: no left ERP sidebar and no single-company topbar chrome.
        $html = $this->get('/developer?company=1&tab=tenants')->assertOk()->getContent();
        $this->assertStringContainsString('zoloERP Developer Portal', $html);
        $this->assertStringContainsString('Independent Companies', $html);
        $this->assertStringNotContainsString('id="side-main-menu"', $html);
        $this->assertStringNotContainsString('Guided Tour', $html);

        // Create and rename a company group, then move Company 1 into it and filter by group.
        $this->post('/developer/groups', ['name' => 'Alpha Holdings', 'code' => 'ALPHA'])->assertRedirect();
        $groupId = (int) DB::table('company_groups')->where('code', 'ALPHA')->value('id');
        $this->assertGreaterThan(0, $groupId);

        $this->post("/developer/groups/{$groupId}", ['name' => 'Alpha Group Renamed', 'code' => 'ALPHAGR'])->assertRedirect();
        $this->assertSame('Alpha Group Renamed', DB::table('company_groups')->where('id', $groupId)->value('name'));

        $this->post('/developer/tenants/1/group', ['company_group_id' => $groupId])->assertRedirect();
        $this->assertSame($groupId, (int) Company::findOrFail(1)->company_group_id);
        $this->assertTrue(CompanyLicenseAudit::where('company_id', 1)->where('action', 'group_updated')->exists());

        $grpHtml = $this->get("/developer?tab=tenants&group={$groupId}")->assertOk()->getContent();
        $this->assertStringContainsString('Alpha Group Renamed', $grpHtml);

        // Detach back to Independent Companies, verify ?group=independent filter, and delete group safely.
        $this->post('/developer/tenants/1/group', ['company_group_id' => ''])->assertRedirect();
        $this->assertNull(Company::findOrFail(1)->company_group_id);

        $indHtml = $this->get('/developer?tab=tenants&group=independent')->assertOk()->getContent();
        $this->assertStringContainsString('Independent', $indHtml);

        $this->post('/developer/tenants/1/group', ['company_group_id' => $groupId])->assertRedirect();
        $this->delete("/developer/groups/{$groupId}")->assertRedirect();
        $this->assertNull(DB::table('company_groups')->where('id', $groupId)->first());
        $this->assertNull(Company::findOrFail(1)->company_group_id);
    }

    public function test_developer_login_and_root_redirect_directly_to_developer_portal(): void
    {
        $dev = User::create([
            'name' => 'Lead Developer',
            'email' => 'dev@samurai.test',
            'password' => bcrypt('devpass123'),
            'role_id' => 1,
            'is_active' => true,
            'is_developer' => true,
        ]);

        // Non-developer login redirects to company.select
        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();
        $resNonDev = $this->post('/login', [
            'name' => 'admin@companya.test',
            'password' => 'secret1234',
        ]);
        $resNonDev->assertRedirect(route('company.select'));

        // Developer login redirects straight to /developer
        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();
        $resDev = $this->post('/login', [
            'name' => 'dev@samurai.test',
            'password' => 'devpass123',
        ]);
        $resDev->assertRedirect(route('developer.index'));

        // Authenticated developer accessing root or login redirects to /developer
        $this->actingAs($dev);
        $this->get('/')->assertRedirect(route('developer.index'));
        $this->get('/login')->assertRedirect(route('developer.index'));

        // Authenticated developer without active company session accessing dashboard redirects to /developer
        session()->forget(['company_id', 'branch_id', 'financial_year_id']);
        $this->get('/dashboard')->assertRedirect(route('developer.index'));
    }

    public function test_tenant_admin_login_enters_provisioned_company_and_invalidates_directory_cache(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        Cache::flush();
        $this->assertSame(1, (int) Cache::get('company_directory_global_version', 1));

        $this->post('/developer/tenants', [
            'legal_name' => 'Lenzbreeze Opticals Pvt Ltd',
            'trade_name' => 'Lenzbreeze',
            'code' => 'LENZBREEZE',
            'industry' => 'opticals',
            'subtype' => 'optical_retail',
            'saas_plan' => 'growth',
            'billing_cycle' => 'yearly',
            'timezone' => 'Asia/Kolkata',
            'fy_start' => '2026-04-01',
            'fy_end' => '2027-03-31',
            'admin_name' => 'Lenz Admin',
            'admin_email' => 'admin@lenzbreeze.test',
            'admin_password' => 'Passw0rd123',
        ])->assertRedirect();

        $afterProvisionVersion = (int) Cache::get('company_directory_global_version', 1);
        $this->assertGreaterThan(1, $afterProvisionVersion);

        $lenz = Company::where('code', 'LENZBREEZE')->firstOrFail();

        // Provisioned admin logs in and auto-enters Lenzbreeze without hitting empty company state.
        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();
        $this->post('/login', [
            'name' => 'admin@lenzbreeze.test',
            'password' => 'Passw0rd123',
        ])->assertRedirect(route('company.select'));

        $this->get('/select-company')->assertRedirect('/dashboard');
        $this->assertSame($lenz->id, (int) session('company_id'));

        // Assigning an existing admin within a shared company group via Developer Portal bumps directory cache version.
        $this->actingAs($dev, 'web');
        $this->post('/developer/groups', ['name' => 'Lenz Holdings', 'code' => 'LENZGRP'])->assertRedirect();
        $groupId = (int) DB::table('company_groups')->where('code', 'LENZGRP')->value('id');
        $this->post('/developer/tenants/'.$lenz->id.'/group', ['company_group_id' => $groupId])->assertRedirect();
        $this->post('/developer/tenants', [
            'legal_name' => 'Lenzbreeze Lab LLP',
            'trade_name' => 'Lenz Lab',
            'code' => 'LENZLAB',
            'company_group_id' => $groupId,
            'industry' => 'opticals',
            'subtype' => 'lens_manufacturing',
            'saas_plan' => 'growth',
            'billing_cycle' => 'yearly',
            'timezone' => 'Asia/Kolkata',
            'fy_start' => '2026-04-01',
            'fy_end' => '2027-03-31',
        ])->assertRedirect();
        $lenzLab = Company::where('code', 'LENZLAB')->firstOrFail();
        $lenzAdmin = User::where('email', 'admin@lenzbreeze.test')->firstOrFail();

        $this->post('/developer/admins/'.$lenzAdmin->id.'/companies', [
            'company_ids' => [$lenz->id, $lenzLab->id],
        ])->assertRedirect();
        $this->assertGreaterThan($afterProvisionVersion, (int) Cache::get('company_directory_global_version', 1));
    }

    public function test_inactive_and_deleted_users_are_handled_cleanly_at_login_and_middleware(): void
    {
        $inactive = User::create([
            'name' => 'Pending User',
            'email' => 'pending@samurai.test',
            'password' => bcrypt('pending123'),
            'role_id' => 1,
            'is_active' => false,
            'is_deleted' => false,
        ]);

        // Unactivated user cannot sign in via login form (rejected with error), and if active session is
        // deactivated mid-session, Active middleware sends web routes to /home and API calls to 403.
        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();
        $this->post('/login', ['name' => 'pending@samurai.test', 'password' => 'pending123'])
            ->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest('web');

        $this->actingAs($inactive);
        $this->get('/')->assertRedirect('/home');
        $this->get('/dashboard')->assertRedirect('/home');
        $this->get('/select-company')->assertRedirect('/home');
        $this->get('/settings/company')->assertRedirect('/home');
        $this->get('/developer')->assertRedirect('/home');
        $this->get('/home')->assertOk()->assertSee('not activated');

        Sanctum::actingAs($inactive);
        $this->getJson('/api/v1/sales')->assertStatus(403);
    }

    public function test_login_blocks_deleted_and_inactive_users_and_prefers_active_reused_email(): void
    {
        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();

        // Deleted user sharing email must not hijack login when an active non-deleted user exists.
        User::create([
            'name' => 'Old Deleted User',
            'email' => 'reused@lenzbreeze.test',
            'password' => bcrypt('OldPass123'),
            'role_id' => 4,
            'is_active' => false,
            'is_deleted' => true,
        ]);
        $active = User::create([
            'name' => 'Active User',
            'email' => 'reused@lenzbreeze.test',
            'password' => bcrypt('ActivePass123'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        // Deleted user's password cannot sign in.
        $this->post('/login', [
            'name' => 'reused@lenzbreeze.test',
            'password' => 'OldPass123',
        ])->assertRedirect(route('login'));
        $this->assertGuest('web');

        // Active user sharing the same email signs in cleanly as the active account.
        $this->post('/login', [
            'name' => 'reused@lenzbreeze.test',
            'password' => 'ActivePass123',
        ])->assertRedirect(route('company.select'));
        $this->assertAuthenticatedAs($active, 'web');

        // Inactive (non-deleted) user is rejected at login instead of reaching /select-company.
        $this->post('/logout')->assertRedirect('/login');
        User::create([
            'name' => 'Inactive Staff',
            'email' => 'inactive@lenzbreeze.test',
            'password' => bcrypt('StaffPass123'),
            'role_id' => 4,
            'is_active' => false,
            'is_deleted' => false,
        ]);

        $this->post('/login', [
            'name' => 'inactive@lenzbreeze.test',
            'password' => 'StaffPass123',
        ])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest('web');

        $deleted = User::create([
            'name' => 'Deleted User',
            'email' => 'deleted@samurai.test',
            'password' => bcrypt('deleted123'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => true,
        ]);
        $this->actingAs($deleted);
        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_plan_assignment_auto_resolves_contract_dates_quotas_ai_entitlements_and_modules(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        // Assigning trial with blank dates/overrides computes 14-day expiry, grace, trial quotas, AI limits, and modules.
        $this->post('/developer/tenants/'.$this->company->id.'/plan', [
            'saas_plan' => 'trial',
            'billing_cycle' => 'trial',
            'status' => 'trial',
            'starts_at' => '2026-10-03',
            'expires_at' => '',
            'grace_ends_at' => '',
        ])->assertRedirect();

        $licenses = app(LicenseService::class);
        $snap = $licenses->snapshot($this->company->id);
        $this->assertSame('trial', $snap['status']);
        $this->assertSame('trial', $snap['billing_cycle']);
        $this->assertSame('2026-10-17', $snap['expires_at']);
        $this->assertSame('2026-10-20', $snap['grace_ends_at']);
        $this->assertSame(5, $snap['limits']['users']);
        $this->assertSame(2000, $snap['ai_limits']['monthly_credits']);
        $this->assertTrue($snap['ai_limits']['read_only']);
        $this->assertTrue($snap['modules']['ai.copilot']['licensed']);
        $this->assertFalse($snap['modules']['manufacturing.production']['licensed']);

        // Switching to Enterprise yearly auto-updates expiry (+1 year), unlimited ERP quotas, AI write mode, and all 45 modules.
        $this->post('/developer/tenants/'.$this->company->id.'/plan', [
            'saas_plan' => 'enterprise',
            'billing_cycle' => 'yearly',
            'status' => 'active',
            'starts_at' => '2026-10-03',
            'expires_at' => '',
            'grace_ends_at' => '',
        ])->assertRedirect();

        $snapEnt = $licenses->snapshot($this->company->id);
        $this->assertSame('active', $snapEnt['status']);
        $this->assertSame('yearly', $snapEnt['billing_cycle']);
        $this->assertSame('2027-10-03', $snapEnt['expires_at']);
        $this->assertNull($snapEnt['limits']['users']);
        $this->assertSame(100000, $snapEnt['ai_limits']['monthly_credits']);
        $this->assertFalse($snapEnt['ai_limits']['read_only']);
        $this->assertTrue($snapEnt['modules']['manufacturing.production']['licensed']);
        $this->assertTrue($snapEnt['modules']['ai.mcp']['licensed']);
    }

    public function test_customer_self_registration_trial_chooses_vertical_and_shows_on_admin_logins(): void
    {
        $dev = $this->makeDeveloperUser();
        app(LicenseService::class)->ensurePlansSeeded();

        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();

        $this->get('/register')->assertOk()
            ->assertSee('Industry Vertical')
            ->assertSee('Opticals &amp; Eyewear', false)
            ->assertSee('14-Day SaaS Trial');

        $response = $this->post('/register', [
            'legal_name' => 'Self Trial Textiles Pvt Ltd',
            'trade_name' => 'Self Trial Tex',
            'industry' => 'textile',
            'subtype' => 'wholesale_distributor',
            'state_code' => '33',
            'name' => 'Textile Trial Admin',
            'email' => 'trial-tex@example.test',
            'phone_number' => '9876543210',
            'password' => 'Passw0rd123',
            'password_confirmation' => 'Passw0rd123',
            'saas_plan' => 'trial',
        ]);
        $response->assertRedirect(route('company.select'));

        $user = User::where('email', 'trial-tex@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);

        $company = Company::where('legal_name', 'Self Trial Textiles Pvt Ltd')->firstOrFail();
        $profile = DB::table('company_industry_settings')->where('company_id', $company->id)->first();
        $this->assertSame('textile', $profile->profile_key);
        $this->assertSame('wholesale_distributor', $profile->subtype);

        $snap = app(LicenseService::class)->snapshot($company->id);
        $this->assertSame('trial', $snap['status']);
        $this->assertSame('trial', $snap['plan']['code']);

        // Developer Admin Logins tab shows self-registered admin with vertical, plan, and assigned tenant.
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        $this->get('/developer?tab=admins')
            ->assertOk()
            ->assertSee('Textile Trial Admin')
            ->assertSee('trial-tex@example.test')
            ->assertSee('Self-Registered · Trial')
            ->assertSee('Self Trial Tex');
    }

    public function test_customer_self_registration_paid_plan_requires_verified_razorpay_payment_before_entry(): void
    {
        $dev = $this->makeDeveloperUser();
        app(LicenseService::class)->ensurePlansSeeded();
        config([
            'services.razorpay.key' => 'rzp_test_key_123',
            'services.razorpay.secret' => 'rzp_test_secret_456',
            'services.razorpay.fake_orders' => true,
        ]);

        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();

        // Register for paid Growth Business plan -> redirects to Razorpay checkout without creating User or Company yet.
        $regRes = $this->post('/register', [
            'legal_name' => 'Vision Care Opticals LLP',
            'trade_name' => 'Vision Care',
            'industry' => 'opticals',
            'subtype' => 'optical_retail',
            'state_code' => '33',
            'name' => 'Vision Admin',
            'email' => 'vision@opticals.test',
            'phone_number' => '9988776655',
            'password' => 'Passw0rd123',
            'password_confirmation' => 'Passw0rd123',
            'saas_plan' => 'growth',
        ]);

        $order = \App\Models\Platform\SaasRegistrationOrder::where('admin_email', 'vision@opticals.test')->firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertNotEmpty($order->razorpay_order_id);
        $regRes->assertRedirect(route('register.payment', ['orderToken' => $order->order_token]));

        // Before successful payment: NO user, NO company, guest remains unauthenticated.
        $this->assertNull(User::where('email', 'vision@opticals.test')->first());
        $this->assertNull(Company::where('legal_name', 'Vision Care Opticals LLP')->first());
        $this->assertGuest();

        $this->get(route('register.payment', ['orderToken' => $order->order_token]))
            ->assertOk()
            ->assertSee('Vision Care Opticals LLP')
            ->assertSee('Growth Business')
            ->assertSee('Pay INR 4,999 via Razorpay');

        // Forged Razorpay signature is rejected fail-closed and still creates nothing.
        $this->postJson('/register/verify-payment', [
            'order_token' => $order->order_token,
            'razorpay_order_id' => $order->razorpay_order_id,
            'razorpay_payment_id' => 'pay_forged_1',
            'razorpay_signature' => 'invalid_signature',
        ])->assertStatus(422);
        $this->assertNull(User::where('email', 'vision@opticals.test')->first());
        $this->assertNull(Company::where('legal_name', 'Vision Care Opticals LLP')->first());

        // Valid HMAC-SHA256 Razorpay signature provisions company, vertical, active Growth license, and logs admin in.
        $paymentId = 'pay_valid_999';
        $sig = hash_hmac('sha256', $order->razorpay_order_id.'|'.$paymentId, 'rzp_test_secret_456');

        $verifyRes = $this->post('/register/verify-payment', [
            'order_token' => $order->order_token,
            'razorpay_order_id' => $order->razorpay_order_id,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => $sig,
        ]);
        $verifyRes->assertRedirect(route('company.select'));

        $admin = User::where('email', 'vision@opticals.test')->firstOrFail();
        $this->assertAuthenticatedAs($admin);
        $company = Company::where('legal_name', 'Vision Care Opticals LLP')->firstOrFail();
        $profile = DB::table('company_industry_settings')->where('company_id', $company->id)->first();
        $this->assertSame('opticals', $profile->profile_key);
        $this->assertSame('optical_retail', $profile->subtype);

        $snap = app(LicenseService::class)->snapshot($company->id);
        $this->assertSame('active', $snap['status']);
        $this->assertSame('growth', $snap['plan']['code']);
        $this->assertTrue($snap['modules']['ai.copilot']['licensed']);
        $this->assertSame(30, $snap['limits']['users']);

        // Developer Portal Admin Logins shows Self-Registered Razorpay Paid admin near assigned tenants.
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);
        $this->get('/developer?tab=admins')
            ->assertOk()
            ->assertSee('Vision Admin')
            ->assertSee('Self-Registered · Razorpay Paid')
            ->assertSee('Vision Care');
    }

    public function test_developer_can_assign_admin_by_company_or_group_and_delete_admin_login(): void
    {
        $dev = $this->makeDeveloperUser();
        $this->actingAs($dev, 'web');
        $this->withoutMiddleware([\App\Http\Middleware\Common::class, \App\Http\Middleware\Active::class]);

        $this->post('/developer/groups', ['name' => 'Southern Group', 'code' => 'SOUTH'])->assertRedirect();
        $groupId = (int) DB::table('company_groups')->where('code', 'SOUTH')->value('id');
        $this->post('/developer/tenants/'.$this->company->id.'/group', ['company_group_id' => $groupId])->assertRedirect();

        // Manual admin creation assigning by Company Group automatically grants group companies & group admin link.
        $this->post('/developer/admins', [
            'name' => 'Group Owner',
            'email' => 'owner@south.test',
            'password' => 'Passw0rd123',
            'group_ids' => [$groupId],
        ])->assertRedirect();

        $owner = User::where('email', 'owner@south.test')->firstOrFail();
        $this->assertTrue(DB::table('company_user')->where('user_id', $owner->id)->where('company_id', $this->company->id)->exists());
        $this->assertTrue(DB::table('company_group_admins')->where('user_id', $owner->id)->where('company_group_id', $groupId)->exists());

        // Developer can delete the admin login; memberships are removed and deleted login cannot sign in.
        $this->delete('/developer/admins/'.$owner->id)->assertRedirect();
        $deleted = User::findOrFail($owner->id);
        $this->assertTrue((bool) $deleted->is_deleted);
        $this->assertFalse((bool) $deleted->is_active);
        $this->assertFalse(DB::table('company_user')->where('user_id', $owner->id)->exists());

        // Developer account itself cannot be deleted via admin endpoint.
        $this->delete('/developer/admins/'.$dev->id)->assertForbidden();

        // Deleted admin cannot sign in via /login.
        auth()->shouldUse('web');
        auth()->logout();
        session()->flush();
        $this->post('/login', [
            'name' => 'owner@south.test',
            'password' => 'Passw0rd123',
        ])->assertRedirect(route('login'));
        $this->assertGuest();
    }
}

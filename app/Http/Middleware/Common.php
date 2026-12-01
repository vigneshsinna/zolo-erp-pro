<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Auth;
use App\Models\Language;
use Illuminate\Support\Facades\Cache;

class Common
{
    use \App\Traits\TenantInfo;

    public function handle(Request $request, Closure $next)
    {

        $context = $request->attributes->get(\App\Services\Platform\CompanyContext::class);
        $useScopedCache = !app()->runningUnitTests();
        // Scoped reads cache under explicit tenant/role/version keys for high-volume workflows.
        $remember = fn ($key, $ttl, $read) => ($context && !$useScopedCache) ? $read() : Cache::remember($key, $ttl, $read);
        $rememberScoped = fn ($key, $ttl, $read) => $useScopedCache ? Cache::remember($key, $ttl, $read) : $read();
        $roleId = $context
            ? app(\App\Services\Platform\EffectiveEntitlementService::class)->effectiveRoleId((int) Auth::id(), $context->companyId, $context->branchId)
            : Auth::user()->role_id;

        // Installation settings remain shared; company identity comes from trusted context.
        //get general setting value: installation-wide, so it stays cached even under a company context; the legacy
        // reports and dashboard read this key directly. Company identity and currency come from the company below.
        $general_setting = Cache::remember('general_setting', 60*60*24*365, function () {
            return DB::table('general_settings')->latest()->first() ?? (object) [
                'id' => 1,
                'site_title' => 'zoloERP Pro',
                'site_logo' => null,
                'favicon' => null,
                'is_rtl' => false,
                'currency' => 1,
                'package_id' => 1,
                'subscription_type' => 'yearly',
                'staff_access' => 'all',
                'without_stock' => 'yes',
                'date_format' => 'd-m-Y',
                'developed_by' => 'zoloERP',
                'invoice_format' => 'standard',
                'decimal' => 2,
                'state' => 1,
                'theme' => 'default.css',
                'modules' => null,
                'currency_position' => 'prefix',
                'expiry_date' => null,
                'expiry_type' => null,
                'expiry_value' => null,
                'expiry_alert_days' => 0,
                'is_zatca' => false,
                'company_name' => 'zoloERP',
                'vat_registration_number' => null,
                'is_packing_slip' => false,
                'app_key' => null,
                'token' => null,
                'show_products_details_in_sales_table' => 0,
                'show_products_details_in_purchase_table' => 0,
                'default_margin_value' => 0,
                'timezone' => 'Asia/Kolkata',
                'font_css' => null,
                'auth_css' => null,
                'pos_css' => null,
                'custom_css' => null,
                'disable_signup' => 1,
                'disable_forgot_password' => 0,
                'margin_type' => 'percentage',
            ];
        });

        // ✅ Timezone setup
        $company = $context
            ? $rememberScoped('company_shell_' . $context->companyId, 60, fn () => \App\Models\Company::with('group')->findOrFail($context->companyId))
            : null;
        $activeYear = $context
            ? $rememberScoped('fiscal_year_name_' . $context->companyId . '_' . $context->financialYearId, 300, fn () => DB::table('fiscal_years')->where('id', $context->financialYearId)->value('name'))
            : null;
        View::share('activeCompany', $company);
        View::share('activeYear', $activeYear);
        $timezone = $company?->timezone ?? $general_setting->timezone ?? config('app.timezone');
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);

        $todayDate = date("Y-m-d");
        if(config('database.connections.zoloerp_landlord')) {
            $subdomain = $this->getTenantId();
            if($general_setting->expiry_date) {
                $expiry_date = date("Y-m-d", strtotime($general_setting->expiry_date));
                if($todayDate > $expiry_date) {
                    auth()->logout();
                    return redirect('https://'.env('CENTRAL_DOMAIN').'/contact-for-renewal?id='.$subdomain);
                }
            }
            View::share('subdomain', $subdomain);
        }
        //setting language
        View::composer(['backend.layout.main'], function ($view) {
            $languages = Cache::rememberForever('languages_list', function () {
                if (Schema::hasTable('languages')) {
                    return Language::select('id', 'name')->orderBy('name')->get();
                }
                else {
                    return collect();
                }
            });

            $view->with('languages', $languages);
        });

        //setting theme
        if(isset($_COOKIE['theme'])) {
            View::share('theme', $_COOKIE['theme']);
        }
        else {
            View::share('theme', 'light');
        }
        $currency = $remember('currency', 60*60*24*365, function () {
            $settingData = DB::table('general_settings')->select('currency')->latest()->first();
            return $settingData?->currency ? \App\Models\Currency::find($settingData->currency) : \App\Models\Currency::first();
        });

        if ($company?->base_currency_id) {
            $currencyVer = Cache::get('currency_cache_version', 1);
            $currency = $rememberScoped("currency_{$company->base_currency_id}_v{$currencyVer}", 300, fn () => \App\Models\Currency::find($company->base_currency_id)) ?? $currency;
        }
        View::share('general_setting', $general_setting);
        View::share('currency', $currency);
        config(['staff_access' => $general_setting?->staff_access, 'is_packing_slip' => $general_setting?->is_packing_slip, 'date_format' => $general_setting?->date_format, 'currency' => $currency?->symbol ?? $currency?->code ?? '₹', 'currency_position' => $general_setting?->currency_position, 'decimal' => $general_setting?->decimal, 'is_zatca' => $general_setting?->is_zatca, 'company_name' => $company?->legal_name ?? $general_setting?->company_name, 'vat_registration_number' => $general_setting?->vat_registration_number, 'without_stock' => $general_setting?->without_stock, 'addons' => $general_setting?->modules]);

        $alert_product = $context ? 0 : DB::table('products')->when($context, fn ($q) => $q->where('company_id', $context->companyId))->where('is_active', true)->whereColumn('alert_quantity', '>', 'qty')->count();
        $dso_alert_product = $context ? null : DB::table('dso_alerts')->select('number_of_products')->whereDate('created_at', date("Y-m-d"))->first();
        if($dso_alert_product)
            $dso_alert_product_no = $dso_alert_product->number_of_products;
        else
            $dso_alert_product_no = 0;

        // Dynamic days from settings
        $days = $general_setting->expiry_alert_days ?? 0;
        // dd($days);

        $expire_alert_products = $context ? 0 : DB::table('product_batches')
            ->join('products', 'products.id', '=', 'product_batches.product_id')
            ->when($context, fn ($q) => $q->where('products.company_id', $context->companyId))
            ->where('products.is_active', true)
            ->where('product_batches.qty', '>', 0)
            ->whereDate('product_batches.expired_date', '<=', now()->addDays($days)->format('Y-m-d'))
            ->count();

        // View share (exact same style)
        $industryProfile = \App\Services\Industry\IndustryProfileService::currentProfileKey($context);
        $isOpticalProfile = ($industryProfile === 'opticals');
        $isTextileProfile = ($industryProfile === 'textile');

        View::share([
            'alert_product'          => $alert_product,
            'dso_alert_product_no'   => $dso_alert_product_no,
            'expire_alert_products'  => $expire_alert_products,
            'industryProfile'        => $industryProfile,
            'isOpticalProfile'       => $isOpticalProfile,
            'isTextileProfile'       => $isTextileProfile,
        ]);


        $rbacVer = Cache::get('rbac_cache_version', 1);
        $role = $rememberScoped("role_meta_{$roleId}_v{$rbacVer}", 300, fn () => DB::table('roles')->find($roleId));
        View::share('role', $role);
        View::share('permission_list', $rememberScoped("permissions_all_list_v{$rbacVer}", 300, fn () => DB::table('permissions')->select('id', 'name')->get()));
        View::share('role_has_permissions', $rememberScoped("role_has_perms_{$roleId}_v{$rbacVer}", 300, fn () => DB::table('role_has_permissions')->where('role_id', $roleId)->get()));
        $role_has_permissions_list = $rememberScoped("role_has_perm_names_{$roleId}_v{$rbacVer}", 300, fn () => DB::table('permissions')
            ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('role_id', $roleId)->select('permissions.name')->get());
        View::share('role_has_permissions_list', $role_has_permissions_list);
        $catVer = Cache::get('categories_cache_version', 1);
        $categories_list = $context
            ? $rememberScoped("categories_list_c{$context->companyId}_v{$catVer}", 120, function () use ($context) {
                $catCols = \Illuminate\Support\Facades\Schema::hasColumn('categories', 'parent_id')
                    ? ['id', 'name', 'parent_id']
                    : ['id', 'name'];
                return DB::table('categories')->where('company_id', $context->companyId)->where('is_active', true)->select($catCols)->get();
            })
            : collect();
        View::share('categories_list', $categories_list);

        return $next($request);
    }
}

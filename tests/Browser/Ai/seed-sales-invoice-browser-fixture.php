<?php

declare(strict_types=1);

/**
 * Isolated test-database fixture seeder and DB verifier for real-browser Copilot Sales Invoice Playwright spec (B01-B26).
 * Strictly refuses to run unless ERP_TEST_MYSQL=1 and DB_DATABASE starts with "zolo_test_".
 */

require __DIR__ . '/../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

if (getenv('ERP_TEST_MYSQL') !== '1') {
    fwrite(STDERR, "REFUSED: ERP_TEST_MYSQL=1 is required.\n");
    exit(1);
}

$dbName = (string) Illuminate\Support\Facades\DB::connection()->getDatabaseName();
if (!str_starts_with($dbName, 'zolo_test_')) {
    fwrite(STDERR, "REFUSED: Active database [{$dbName}] is not an isolated zolo_test_* database.\n");
    exit(1);
}

$args = array_slice($argv, 1);
$verifyMode = in_array('--verify-db', $args, true);
$companyArg = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--company-id=')) {
        $companyArg = (int) substr($a, strlen('--company-id='));
    }
}

if ($verifyMode) {
    if (!$companyArg) {
        fwrite(STDERR, "--company-id=<id> is required with --verify-db\n");
        exit(1);
    }

    $sales = Illuminate\Support\Facades\DB::table('sales')
        ->where('company_id', $companyArg)
        ->get();
    $customers = Illuminate\Support\Facades\DB::table('customers')
        ->where('company_id', $companyArg)
        ->where('name', 'Apex Optical Dealers')
        ->get();
    $journalEntries = Illuminate\Support\Facades\DB::table('journal_entries')
        ->where('company_id', $companyArg)
        ->where('reference_type', 'sale')
        ->get();
    $providerAttempts = Illuminate\Support\Facades\DB::table('ai_media_provider_attempts')
        ->where('company_id', $companyArg)
        ->count();

    $journalBalances = [];
    foreach ($journalEntries as $je) {
        $lines = Illuminate\Support\Facades\DB::table('journal_items')
            ->where('journal_entry_id', $je->id)
            ->get();
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += (float) ($line->debit ?? 0);
            $credit += (float) ($line->credit ?? 0);
        }
        $journalBalances[] = ['id' => $je->id, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
    }

    if ($sales->count() !== 1) {
        fwrite(STDERR, "DB VERIFY FAIL: expected 1 Sale row for company {$companyArg}, found {$sales->count()}.\n");
        exit(1);
    }
    if ($customers->count() !== 1) {
        fwrite(STDERR, "DB VERIFY FAIL: expected 1 Customer row for Apex Optical Dealers, found {$customers->count()}.\n");
        exit(1);
    }
    if ($journalEntries->count() !== 1) {
        fwrite(STDERR, "DB VERIFY FAIL: expected 1 Sale JournalEntry row, found {$journalEntries->count()}.\n");
        exit(1);
    }
    if ($providerAttempts !== 1) {
        fwrite(STDERR, "DB VERIFY FAIL: expected 1 AI perception provider attempt, found {$providerAttempts}.\n");
        exit(1);
    }
    foreach ($journalBalances as $jb) {
        if ($jb['debit'] <= 0 || abs($jb['debit'] - $jb['credit']) > 0.01) {
            fwrite(STDERR, "DB VERIFY FAIL: imbalanced JournalEntry {$jb['id']} debit={$jb['debit']} credit={$jb['credit']}.\n");
            exit(1);
        }
    }

    fwrite(STDOUT, 'VERIFY_READY ' . json_encode([
        'sale_id' => $sales->first()->id,
        'reference_no' => $sales->first()->reference_no,
        'grand_total' => $sales->first()->grand_total,
        'customer_id' => $customers->first()->id,
        'provider_attempts' => $providerAttempts,
        'journal_balances' => $journalBalances,
    ], JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}

// Ensure core migrations are applied cleanly on isolated zolo_test_ai_release
if (!Illuminate\Support\Facades\Schema::hasTable('ai_media_processing_tasks')) {
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
}

$suffix = strtoupper(substr(uniqid(), -6));
Illuminate\Support\Facades\DB::table('roles')->updateOrInsert(['id' => 1], [
    'name' => 'Admin',
    'is_active' => true,
    'guard_name' => 'web',
]);

if (Illuminate\Support\Facades\DB::table('general_settings')->count() === 0) {
    Illuminate\Support\Facades\DB::table('general_settings')->insert([
        'site_title' => 'zoloERP Pro',
        'currency' => 1,
        'currency_position' => 'prefix',
        'staff_access' => 'own',
        'date_format' => 'Y-m-d',
        'theme' => 'default.css',
        'disable_signup' => 1,
        'disable_forgot_password' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}
if (Illuminate\Support\Facades\Schema::hasTable('currencies') && Illuminate\Support\Facades\DB::table('currencies')->where('code', 'INR')->count() === 0) {
    Illuminate\Support\Facades\DB::table('currencies')->insert([
        'name' => 'Indian Rupee',
        'code' => 'INR',
        'exchange_rate' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

$sellerName = "Browser Optical Wholesale {$suffix}";
$company = App\Models\Company::create([
    'legal_name' => $sellerName,
    'trade_name' => $sellerName,
    'code' => "BOW-{$suffix}",
    'status' => 'active',
    'country_code' => 'IN',
    'state_code' => '33',
    'timezone' => 'Asia/Kolkata',
]);

$authBranch = $company->branches()->create(['name' => 'Main Optical Branch', 'code' => "MOB-{$suffix}", 'is_active' => true]);
$restrictedBranch = $company->branches()->create(['name' => 'Restricted Branch', 'code' => "RST-{$suffix}", 'is_active' => true]);
$fy = App\Models\Accounting\FiscalYear::create([
    'company_id' => $company->id,
    'name' => 'FY 2026-27',
    'start_date' => '2026-04-01',
    'end_date' => '2027-03-31',
    'status' => 'open',
    'is_closed' => false,
]);

Illuminate\Support\Facades\DB::table('company_industry_settings')->insert([
    'company_id' => $company->id,
    'profile_key' => 'opticals',
    'subtype' => 'wholesale',
    'settings_json' => json_encode(App\Services\Industry\IndustryCatalog::SETTINGS['opticals']),
    'updated_by' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);

$sellerGstin = App\Services\Tax\Gstin::make('33BROWS1234F1Z');
Illuminate\Support\Facades\DB::table('tax_registrations')->insert([
    'company_id' => $company->id,
    'branch_id' => $authBranch->id,
    'legal_name' => $sellerName,
    'trade_name' => $sellerName,
    'gstin' => $sellerGstin,
    'state_code' => '33',
    'status' => 'active',
    'registration_type' => 'regular',
    'effective_from' => '2026-04-01',
    'created_at' => now(),
    'updated_at' => now(),
]);

$username = "br_opt_{$suffix}";
$password = 'BrowserTest!2026';
$admin = App\Models\User::create([
    'name' => $username,
    'email' => "br_opt_{$suffix}@example.com",
    'phone' => '9877700001',
    'password' => bcrypt($password),
    'role_id' => 1,
    'is_active' => true,
    'is_deleted' => false,
]);
$company->users()->attach($admin->id, ['is_default' => true]);
Illuminate\Support\Facades\DB::table('company_user_branches')->insert([
    'company_id' => $company->id,
    'user_id' => $admin->id,
    'branch_id' => $authBranch->id,
]);

app(App\Ai\Services\AiFeatureGate::class)->setCompanySetting($company->id, true, false, [
    'multimodal_enabled' => true,
    'daily_token_limit' => 250000,
]);

config()->set('ai_credits.enabled', true);
config()->set('ai_credits.require_subscription', false);
$bal = app(App\Ai\Billing\Services\AiCreditMeter::class)->balance($company->id);
Illuminate\Support\Facades\DB::table('ai_credit_periods')->where('id', $bal->periodId)->update([
    'included_granted' => 10000,
    'spent_credits' => 0,
    'reserved_credits' => 0,
    'reconcile_required' => 0,
]);
$existingGrant = Illuminate\Support\Facades\DB::table('ai_credit_ledger')
    ->where('period_id', $bal->periodId)
    ->where('kind', 'included_grant')
    ->first();
if ($existingGrant) {
    Illuminate\Support\Facades\DB::table('ai_credit_ledger')->where('id', $existingGrant->id)->update(['amount_credits' => 10000]);
} else {
    Illuminate\Support\Facades\DB::table('ai_credit_ledger')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(),
        'account_id' => $bal->accountId,
        'period_id' => $bal->periodId,
        'company_id' => $company->id,
        'actor_id' => $admin->id,
        'kind' => 'included_grant',
        'amount_credits' => 10000,
        'currency' => 'INR',
        'cost_minor_inr' => 0,
        'rate_card_version' => 'cost_v1',
        'fx_rate_version' => 'fx_2026_11',
        'source_type' => 'monthly_grant',
        'source_id' => $bal->periodId,
        'idempotency_key' => 'grant_' . $bal->periodId,
        'occurred_at' => now(),
        'created_at' => now(),
    ]);
}

$warehouseA = App\Models\Warehouse::create([
    'company_id' => $company->id,
    'branch_id' => $authBranch->id,
    'name' => 'Main Optical Store',
    'address' => 'Anna Salai, Chennai',
    'is_active' => true,
]);
$warehouseB = App\Models\Warehouse::create([
    'company_id' => $company->id,
    'branch_id' => $authBranch->id,
    'name' => 'South Optical Depot',
    'address' => 'Velachery, Chennai',
    'is_active' => true,
]);
$restrictedWarehouse = App\Models\Warehouse::create([
    'company_id' => $company->id,
    'branch_id' => $restrictedBranch->id,
    'name' => 'Restricted Store',
    'address' => 'Coimbatore',
    'is_active' => true,
]);

Illuminate\Support\Facades\DB::table('billers')->insert([
    'company_id' => $company->id,
    'name' => 'Optical Biller',
    'company_name' => $sellerName,
    'email' => "biller_{$suffix}@example.com",
    'phone_number' => '9800000077',
    'address' => 'Chennai',
    'city' => 'Chennai',
    'is_active' => true,
    'created_at' => now(),
    'updated_at' => now(),
]);

$cgId = Illuminate\Support\Facades\DB::table('customer_groups')->insertGetId([
    'company_id' => $company->id,
    'name' => 'Optical Dealers',
    'percentage' => '0',
    'is_active' => true,
    'created_at' => now(),
    'updated_at' => now(),
]);

$supGstin = App\Services\Tax\Gstin::make('27ESSIL1206D1Z');
$supplier = App\Models\Supplier::create([
    'company_id' => $company->id,
    'name' => 'Lens Stock Seed Vendor',
    'phone_number' => '9876500099',
    'email' => "seed_vendor_{$suffix}@example.com",
    'address' => 'Mumbai',
    'city' => 'Mumbai',
    'vat_number' => $supGstin,
    'is_active' => true,
]);
Illuminate\Support\Facades\DB::table('party_tax_profiles')->updateOrInsert(
    ['company_id' => $company->id, 'party_type' => 'supplier', 'party_id' => $supplier->id],
    ['gstin' => $supGstin, 'state_code' => '27', 'registration_type' => 'regular', 'created_at' => now(), 'updated_at' => now()]
);

$unitPcs = App\Models\Unit::create([
    'company_id' => $company->id,
    'unit_code' => 'PCS',
    'unit_name' => 'Pieces',
    'is_active' => true,
]);
$unitPair = App\Models\Unit::create([
    'company_id' => $company->id,
    'unit_code' => 'PAIR',
    'unit_name' => 'Pair',
    'base_unit' => $unitPcs->id,
    'operator' => '*',
    'operation_value' => 2,
    'is_active' => true,
]);

$cat = App\Models\Category::create([
    'company_id' => $company->id,
    'name' => 'Optical Lenses',
    'is_active' => true,
]);
$taxCatId = Illuminate\Support\Facades\DB::table('tax_categories')->insertGetId([
    'company_id' => $company->id,
    'name' => 'GST 12%',
    'supply_type' => 'taxable',
    'created_at' => now(),
    'updated_at' => now(),
]);
Illuminate\Support\Facades\DB::table('tax_rates')->insert([
    'company_id' => $company->id,
    'tax_category_id' => $taxCatId,
    'rate' => 12.0,
    'effective_from' => '2026-04-01',
    'created_at' => now(),
    'updated_at' => now(),
]);
if (Illuminate\Support\Facades\Schema::hasTable('hsn_sac_codes')) {
    Illuminate\Support\Facades\DB::table('hsn_sac_codes')->insert([
        'company_id' => $company->id,
        'code' => '9001',
        'kind' => 'hsn',
        'description' => 'Optical elements and lenses',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

$productA = App\Models\Product::forceCreate([
    'company_id' => $company->id,
    'name' => 'LB-364 Blue Cut Lens',
    'code' => 'LB-364',
    'type' => 'standard',
    'barcode_symbology' => 'code128',
    'category_id' => $cat->id,
    'unit_id' => $unitPcs->id,
    'purchase_unit_id' => $unitPcs->id,
    'sale_unit_id' => $unitPcs->id,
    'cost' => '200.00',
    'price' => '450.00',
    'tax_category_id' => $taxCatId,
    'hsn_code' => '9001',
    'is_active' => true,
]);

foreach ([
    'inventory' => 'asset',
    'ap' => 'liability',
    'ar' => 'asset',
    'sales' => 'revenue',
    'cogs' => 'expense',
    'input_tax_cgst' => 'asset',
    'input_tax_sgst' => 'asset',
    'input_tax_igst' => 'asset',
    'output_tax_cgst' => 'liability',
    'output_tax_sgst' => 'liability',
    'output_tax_igst' => 'liability',
    'goods_received_not_invoiced' => 'liability',
    'goods_delivered_not_invoiced' => 'asset',
    'rounding' => 'expense',
] as $role => $type) {
    $acc = App\Models\Accounting\ChartOfAccount::forceCreate([
        'company_id' => $company->id,
        'code' => strtoupper($role) . '_' . $suffix,
        'name' => $role,
        'type' => $type,
        'sub_type' => $role,
        'is_active' => true,
    ]);
    Illuminate\Support\Facades\DB::table('semantic_account_mappings')->updateOrInsert(
        ['company_id' => $company->id, 'semantic_role' => $role],
        ['account_id' => $acc->id, 'is_active' => true, 'account_code' => $acc->code, 'account_name' => $role, 'category' => 'core']
    );
}

Illuminate\Support\Facades\DB::table('document_series')->insert([
    'company_id' => $company->id,
    'branch_id' => $authBranch->id,
    'financial_year_id' => $fy->id,
    'document_type' => 'sale',
    'code' => 'MAIN',
    'prefix' => 'SINV-',
    'suffix' => '',
    'next_number' => 1,
    'padding' => 6,
    'reset_policy' => 'financial_year',
    'is_default' => true,
    'created_at' => now(),
    'updated_at' => now(),
]);

// Seed opening stock on LB-364 Blue Cut Lens in Main Optical Store
app(App\Services\Commercial\CommercialApplicationService::class)->create('purchase', [
    'supplier_id' => $supplier->id,
    'warehouse_id' => $warehouseA->id,
    'business_date' => '2026-11-01',
    'status' => 1,
    'payment_status' => 1,
    'items' => [[
        'product_id' => $productA->id,
        'qty' => 40,
        'purchase_unit_id' => $unitPcs->id,
        'net_unit_cost' => 200,
    ]],
], "seed-browser-{$suffix}", $admin->id, new App\Services\Platform\CompanyContext($company->id, $authBranch->id, $fy->id));

fwrite(STDOUT, 'SEED_READY ' . json_encode([
    'company_id' => $company->id,
    'branch_id' => $authBranch->id,
    'fy_id' => $fy->id,
    'seller_name' => $sellerName,
    'seller_gstin' => $sellerGstin,
    'username' => $username,
    'password' => $password,
    'warehouse_a_id' => $warehouseA->id,
    'warehouse_a_name' => $warehouseA->name,
    'warehouse_b_id' => $warehouseB->id,
    'restricted_warehouse_name' => $restrictedWarehouse->name,
    'product_a_id' => $productA->id,
    'unit_pcs_id' => $unitPcs->id,
    'unit_pair_id' => $unitPair->id,
    'customer_group_id' => $cgId,
], JSON_THROW_ON_ERROR) . "\n");

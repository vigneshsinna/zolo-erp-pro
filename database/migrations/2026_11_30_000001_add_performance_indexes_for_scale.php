<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive performance indexes for high-volume imported databases.
     * Every index creation is idempotent and checks table/column/index existence first.
     */
    private const INDEXES = [
        'product_sales' => [
            'idx_ps_sale_id' => ['sale_id'],
            'idx_ps_product_id' => ['product_id'],
            'idx_ps_company_sale' => ['company_id', 'sale_id'],
            'idx_ps_company_product' => ['company_id', 'product_id'],
        ],
        'product_purchases' => [
            'idx_pp_purchase_id' => ['purchase_id'],
            'idx_pp_product_id' => ['product_id'],
            'idx_pp_company_purchase' => ['company_id', 'purchase_id'],
            'idx_pp_company_product' => ['company_id', 'product_id'],
        ],
        'product_warehouse' => [
            'idx_pw_product_id' => ['product_id'],
            'idx_pw_warehouse_product' => ['warehouse_id', 'product_id'],
            'idx_pw_company_wh_product' => ['company_id', 'warehouse_id', 'product_id'],
        ],
        'payments' => [
            'idx_pay_sale_id' => ['sale_id'],
            'idx_pay_purchase_id' => ['purchase_id'],
            'idx_pay_cash_register_id' => ['cash_register_id'],
            'idx_pay_company_created' => ['company_id', 'created_at'],
            'idx_pay_company_payment_at' => ['company_id', 'payment_at'],
        ],
        'sales' => [
            'idx_sales_company_created' => ['company_id', 'created_at'],
            'idx_sales_company_wh_status_dt' => ['company_id', 'warehouse_id', 'sale_status', 'created_at'],
            'idx_sales_customer_id' => ['customer_id'],
        ],
        'purchases' => [
            'idx_purchases_company_created' => ['company_id', 'created_at'],
            'idx_purchases_company_wh_status_dt' => ['company_id', 'warehouse_id', 'status', 'created_at'],
            'idx_purchases_supplier_id' => ['supplier_id'],
        ],
        'returns' => [
            'idx_returns_company_wh_created' => ['company_id', 'warehouse_id', 'created_at'],
            'idx_returns_customer_id' => ['customer_id'],
            'idx_returns_sale_id' => ['sale_id'],
        ],
        'return_purchases' => [
            'idx_ret_purch_company_wh_created' => ['company_id', 'warehouse_id', 'created_at'],
            'idx_ret_purch_supplier_id' => ['supplier_id'],
            'idx_ret_purch_purchase_id' => ['purchase_id'],
        ],
        'expenses' => [
            'idx_expenses_company_wh_created' => ['company_id', 'warehouse_id', 'created_at'],
        ],
        'incomes' => [
            'idx_incomes_company_wh_created' => ['company_id', 'warehouse_id', 'created_at'],
        ],
        'quotations' => [
            'idx_quotations_company_wh_created' => ['company_id', 'warehouse_id', 'created_at'],
            'idx_quotations_customer_id' => ['customer_id'],
        ],
        'payrolls' => [
            'idx_payrolls_company_created' => ['company_id', 'created_at'],
        ],
        'journal_items' => [
            'idx_ji_company_coa_je' => ['company_id', 'chart_of_account_id', 'journal_entry_id'],
            'idx_ji_company_je_coa' => ['company_id', 'journal_entry_id', 'chart_of_account_id'],
        ],
        'account_open_items' => [
            'idx_aoi_company_branch_party_date' => ['company_id', 'branch_id', 'party_type', 'document_date'],
            'idx_aoi_company_branch_src' => ['company_id', 'branch_id', 'source_type', 'source_id'],
        ],
        'account_allocations' => [
            'idx_aa_company_alloc_date' => ['company_id', 'allocation_date'],
        ],
        'stock_movement_lines' => [
            'idx_sml_company_wh_product' => ['company_id', 'warehouse_id', 'product_id'],
        ],
        'products' => [
            'idx_prod_company_active_alert' => ['company_id', 'is_active', 'alert_quantity'],
        ],
        'customers' => [
            'idx_cust_company_active' => ['company_id', 'is_active'],
        ],
        'suppliers' => [
            'idx_supp_company_active' => ['company_id', 'is_active'],
        ],
        'categories' => [
            'idx_cat_company_active' => ['company_id', 'is_active'],
        ],
        'product_variants' => [
            'idx_pv_product_id' => ['product_id'],
            'idx_pv_company_product' => ['company_id', 'product_id'],
        ],
        'product_batches' => [
            'idx_pb_product_id' => ['product_id'],
            'idx_pb_company_product' => ['company_id', 'product_id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $existing = Schema::getIndexes($table);
            $existingNames = array_column($existing, 'name');
            $existingColumns = array_map(
                static fn (array $index) => $index['columns'] ?? [],
                $existing
            );

            $toAdd = [];
            foreach ($indexes as $name => $columns) {
                if (in_array($name, $existingNames, true)) {
                    continue;
                }
                if (in_array($columns, $existingColumns, true)) {
                    continue;
                }
                if (!Schema::hasColumns($table, $columns)) {
                    continue;
                }
                $toAdd[$name] = $columns;
            }

            if ($toAdd === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($toAdd) {
                foreach ($toAdd as $name => $columns) {
                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $existingNames = array_column(Schema::getIndexes($table), 'name');
            $toDrop = array_values(array_filter(
                array_keys($indexes),
                static fn (string $name) => in_array($name, $existingNames, true)
            ));

            if ($toDrop === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($toDrop) {
                foreach ($toDrop as $name) {
                    $blueprint->dropIndex($name);
                }
            });
        }
    }
};

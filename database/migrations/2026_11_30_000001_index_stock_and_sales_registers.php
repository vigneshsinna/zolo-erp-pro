<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->usesMySql() && Schema::getColumnType('product_warehouse', 'product_id') === 'varchar') {
            $this->assertWarehouseProductIdsConvertible();
            Schema::table('product_warehouse', fn (Blueprint $table) => $table->unsignedInteger('product_id')->change());
        }

        $this->addIndex('product_warehouse', ['company_id', 'product_id', 'warehouse_id', 'qty'], 'warehouse_stock_product_lookup');
        $this->addIndex('product_warehouse', ['company_id', 'warehouse_id', 'product_id', 'qty'], 'warehouse_stock_location_lookup');
        $this->addIndex('product_sales', ['company_id', 'sale_id', 'product_id'], 'sale_line_company_sale_lookup');
        $this->addIndex('products', ['company_id', 'is_active', 'alert_quantity'], 'products_company_stock_alert_lookup');
        $this->addIndex('sales', ['company_id', 'deleted_at', 'id'], 'sales_company_recent_lookup');
    }

    public function assertWarehouseProductIdsConvertible(): void
    {
        if (!$this->usesMySql() || Schema::getColumnType('product_warehouse', 'product_id') !== 'varchar') {
            return;
        }

        $invalidId = DB::table('product_warehouse')
            ->whereRaw("product_id NOT REGEXP '^(0|[1-9][0-9]{0,9})$'")
            ->orWhereRaw("CHAR_LENGTH(product_id) = 10 AND product_id > '4294967295'")
            ->exists();
        if ($invalidId) {
            throw new RuntimeException('Warehouse stock contains product IDs that cannot be converted losslessly to unsigned integers.');
        }
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropIndex('sales_company_recent_lookup'));
        Schema::table('products', fn (Blueprint $table) => $table->dropIndex('products_company_stock_alert_lookup'));
        Schema::table('product_sales', fn (Blueprint $table) => $table->dropIndex('sale_line_company_sale_lookup'));
        Schema::table('product_warehouse', function (Blueprint $table) {
            $table->dropIndex('warehouse_stock_product_lookup');
            $table->dropIndex('warehouse_stock_location_lookup');
        });

        if ($this->usesMySql()) {
            Schema::table('product_warehouse', fn (Blueprint $table) => $table->string('product_id', 191)->change());
        }
    }

    private function usesMySql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function addIndex(string $table, array $columns, string $index): void
    {
        if (!Schema::hasIndex($table, $index)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $index));
        }
    }
};

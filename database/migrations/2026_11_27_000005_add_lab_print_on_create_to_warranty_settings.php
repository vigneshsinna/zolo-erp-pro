<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_warranty_settings') && !Schema::hasColumn('company_warranty_settings', 'lab_no_print_on_create')) {
            Schema::table('company_warranty_settings', function (Blueprint $table) {
                $table->boolean('lab_no_print_on_create')->default(false)->after('lab_no_auto_on_create');
            });
        }

        if (Schema::hasTable('sales_orders') && !Schema::hasColumn('sales_orders', 'lab_no')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                $table->string('lab_no', 64)->nullable()->after('reference_no');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('company_warranty_settings') && Schema::hasColumn('company_warranty_settings', 'lab_no_print_on_create')) {
            Schema::table('company_warranty_settings', function (Blueprint $table) {
                $table->dropColumn('lab_no_print_on_create');
            });
        }

        if (Schema::hasTable('sales_orders') && Schema::hasColumn('sales_orders', 'lab_no')) {
            Schema::table('sales_orders', function (Blueprint $table) {
                $table->dropColumn('lab_no');
            });
        }
    }
};

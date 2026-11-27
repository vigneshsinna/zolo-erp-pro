<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_warranty_settings') && !Schema::hasColumn('company_warranty_settings', 'bulk_print_enabled')) {
            Schema::table('company_warranty_settings', function (Blueprint $table) {
                $table->boolean('bulk_print_enabled')->default(false)->after('shipping_labels_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('company_warranty_settings') && Schema::hasColumn('company_warranty_settings', 'bulk_print_enabled')) {
            Schema::table('company_warranty_settings', function (Blueprint $table) {
                $table->dropColumn('bulk_print_enabled');
            });
        }
    }
};

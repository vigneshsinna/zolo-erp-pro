<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('categories')) {
            Schema::table('categories', function (Blueprint $table) {
                if (!Schema::hasColumn('categories', 'has_warranty')) {
                    $after = Schema::hasColumn('categories', 'is_active') ? 'is_active' : null;
                    $col = $table->boolean('has_warranty')->nullable();
                    if ($after) {
                        $col->after($after);
                    }
                }
                if (!Schema::hasColumn('categories', 'default_warranty_months')) {
                    $after = Schema::hasColumn('categories', 'has_warranty') ? 'has_warranty' : null;
                    $col = $table->unsignedSmallInteger('default_warranty_months')->nullable();
                    if ($after) {
                        $col->after($after);
                    }
                }
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (!Schema::hasColumn('products', 'warranty_enabled')) {
                    // null = inherit from category, 1 = force enable, 0 = force exclude
                    $after = Schema::hasColumn('products', 'warranty_type') ? 'warranty_type' : null;
                    $col = $table->boolean('warranty_enabled')->nullable();
                    if ($after) {
                        $col->after($after);
                    }
                }
            });
        }

        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'lab_no')) {
                    $after = Schema::hasColumn('sales', 'reference_no') ? 'reference_no' : null;
                    $col = $table->string('lab_no', 64)->nullable();
                    if ($after) {
                        $col->after($after);
                    }
                    $table->index('lab_no', 'sales_lab_no_index');
                }
                if (!Schema::hasColumn('sales', 'end_user_name')) {
                    $table->string('end_user_name', 191)->nullable();
                }
                if (!Schema::hasColumn('sales', 'end_user_phone')) {
                    $table->string('end_user_phone', 50)->nullable();
                }
                if (!Schema::hasColumn('sales', 'end_user_email')) {
                    $table->string('end_user_email', 191)->nullable();
                }
                if (!Schema::hasColumn('sales', 'end_user_address')) {
                    $table->text('end_user_address')->nullable();
                }
                if (!Schema::hasColumn('sales', 'customer_order_no')) {
                    $table->string('customer_order_no', 191)->nullable();
                }
                if (!Schema::hasColumn('sales', 'order_no')) {
                    $table->string('order_no', 191)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (Schema::hasColumn('sales', 'lab_no')) {
                    $table->dropIndex('sales_lab_no_index');
                    $table->dropColumn('lab_no');
                }
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'warranty_enabled')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('warranty_enabled');
            });
        }

        if (Schema::hasTable('categories')) {
            Schema::table('categories', function (Blueprint $table) {
                $drop = array_values(array_filter(
                    ['default_warranty_months', 'has_warranty'],
                    fn ($col) => Schema::hasColumn('categories', $col)
                ));
                if (!empty($drop)) {
                    $table->dropColumn($drop);
                }
            });
        }
    }
};

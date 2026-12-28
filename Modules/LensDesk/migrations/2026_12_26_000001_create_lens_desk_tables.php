<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lens_desk_settings', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id')->primary();
            $t->boolean('enabled')->default(false);
            $t->boolean('receiving')->default(false);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('lens_desk_preferences', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('mode', 8);
            $t->primary(['company_id', 'user_id']);
            $t->timestamps();
        });
        Schema::create('lens_desk_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id');
            $t->uuid('token');
            $t->string('fingerprint', 64);
            $t->unsignedBigInteger('order_id')->nullable();
            $t->unique(['company_id', 'token']);
            $t->timestamps();
        });
        Schema::create('lens_desk_order_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('item_id');
            $t->string('eye', 1);
            $t->string('source', 16);
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->unsignedBigInteger('blank_id')->nullable();
            $t->decimal('pair_rate', 16, 4);
            $t->string('price_source', 16);
            $t->string('reason')->nullable();
            $t->unique(['company_id', 'item_id']);
            $t->timestamps();
        });
        Schema::create('lens_desk_customer_prices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('product_id');
            $t->decimal('rate', 16, 4);
            $t->date('starts');
            $t->date('ends');
            $t->index(['company_id', 'customer_id', 'product_id'], 'ld_prices');
            $t->timestamps();
        });
        Schema::create('lens_desk_skus', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('product_id');
            $t->string('brand', 60);
            $t->string('lens', 100);
            $t->string('base', 8);
            $t->string('addition', 8);
            $t->string('eye', 1);
            $t->unique(['company_id', 'product_id']);
            $t->unique(['company_id', 'brand', 'lens', 'base', 'addition', 'eye'], 'ld_identity');
            $t->timestamps();
        });
        Schema::create('lens_desk_imports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('user_id');
            $t->string('kind', 16);
            $t->string('fingerprint', 64);
            $t->longText('payload')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->index(['company_id', 'fingerprint']);
            $t->timestamps();
        });
        Schema::create('lens_desk_receipt_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->uuid('import_id');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('purchase_id');
            $t->unsignedBigInteger('purchase_line_id');
            $t->decimal('quantity', 16, 4);
            $t->unique(['company_id', 'item_id']);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['receipt_links', 'imports', 'skus', 'customer_prices', 'order_lines', 'orders', 'preferences', 'settings'] as $name) {
            Schema::dropIfExists('lens_desk_'.$name);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('warranties')) {
            Schema::create('warranties', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();

                // Commercial order & item lineage
                $table->unsignedBigInteger('sale_id')->nullable()->index();
                $table->unsignedBigInteger('product_sale_id')->nullable()->index();
                $table->string('sale_order_no', 80)->nullable();
                $table->string('lab_no', 64)->nullable()->index();

                // Product & category snapshot
                $table->unsignedBigInteger('product_id')->nullable()->index();
                $table->unsignedBigInteger('category_id')->nullable()->index();
                $table->string('product_name', 255);
                $table->string('serial_number', 80);
                $table->string('batch_number', 80)->nullable();
                $table->date('manufacturing_date')->nullable();

                // Retailer / Dealer (billed customer on the invoice/order)
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->string('retailer_name', 255)->nullable();

                // End User (warranty beneficiary)
                $table->string('end_user_name', 255);
                $table->string('end_user_phone', 30)->nullable()->index();
                $table->string('end_user_email', 191)->nullable();
                $table->text('end_user_address')->nullable();
                $table->string('end_user_photo', 255)->nullable();

                // Company-configurable specification payload (optical Rx, serials, wattage, etc.)
                $table->json('specs_json')->nullable();

                // Coverage & claim lifecycle
                $table->date('purchase_date');
                $table->unsignedSmallInteger('warranty_months')->default(12);
                $table->date('expiry_date')->index();
                $table->string('status', 24)->default('active')->index(); // active | expired | under_claim | approved | rejected | resolved | void
                $table->text('notes')->nullable();
                $table->date('claim_date')->nullable();
                $table->text('claim_notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();

                $table->timestamps();
                $table->softDeletes();

                $table->unique(['company_id', 'serial_number'], 'warranties_company_serial_unique');
                $table->index(['company_id', 'status', 'expiry_date'], 'warranties_company_status_expiry_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('warranties');
    }
};

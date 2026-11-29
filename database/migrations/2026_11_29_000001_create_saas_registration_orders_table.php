<?php

use App\Support\MigrationConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('saas_registration_orders')) {
            Schema::create('saas_registration_orders', function (Blueprint $table) {
                $table->id();
                $table->string('order_token', 64);
                $table->string('legal_name', 255);
                $table->string('trade_name', 255)->nullable();
                $table->string('industry', 50);
                $table->string('subtype', 50)->nullable();
                $table->string('state_code', 20)->nullable();
                $table->string('gstin', 30)->nullable();
                $table->string('admin_name', 255);
                $table->string('admin_email', 255);
                $table->string('admin_phone', 50);
                $table->string('password_hash', 255);
                $table->unsignedBigInteger('saas_plan_id');
                $table->string('billing_cycle', 20);
                $table->decimal('amount', 14, 2)->default(0);
                $table->string('currency_code', 10)->default('INR');
                $table->string('payment_gateway', 30)->default('razorpay');
                $table->string('razorpay_order_id', 100)->nullable();
                $table->string('razorpay_payment_id', 100)->nullable();
                $table->string('razorpay_signature', 255)->nullable();
                $table->string('status', 30)->default('pending');
                $table->string('failure_reason', 500)->nullable();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        MigrationConstraints::unique('saas_registration_orders', 'saas_reg_orders_token_unique', ['order_token']);
        MigrationConstraints::index('saas_registration_orders', 'saas_reg_orders_email_status_idx', ['admin_email', 'status']);
        MigrationConstraints::index('saas_registration_orders', 'saas_reg_orders_user_idx', ['user_id']);
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_registration_orders');
    }
};

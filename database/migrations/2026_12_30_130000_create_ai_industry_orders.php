<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ai_industry_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('customer_id');
            $table->string('skill', 64);
            $table->string('channel_id', 32);
            $table->char('message_key', 64)->unique();
            $table->unsignedBigInteger('received_at');
            $table->string('kind', 12);
            $table->text('sender');
            $table->text('message');
            $table->mediumText('extraction')->nullable();
            $table->mediumText('review')->nullable();
            $table->uuid('review_token')->nullable();
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->unsignedBigInteger('financial_year_id')->nullable();
            $table->string('status', 24)->default('new');
            $table->uuid('proposal_id')->nullable()->unique();
            $table->unsignedBigInteger('sale_id')->nullable()->unique();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->char('reply_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'status', 'created_at'], 'industry_order_inbox');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_industry_orders');
    }
};

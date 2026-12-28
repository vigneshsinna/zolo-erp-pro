<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('optical_register_matches', function (Blueprint $table) {
            $table->id();
            $table->uuid('proposal_id')->index();
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('customer_key', 120)->index();
            $table->string('type_key', 120)->index();
        });
        Schema::create('optical_rx_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('financial_year_id');
            $table->string('execution_key', 150);
            $table->json('jobs');
            $table->timestamp('created_at');
            $table->unique(['company_id', 'execution_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('optical_rx_batches');
        Schema::dropIfExists('optical_register_matches');
    }
};

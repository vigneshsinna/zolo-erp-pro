<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('optical_stock_family_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('family_key', 80);
            $table->json('answers');
            $table->unsignedBigInteger('confirmed_by');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('financial_year_id');
            $table->unsignedInteger('initial_count');
            $table->string('preview_hash', 64);
            $table->timestamps();
            $table->unique(['company_id', 'family_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('optical_stock_family_rules');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive, reversible singleton table for Developer Portal AI engine overrides.
     * API keys ALWAYS stay in .env and are never persisted here.
     */
    public function up(): void
    {
        if (! Schema::hasTable('platform_ai_settings')) {
            Schema::create('platform_ai_settings', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->string('reasoning_provider', 40)->nullable();
                $table->string('reasoning_model', 120)->nullable();
                $table->string('perception_provider', 40)->nullable();
                $table->string('perception_model', 120)->nullable();
                $table->boolean('perception_fallback_enabled')->default(true);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_ai_settings');
    }
};

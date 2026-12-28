<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive, reversible schema for durable AI plan checkpoints and lease recovery (Phase 09).
     * Never stores private reasoning, raw prompts, or secrets.
     */
    public function up(): void
    {
        if (!Schema::hasTable('ai_plan_checkpoints')) {
            Schema::create('ai_plan_checkpoints', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('actor_id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('financial_year_id');
                $table->string('thread_id', 36)->nullable();
                $table->string('skill_id', 64);
                $table->unsignedInteger('plan_version')->default(1);
                $table->string('status', 32)->default('pending');
                $table->unsignedInteger('revision')->default(1);
                $table->json('completed_steps_json');
                $table->json('evidence_refs_json');
                $table->string('resume_cursor', 64)->nullable();
                $table->string('effect_key', 128)->nullable();
                $table->string('lease_owner', 64)->nullable();
                $table->timestamp('lease_expires_at')->nullable();
                $table->timestamp('expires_at');
                $table->unsignedSmallInteger('attempt_count')->default(0);
                $table->string('last_error_code', 80)->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status', 'lease_expires_at'], 'idx_ai_plan_cp_company_lease');
                $table->index(['company_id', 'actor_id', 'status'], 'idx_ai_plan_cp_company_actor');
                $table->unique(['company_id', 'effect_key'], 'uniq_ai_plan_cp_company_effect');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_plan_checkpoints');
    }
};

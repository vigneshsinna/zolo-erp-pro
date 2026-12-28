<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ai_trace_spans')) {
            Schema::create('ai_trace_spans', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('trace_id', 64);
                $table->string('run_id', 36);
                $table->string('span_id', 32);
                $table->string('parent_span_id', 32)->nullable();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('financial_year_id')->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('span_kind', 32);
                $table->string('name', 120);
                $table->string('status', 24)->default('ok');
                $table->string('error_code', 80)->nullable();
                $table->unsignedInteger('duration_ms')->default(0);
                $table->unsignedInteger('input_tokens')->nullable();
                $table->unsignedInteger('output_tokens')->nullable();
                $table->unsignedInteger('credits_debited')->nullable();
                $table->json('attributes_json')->nullable();
                $table->timestamp('started_at', 3)->nullable();
                $table->timestamp('ended_at', 3)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['company_id', 'created_at'], 'idx_ai_spans_company_created');
                $table->index(['company_id', 'trace_id', 'started_at'], 'idx_ai_spans_company_trace');
                $table->index(['company_id', 'run_id', 'started_at'], 'idx_ai_spans_company_run');
                $table->index(['company_id', 'span_kind', 'status', 'created_at'], 'idx_ai_spans_company_kind_status');
            });
        }

        if (!Schema::hasTable('ai_evaluation_runs')) {
            Schema::create('ai_evaluation_runs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('financial_year_id')->nullable();
                $table->unsignedBigInteger('triggered_by')->nullable();
                $table->string('suite_version', 40);
                $table->string('release_tag', 64);
                $table->string('execution_mode', 40);
                $table->unsignedInteger('total_cases');
                $table->unsignedInteger('passed_cases');
                $table->unsignedInteger('failed_cases');
                $table->unsignedInteger('feedback_cases_count')->default(0);
                $table->decimal('pass_rate_pct', 5, 2);
                $table->decimal('deterministic_share', 5, 4);
                $table->decimal('p50_ms', 10, 3);
                $table->decimal('p95_ms', 10, 3);
                $table->unsignedInteger('paid_exact_read_violations')->default(0);
                $table->unsignedInteger('unauthorized_access_violations')->default(0);
                $table->boolean('release_blocked')->default(false);
                $table->json('blockers_json')->nullable();
                $table->json('cases_json')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'created_at'], 'idx_ai_eval_company_created');
                $table->index(['company_id', 'release_tag', 'created_at'], 'idx_ai_eval_company_release');
            });
        }

        if (!Schema::hasTable('ai_response_feedback')) {
            Schema::create('ai_response_feedback', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('financial_year_id');
                $table->unsignedBigInteger('actor_id');
                $table->string('thread_id', 36)->nullable();
                $table->string('run_id', 36);
                $table->string('message_id', 36)->nullable();
                $table->string('trace_id', 64)->nullable();
                $table->string('skill_id', 64)->nullable();
                $table->string('route', 32)->nullable();
                $table->string('release_tag', 64)->nullable();
                $table->string('rating', 16);
                $table->string('category', 40)->nullable();
                $table->string('comment_redacted', 500)->nullable();
                $table->string('review_status', 24)->default('open');
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_notes', 500)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'actor_id', 'run_id'], 'uq_ai_feedback_company_actor_run');
                $table->index(['company_id', 'rating', 'created_at'], 'idx_ai_feedback_company_rating');
                $table->index(['company_id', 'skill_id', 'rating', 'created_at'], 'idx_ai_feedback_company_skill');
                $table->index(['company_id', 'review_status', 'created_at'], 'idx_ai_feedback_company_status');
            });
        }

        if (!Schema::hasTable('ai_feedback_loop_rules')) {
            Schema::create('ai_feedback_loop_rules', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->uuid('source_feedback_id')->nullable();
                $table->string('rule_type', 32);
                $table->string('skill_id', 64)->nullable();
                $table->string('title', 140);
                $table->json('payload_json');
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('approved_by');
                $table->timestamp('approved_at');
                $table->unsignedBigInteger('revoked_by')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'rule_type', 'is_active'], 'idx_ai_loop_company_type_active');
                $table->index(['company_id', 'skill_id', 'is_active'], 'idx_ai_loop_company_skill_active');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_feedback_loop_rules');
        Schema::dropIfExists('ai_response_feedback');
        Schema::dropIfExists('ai_evaluation_runs');
        Schema::dropIfExists('ai_trace_spans');
    }
};

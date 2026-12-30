<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_answer_memories')) {
            return;
        }

        Schema::create('ai_answer_memories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('scope_type', 40);
            $table->string('memory_key', 160);
            $table->string('question_type', 40);
            $table->string('prompt_label', 255);
            $table->string('answer_value', 255);
            $table->string('answer_label', 255);
            $table->json('answer_payload')->nullable();
            $table->uuid('source_task_id')->nullable();
            $table->uuid('source_thread_id')->nullable();
            $table->unsignedInteger('use_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamps();

            $table->unique(
                ['company_id', 'branch_id', 'actor_id', 'scope_type', 'memory_key'],
                'ai_ans_mem_scope_uq'
            );
            $table->index(
                ['company_id', 'branch_id', 'actor_id', 'revoked_at'],
                'ai_ans_mem_active_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_answer_memories');
    }
};

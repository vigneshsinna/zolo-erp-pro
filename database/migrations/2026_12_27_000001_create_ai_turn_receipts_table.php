<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive, reversible schema for atomic AI turn admission and replay receipts (Phase 04).
     */
    public function up(): void
    {
        if (!Schema::hasTable('ai_turn_receipts')) {
            Schema::create('ai_turn_receipts', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('actor_id');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('financial_year_id');
                $table->string('thread_namespace', 48);
                $table->string('client_turn_id', 36);
                $table->string('payload_hash', 64);
                $table->string('resolved_thread_id', 36);
                $table->string('run_id', 36)->nullable();
                $table->string('status', 24)->default('claimed');
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->longText('response_json')->nullable();
                $table->timestamp('claimed_at');
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['actor_id', 'company_id', 'branch_id', 'financial_year_id', 'thread_namespace', 'client_turn_id'],
                    'uniq_ai_turn_receipt_scope_key'
                );
                $table->index(['company_id', 'status', 'claimed_at'], 'idx_ai_turn_receipts_company_status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_turn_receipts');
    }
};

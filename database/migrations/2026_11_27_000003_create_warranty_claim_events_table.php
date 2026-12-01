<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('warranty_claim_events')) {
            Schema::create('warranty_claim_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('warranty_id')->index();
                $table->string('from_status', 24)->nullable();
                $table->string('to_status', 24);
                $table->text('remarks')->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->date('event_date');
                $table->timestamps();

                $table->index(['company_id', 'warranty_id'], 'wce_company_warranty_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('warranty_claim_events');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('optical_intake_items')) {
            return;
        }

        Schema::create('optical_intake_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('source', 24)->default('upload'); // upload | whatsapp
            $table->string('external_message_id', 191)->nullable();
            $table->string('sender_phone', 40)->nullable();
            $table->unsignedBigInteger('matched_customer_id')->nullable();
            $table->string('media_kind', 16); // image | pdf | audio
            $table->string('media_path', 255);
            $table->string('media_mime', 100);
            $table->string('original_filename', 191)->nullable();
            $table->string('provider', 32)->nullable(); // gemini | nvidia
            $table->string('model', 120)->nullable();
            $table->string('status', 24)->default('queued'); // queued | extracted | failed | converted | dismissed
            $table->decimal('confidence', 5, 4)->nullable();
            $table->longText('raw_transcript')->nullable();
            $table->json('extracted_rows_json')->nullable();
            $table->text('error_message')->nullable();
            $table->json('sales_order_ids_json')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'status', 'created_at'], 'oi_company_branch_status_idx');
            $table->unique(['company_id', 'external_message_id'], 'oi_company_ext_msg_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('optical_intake_items');
    }
};

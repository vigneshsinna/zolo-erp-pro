<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('optical_register_matches', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id')->nullable()->after('id');
            $table->unsignedBigInteger('branch_id')->nullable()->after('company_id');
            $table->uuid('source_extraction_id')->nullable()->after('proposal_id');
            $table->unsignedBigInteger('approved_by')->nullable()->after('type_key');
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->unsignedBigInteger('revoked_by')->nullable()->after('approved_at');
            $table->timestamp('revoked_at')->nullable()->after('revoked_by');
            $table->string('revocation_reason', 200)->nullable()->after('revoked_at');

            $table->index(['company_id', 'branch_id', 'customer_key', 'revoked_at'], 'opt_reg_match_gov_idx');
        });
    }

    public function down(): void
    {
        Schema::table('optical_register_matches', function (Blueprint $table): void {
            $table->dropIndex('opt_reg_match_gov_idx');
            $table->dropColumn([
                'company_id',
                'branch_id',
                'source_extraction_id',
                'approved_by',
                'approved_at',
                'revoked_by',
                'revoked_at',
                'revocation_reason',
            ]);
        });
    }
};

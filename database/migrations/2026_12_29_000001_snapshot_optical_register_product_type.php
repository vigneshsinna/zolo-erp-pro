<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('optical_register_matches', function (Blueprint $table): void {
            $table->unsignedBigInteger('product_type_id')->nullable();
            $table->index(['company_id', 'branch_id', 'type_key', 'revoked_at'], 'opt_reg_type_alias_idx');
        });
    }

    public function down(): void
    {
        Schema::table('optical_register_matches', function (Blueprint $table): void {
            $table->dropIndex('opt_reg_type_alias_idx');
            $table->dropColumn('product_type_id');
        });
    }
};

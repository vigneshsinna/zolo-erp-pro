<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ai_industry_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->uuid('master_proposal_id')->nullable()->after('proposal_id');
            $table->mediumText('missing_masters')->nullable()->after('review');
            $table->text('last_error')->nullable()->after('reply_key');
        });
    }

    public function down(): void
    {
        Schema::table('ai_industry_orders', function (Blueprint $table) {
            $table->dropColumn(['master_proposal_id', 'missing_masters', 'last_error']);
            $table->unsignedBigInteger('customer_id')->nullable(false)->change();
        });
    }
};

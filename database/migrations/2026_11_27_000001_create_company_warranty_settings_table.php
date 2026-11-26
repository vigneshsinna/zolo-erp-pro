<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('company_warranty_settings')) {
            Schema::create('company_warranty_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();

                // Core warranty module switches & numbering
                $table->boolean('warranty_enabled')->default(false);
                $table->string('serial_prefix', 24)->default('WRN-');
                $table->unsignedInteger('serial_next_number')->default(1);
                $table->unsignedTinyInteger('serial_padding')->default(6);
                $table->unsignedSmallInteger('default_warranty_months')->default(12);
                $table->string('default_category_policy', 32)->default('opt_in'); // opt_in | all_unless_excluded
                $table->boolean('auto_create_on_sale')->default(true);
                $table->boolean('require_end_user_on_warranty_sale')->default(false);
                $table->boolean('allow_public_verification')->default(true);

                // Dynamic specification schema & card legal terms (zero hardcoded presets in runtime)
                $table->json('custom_spec_schema_json')->nullable();
                $table->text('card_terms_text')->nullable();

                // Lab / Job / Tray numbering & receipt print settings
                $table->boolean('lab_no_enabled')->default(false);
                $table->string('lab_no_prefix', 30)->nullable()->default('');
                $table->unsignedInteger('lab_no_next')->default(1);
                $table->unsignedTinyInteger('lab_no_padding')->default(0);
                $table->string('lab_no_reset_mode', 20)->default('continuous'); // continuous | daily | monthly | cyclic
                $table->unsignedInteger('lab_no_max')->nullable();
                $table->string('lab_no_last_reset_period', 20)->nullable();
                $table->boolean('lab_no_auto_on_create')->default(true);
                $table->boolean('lab_no_auto_on_print')->default(true);
                $table->string('lab_no_label', 40)->nullable()->default('Job / Lab No.');
                $table->string('lab_no_position', 20)->default('top-right'); // top-right | header-date | bottom-right | bottom-left
                $table->unsignedTinyInteger('lab_no_font_size')->default(18);
                $table->string('lab_no_color', 20)->default('#000000');

                // Multi-format shipping label & logistics hub routing configuration
                $table->boolean('shipping_labels_enabled')->default(true);
                $table->string('default_shipping_format', 20)->default('a6'); // a6 | a5_full | a5_dual | thermal_100mm
                $table->json('shipping_logistics_hubs_json')->nullable();

                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_warranty_settings');
    }
};

<?php

namespace App\Models;

use App\Models\Concerns\ScopesCompanyQueries;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyWarrantySetting extends Model
{
    use ScopesCompanyQueries;

    protected $table = 'company_warranty_settings';

    protected $fillable = [
        'company_id',
        'warranty_enabled',
        'serial_prefix',
        'serial_next_number',
        'serial_padding',
        'default_warranty_months',
        'default_category_policy',
        'auto_create_on_sale',
        'require_end_user_on_warranty_sale',
        'allow_public_verification',
        'custom_spec_schema_json',
        'card_terms_text',
        'lab_no_enabled',
        'lab_no_prefix',
        'lab_no_next',
        'lab_no_padding',
        'lab_no_reset_mode',
        'lab_no_max',
        'lab_no_last_reset_period',
        'lab_no_auto_on_create',
        'lab_no_print_on_create',
        'lab_no_auto_on_print',
        'lab_no_label',
        'lab_no_position',
        'lab_no_font_size',
        'lab_no_color',
        'shipping_labels_enabled',
        'bulk_print_enabled',
        'default_shipping_format',
        'shipping_logistics_hubs_json',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'warranty_enabled' => 'boolean',
        'serial_next_number' => 'integer',
        'serial_padding' => 'integer',
        'default_warranty_months' => 'integer',
        'auto_create_on_sale' => 'boolean',
        'require_end_user_on_warranty_sale' => 'boolean',
        'allow_public_verification' => 'boolean',
        'custom_spec_schema_json' => 'array',
        'lab_no_enabled' => 'boolean',
        'lab_no_next' => 'integer',
        'lab_no_padding' => 'integer',
        'lab_no_max' => 'integer',
        'lab_no_auto_on_create' => 'boolean',
        'lab_no_print_on_create' => 'boolean',
        'lab_no_auto_on_print' => 'boolean',
        'lab_no_font_size' => 'integer',
        'shipping_labels_enabled' => 'boolean',
        'bulk_print_enabled' => 'boolean',
        'shipping_logistics_hubs_json' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}

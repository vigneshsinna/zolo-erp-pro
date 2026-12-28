<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ScopesCompanyQueries;
use Illuminate\Database\Eloquent\Model;

class OpticalIntakeItem extends Model
{
    use ScopesCompanyQueries;

    protected $table = 'optical_intake_items';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $guarded = [];

    protected $casts = [
        'extracted_rows_json' => 'array',
        'sales_order_ids_json' => 'array',
        'confidence' => 'float',
        'reviewed_at' => 'datetime',
    ];

    public function matchedCustomer()
    {
        return $this->belongsTo(Customer::class, 'matched_customer_id');
    }
}

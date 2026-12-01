<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyBranch extends Model
{
    protected $fillable = [
        'company_id', 'code', 'name', 'branch_type',
        'vertical_profile_key', 'vertical_subtype',
        'address', 'phone', 'email', 'is_active',
        'access_mode', 'max_users', 'max_warehouses', 'suspended_at', 'suspension_reason',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'max_users' => 'integer',
        'max_warehouses' => 'integer',
        'suspended_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

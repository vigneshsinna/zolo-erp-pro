<?php

namespace App\Models;

use App\Models\Concerns\ScopesCompanyQueries;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarrantyClaimEvent extends Model
{
    use ScopesCompanyQueries;

    protected $table = 'warranty_claim_events';

    protected $fillable = [
        'company_id',
        'warranty_id',
        'from_status',
        'to_status',
        'remarks',
        'actor_id',
        'event_date',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'warranty_id' => 'integer',
        'actor_id' => 'integer',
        'event_date' => 'date',
    ];

    public function warranty(): BelongsTo
    {
        return $this->belongsTo(Warranty::class, 'warranty_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

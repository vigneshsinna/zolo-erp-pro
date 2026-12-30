<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class IndustryOrder extends Model
{
    use HasUuids;

    protected $table = 'ai_industry_orders';
    protected $guarded = ['id'];
    protected $hidden = ['sender', 'message', 'extraction', 'review', 'missing_masters', 'review_token'];
    protected $casts = [
        'sender' => 'encrypted',
        'message' => 'encrypted:array',
        'extraction' => 'encrypted:array',
        'review' => 'encrypted:array',
        'missing_masters' => 'encrypted:array',
    ];
}

<?php

namespace App\Models\Platform;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaasRegistrationOrder extends Model
{
    protected $table = 'saas_registration_orders';

    protected $fillable = [
        'order_token',
        'legal_name',
        'trade_name',
        'industry',
        'subtype',
        'state_code',
        'gstin',
        'admin_name',
        'admin_email',
        'admin_phone',
        'password_hash',
        'saas_plan_id',
        'billing_cycle',
        'amount',
        'currency_code',
        'payment_gateway',
        'razorpay_order_id',
        'razorpay_payment_id',
        'razorpay_signature',
        'status',
        'failure_reason',
        'company_id',
        'user_id',
        'paid_at',
        'completed_at',
    ];

    protected $hidden = [
        'password_hash',
        'razorpay_signature',
    ];

    protected $casts = [
        'saas_plan_id' => 'integer',
        'amount' => 'decimal:2',
        'company_id' => 'integer',
        'user_id' => 'integer',
        'paid_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SaasPlan::class, 'saas_plan_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

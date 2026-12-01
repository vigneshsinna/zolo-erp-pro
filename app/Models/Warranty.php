<?php

namespace App\Models;

use App\Models\Concerns\ScopesCompanyQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Warranty extends Model
{
    use ScopesCompanyQueries;
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_UNDER_CLAIM = 'under_claim';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_VOID = 'void';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_EXPIRED,
        self::STATUS_UNDER_CLAIM,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_RESOLVED,
        self::STATUS_VOID,
    ];

    public const CLAIM_STATUSES = [
        self::STATUS_UNDER_CLAIM,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_RESOLVED,
    ];

    protected $table = 'warranties';

    protected $fillable = [
        'company_id',
        'branch_id',
        'sale_id',
        'product_sale_id',
        'sale_order_no',
        'lab_no',
        'product_id',
        'category_id',
        'product_name',
        'serial_number',
        'batch_number',
        'manufacturing_date',
        'customer_id',
        'retailer_name',
        'end_user_name',
        'end_user_phone',
        'end_user_email',
        'end_user_address',
        'end_user_photo',
        'specs_json',
        'purchase_date',
        'warranty_months',
        'expiry_date',
        'status',
        'notes',
        'claim_date',
        'claim_notes',
        'created_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'sale_id' => 'integer',
        'product_sale_id' => 'integer',
        'product_id' => 'integer',
        'category_id' => 'integer',
        'customer_id' => 'integer',
        'warranty_months' => 'integer',
        'created_by' => 'integer',
        'specs_json' => 'array',
        'manufacturing_date' => 'date',
        'purchase_date' => 'date',
        'expiry_date' => 'date',
        'claim_date' => 'date',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(CompanyBranch::class, 'branch_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function productSale(): BelongsTo
    {
        return $this->belongsTo(Product_Sale::class, 'product_sale_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function claimEvents(): HasMany
    {
        return $this->hasMany(WarrantyClaimEvent::class, 'warranty_id')->orderByDesc('event_date')->orderByDesc('id');
    }

    public function isValid(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->expiry_date !== null
            && !$this->expiry_date->endOfDay()->isPast();
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->status === self::STATUS_ACTIVE && $this->expiry_date !== null && $this->expiry_date->endOfDay()->isPast());
    }

    public function isUnderClaim(): bool
    {
        return in_array($this->status, self::CLAIM_STATUSES, true);
    }

    public function getEffectiveStatusAttribute(): string
    {
        if ($this->status === self::STATUS_ACTIVE && $this->expiry_date !== null && $this->expiry_date->endOfDay()->isPast()) {
            return self::STATUS_EXPIRED;
        }

        return (string) $this->status;
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->effective_status) {
            self::STATUS_ACTIVE => 'Active',
            self::STATUS_EXPIRED => 'Expired',
            self::STATUS_UNDER_CLAIM => 'Under Claim',
            self::STATUS_APPROVED => 'Claim Approved',
            self::STATUS_REJECTED => 'Claim Rejected',
            self::STATUS_RESOLVED => 'Resolved',
            self::STATUS_VOID => 'Void',
            default => ucfirst(str_replace('_', ' ', (string) $this->status)),
        };
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match ($this->effective_status) {
            self::STATUS_ACTIVE => 'badge badge-success',
            self::STATUS_EXPIRED, self::STATUS_REJECTED => 'badge badge-danger',
            self::STATUS_UNDER_CLAIM => 'badge badge-warning',
            self::STATUS_APPROVED, self::STATUS_RESOLVED => 'badge badge-primary',
            default => 'badge badge-secondary',
        };
    }

    public function getRetailerDisplayNameAttribute(): string
    {
        return $this->retailer_name ?: ($this->customer?->name ?: '—');
    }

    public function scopeExpiringSoon(Builder $query, int $days = 30): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->whereDate('expiry_date', '<=', now()->addDays(max(1, $days))->toDateString());
    }

    public function scopeWithClaims(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_UNDER_CLAIM,
            self::STATUS_APPROVED,
            self::STATUS_REJECTED,
        ]);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);
        if ($term === '') {
            return $query;
        }

        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';

        return $query->where(function (Builder $q) use ($like) {
            $q->where('serial_number', 'like', $like)
                ->orWhere('sale_order_no', 'like', $like)
                ->orWhere('lab_no', 'like', $like)
                ->orWhere('product_name', 'like', $like)
                ->orWhere('retailer_name', 'like', $like)
                ->orWhere('end_user_name', 'like', $like)
                ->orWhere('end_user_phone', 'like', $like)
                ->orWhere('batch_number', 'like', $like);
        });
    }
}

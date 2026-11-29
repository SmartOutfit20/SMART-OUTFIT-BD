<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    protected $fillable = [
        'user_id',
        'shop_name',
        'slug',
        'logo',
        'banner',
        'description',
        'phone',
        'email',
        'address',
        'status',
        'commission_rate',
        'balance',
        'total_earning',
        'total_withdrawn',
        'approved_at',
        'approved_by',
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'balance'         => 'decimal:2',
        'total_earning'   => 'decimal:2',
        'total_withdrawn' => 'decimal:2',
        'approved_at'     => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(VendorOrder::class);
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(VendorWithdrawal::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', self::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function logoUrl(): string
    {
        return $this->logo ? asset('storage/' . ltrim($this->logo, '/')) : '/images/no-image.png';
    }

    public function bannerUrl(): ?string
    {
        return $this->banner ? asset('storage/' . ltrim($this->banner, '/')) : null;
    }

    /** Platform default commission (%) applied to newly approved vendors. */
    public static function defaultCommissionRate(): float
    {
        return (float) setting('vendor_default_commission', 10);
    }
}

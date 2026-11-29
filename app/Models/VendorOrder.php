<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VendorOrder extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SHIPPED = 'shipped';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_CANCELLED = 'cancelled';

    /** Vendor-side fulfilment flow. */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SHIPPED,
        self::STATUS_DELIVERED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'order_id',
        'vendor_id',
        'status',
        'item_count',
        'subtotal',
        'commission_rate',
        'commission',
        'earning',
        'earning_credited',
        'delivered_at',
    ];

    protected $casts = [
        'subtotal'         => 'decimal:2',
        'commission_rate'  => 'decimal:2',
        'commission'       => 'decimal:2',
        'earning'          => 'decimal:2',
        'earning_credited' => 'boolean',
        'delivered_at'     => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /** The order items belonging to this vendor within the parent order. */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'order_id')
            ->where('vendor_id', $this->vendor_id);
    }

    /**
     * Credit the vendor balance from this sub-order. Idempotent per sub-order.
     * Call inside a DB transaction with a locked vendor row.
     */
    public function creditEarning(): void
    {
        if ($this->earning_credited || $this->status !== self::STATUS_DELIVERED) {
            return;
        }

        $vendor = Vendor::where('id', $this->vendor_id)->lockForUpdate()->first();
        if (! $vendor) {
            return;
        }

        $vendor->increment('balance', $this->earning);
        $vendor->increment('total_earning', $this->earning);

        $this->forceFill(['earning_credited' => true])->save();
    }

    public function statusBadge(): string
    {
        return match ($this->status) {
            'pending'    => 'bg-amber-100 text-amber-700',
            'processing' => 'bg-indigo-100 text-indigo-700',
            'shipped'    => 'bg-blue-100 text-blue-700',
            'delivered'  => 'bg-green-100 text-green-700',
            'cancelled'  => 'bg-red-100 text-red-700',
            default      => 'bg-gray-100 text-gray-600',
        };
    }
}

<?php

namespace App\Models;

use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable = [
        'order_number',
        'confirmation_token',
        'user_id',
        'customer_name',
        'customer_phone',
        'customer_email',
        'shipping_address',
        'city',
        'postal_code',
        'shipping_zone',
        'subtotal',
        'discount_amount',
        'shipping_charge',
        'tax',
        'total',
        'coupon_id',
        'coupon_code',
        'payment_method',
        'payment_sender_number',
        'payment_txn_id',
        'payment_status',
        'paid_at',
        'payment_meta',
        'status',
        'internal_note',
        'delivery_note',
        'courier_provider',
        'courier_tracking_code',
        'courier_consignment_id',
        'courier_status',
        'ip_address',
        'user_agent',
        'device_hash',
        'source',
        'fraud_success_rate',
        'fraud_risk_level',
        'fraud_risk_label',
        'fraud_checked_at',
    ];

    /**
     * Generate sequential, clean numeric order number starting from 1 (e.g. 1, 2, 3...).
     */
    public static function generateOrderNumber(): string
    {
        $maxOrderNum = (int) static::query()
            ->selectRaw('MAX(CAST(order_number AS UNSIGNED)) as max_num')
            ->value('max_num');

        $maxId = (int) static::max('id');

        $next = max($maxOrderNum, $maxId, 0) + 1;

        while (static::where('order_number', (string) $next)->exists()) {
            $next++;
        }

        return (string) $next;
    }

    /**
     * Auto-generate order number and confirmation token on creation.
     */
    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->order_number)) {
                $order->order_number = static::generateOrderNumber();
            }
            if (empty($order->confirmation_token)) {
                $order->confirmation_token = bin2hex(random_bytes(24)); // 48 hex chars
            }
        });

        static::updated(function (Order $order) {
            if (! $order->wasChanged('status')) {
                return;
            }

            $order->syncVendorOrders();

            $event = match ((string) $order->status) {
                'delivered' => 'delivered',
                'cancelled' => 'cancelled',
                default     => null,
            };

            if ($event) {
                \defer(fn () => \App\Services\SmsService::sendOrderEvent($order, $event));
            }
        });
    }

    public function getFormattedOrderNumberAttribute(): string
    {
        return str_starts_with((string) $this->order_number, '#') 
            ? (string) $this->order_number 
            : '#' . $this->order_number;
    }

    protected $casts = [
        'subtotal'        => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'shipping_charge' => 'decimal:2',
        'tax'             => 'decimal:2',
        'total'           => 'decimal:2',
        'paid_at'         => 'datetime',
        'payment_meta'    => 'array',
        'fraud_success_rate' => 'float',
        'fraud_checked_at' => 'datetime',
    ];

    public const STATUSES = ['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];
    public const PAYMENT_STATUSES = ['pending', 'verified', 'rejected'];
    public const PAYMENT_METHODS = ['cod', 'bkash', 'nagad', 'rocket', 'bkash_merchant', 'nagad_merchant', 'sslcommerz', 'aamarpay', 'eps'];
    public const GATEWAY_METHODS = ['bkash_merchant', 'nagad_merchant', 'sslcommerz', 'aamarpay', 'eps'];

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function downloads(): HasMany
    {
        return $this->hasMany(OrderDownload::class);
    }

    public function vendorOrders(): HasMany
    {
        return $this->hasMany(VendorOrder::class);
    }

    /**
     * Stamp vendor_id onto order items and create one sub-order per vendor with
     * the commission snapshot. Idempotent: skips already-stamped items and
     * existing sub-orders. Call right after the order's items are created.
     */
    public function splitForVendors(): void
    {
        if (! \App\Support\ThemeManager::featureEnabled(\App\Support\ThemeManager::FEATURE_MULTI_VENDOR)) {
            return;
        }

        $items = $this->items()->with('product:id,vendor_id')->get();

        foreach ($items as $item) {
            $vendorId = $item->vendor_id ?? $item->product?->vendor_id;
            if ($vendorId && ! $item->vendor_id) {
                $item->update(['vendor_id' => $vendorId]);
                $item->vendor_id = $vendorId;
            }
        }

        $existing = $this->vendorOrders()->pluck('vendor_id')->all();

        $items->filter(fn ($item) => $item->vendor_id)
            ->groupBy('vendor_id')
            ->each(function ($group, $vendorId) use ($existing) {
                if (in_array($vendorId, $existing, true)) {
                    return;
                }

                $vendor = Vendor::find($vendorId);
                if (! $vendor) {
                    return;
                }

                $subtotal = round((float) $group->sum('line_total'), 2);
                $rate = (float) $vendor->commission_rate;
                $commission = round($subtotal * $rate / 100, 2);

                $this->vendorOrders()->create([
                    'vendor_id'       => $vendorId,
                    'status'          => VendorOrder::STATUS_PENDING,
                    'item_count'      => (int) $group->sum('quantity'),
                    'subtotal'        => $subtotal,
                    'commission_rate' => $rate,
                    'commission'      => $commission,
                    'earning'         => max(0, $subtotal - $commission),
                ]);
            });
    }

    /**
     * Sync sub-order (vendor_order) states with the parent order:
     * delivered → credit vendor earnings; cancelled → cancel pending sub-orders.
     */
    public function syncVendorOrders(): void
    {
        if ($this->vendorOrders()->doesntExist()) {
            return;
        }

        if ($this->status === 'delivered') {
            foreach ($this->vendorOrders()->where('status', '!=', VendorOrder::STATUS_DELIVERED)->get() as $vendorOrder) {
                if ($vendorOrder->status === VendorOrder::STATUS_CANCELLED) {
                    continue;
                }
                $vendorOrder->forceFill([
                    'status'         => VendorOrder::STATUS_DELIVERED,
                    'delivered_at'   => now(),
                ])->save();
                DB::transaction(fn () => $vendorOrder->creditEarning());
            }

            return;
        }

        if ($this->status === 'cancelled') {
            $this->vendorOrders()
                ->whereIn('status', [VendorOrder::STATUS_PENDING, VendorOrder::STATUS_PROCESSING, VendorOrder::STATUS_SHIPPED])
                ->update(['status' => VendorOrder::STATUS_CANCELLED]);
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function getRouteKeyName(): string
    {
        return 'order_number';
    }

    public function paymentMethodLabel(): string
    {
        return match ($this->payment_method) {
            'cod'    => 'Cash on Delivery',
            'bkash'  => 'bKash',
            'nagad'  => 'Nagad',
            'rocket' => 'Rocket',
            'bkash_merchant' => 'bKash Merchant',
            'nagad_merchant' => 'Nagad Merchant',
            'sslcommerz'     => 'SSLCommerz',
            'aamarpay'       => 'aamarPay',
            'eps'            => 'EPS',
            default  => ucfirst($this->payment_method),
        };
    }

    public function isMobileBanking(): bool
    {
        return in_array($this->payment_method, ['bkash', 'nagad', 'rocket'], true);
    }

    public function isGatewayPayment(): bool
    {
        return in_array($this->payment_method, self::GATEWAY_METHODS, true);
    }

    /** Mark the order paid exactly once and return whether the state changed. */
    public function markPaymentVerified(?string $transactionId = null, array $meta = []): bool
    {
        if ($this->payment_status === 'verified') {
            $this->issueDigitalDownloads();

            return false;
        }

        $this->forceFill([
            'payment_status' => 'verified',
            'paid_at'        => now(),
            'payment_txn_id' => $transactionId ?: $this->payment_txn_id,
            'payment_meta'   => array_merge((array) ($this->payment_meta ?? []), $meta),
            'status'         => $this->status === 'pending' ? 'confirmed' : $this->status,
        ])->save();

        $this->issueDigitalDownloads();

        return true;
    }

    /**
     * Create secure download tokens for digital line items (idempotent).
     *
     * @return list<\App\Models\OrderDownload>
     */
    public function issueDigitalDownloads(): array
    {
        $this->loadMissing(['items.product', 'downloads']);

        $created = [];

        foreach ($this->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->hasDigitalFile()) {
                continue;
            }

            $existing = $this->downloads->firstWhere('order_item_id', $item->id);
            if ($existing) {
                continue;
            }

            $download = OrderDownload::create([
                'order_id' => $this->id,
                'order_item_id' => $item->id,
                'product_id' => $product->id,
                'token' => OrderDownload::makeToken(),
                'file_path' => $product->digital_file_path,
                'file_name' => $product->digital_file_name ?: basename((string) $product->digital_file_path),
                'download_count' => 0,
                'download_limit' => $product->download_limit,
                'expires_at' => now()->addDays(30),
            ]);

            $this->downloads->push($download);
            $created[] = $download;
        }

        return $created;
    }

    /** @return list<array<string, mixed>> */
    public function customerDownloads(): array
    {
        if ($this->payment_status !== 'verified') {
            return [];
        }

        $this->issueDigitalDownloads();
        $this->loadMissing(['downloads.orderItem', 'downloads.product']);

        return $this->downloads
            ->map(fn (OrderDownload $download) => $download->toCustomerArray())
            ->values()
            ->all();
    }

    public function markPaymentRejected(array $meta = []): void
    {
        if ($this->payment_status === 'verified') {
            return;
        }

        $this->forceFill([
            'payment_status' => 'rejected',
            'payment_meta'   => array_merge((array) ($this->payment_meta ?? []), $meta),
        ])->save();
    }

    /** Tailwind badge classes for the fulfilment status. */
    public function statusBadge(): string
    {
        return match ($this->status) {
            'pending'    => 'bg-gray-100 text-gray-600',
            'confirmed'  => 'bg-blue-100 text-blue-700',
            'processing' => 'bg-indigo-100 text-indigo-700',
            'shipped'    => 'bg-blue-100 text-blue-700',
            'delivered'  => 'bg-green-100 text-green-700',
            'cancelled'  => 'bg-red-100 text-red-700',
            default      => 'bg-gray-100 text-gray-600',
        };
    }

    /** Tailwind badge classes for the payment status. */
    public function paymentBadge(): string
    {
        return match ($this->payment_status) {
            'pending'  => 'bg-amber-100 text-amber-700',
            'verified' => 'bg-green-100 text-green-700',
            'rejected' => 'bg-red-100 text-red-700',
            default    => 'bg-gray-100 text-gray-600',
        };
    }

    /** Return reserved stock to products (e.g. when an order is cancelled). */
    public function restoreStock(): void
    {
        $this->loadMissing('items');

        foreach ($this->items as $item) {
            if ($item->product_id) {
                Product::where('id', $item->product_id)->increment('stock_quantity', $item->quantity);
            }
        }
    }

    /** Release a coupon use when an order is cancelled/rejected. */
    public function releaseCoupon(): void
    {
        if ($this->coupon_id) {
            $this->coupon?->decrementUsage();
        }
    }

    public function shouldRestoreStockOnCancel(): bool
    {
        return ! in_array($this->status, ['cancelled'], true);
    }
}

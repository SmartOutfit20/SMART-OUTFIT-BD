<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrderDownload extends Model
{
    protected $fillable = [
        'order_id',
        'order_item_id',
        'product_id',
        'token',
        'file_path',
        'file_name',
        'download_count',
        'download_limit',
        'expires_at',
    ];

    protected $casts = [
        'download_count' => 'integer',
        'download_limit' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public static function makeToken(): string
    {
        return Str::random(48);
    }

    public function isUnlimited(): bool
    {
        return $this->download_limit === null;
    }

    public function remainingDownloads(): ?int
    {
        if ($this->isUnlimited()) {
            return null;
        }

        return max(0, (int) $this->download_limit - (int) $this->download_count);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function canDownload(): bool
    {
        if ($this->isExpired()) {
            return false;
        }

        if ($this->order && $this->order->payment_status !== 'verified') {
            return false;
        }

        if (! $this->isUnlimited() && $this->download_count >= $this->download_limit) {
            return false;
        }

        return $this->file_path !== '' && Storage::disk('local')->exists($this->file_path);
    }

    public function downloadUrl(): string
    {
        return route('downloads.show', $this->token);
    }

    public function toCustomerArray(): array
    {
        return [
            'id' => $this->id,
            'product_name' => $this->orderItem?->product_name ?: ($this->product?->name ?? 'Digital file'),
            'file_name' => $this->file_name ?: basename($this->file_path),
            'url' => $this->downloadUrl(),
            'download_count' => (int) $this->download_count,
            'download_limit' => $this->download_limit,
            'remaining' => $this->remainingDownloads(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'can_download' => $this->canDownload(),
        ];
    }
};

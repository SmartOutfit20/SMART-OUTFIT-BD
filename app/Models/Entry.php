<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Entry extends Model
{
    public const CATEGORIES = ['general', 'sales', 'marketing', 'operations', 'support', 'finance'];

    public const STATUSES = ['pending', 'active', 'completed'];

    protected $fillable = [
        'user_id',
        'client_uuid',
        'title',
        'category',
        'amount',
        'status',
        'notes',
        'entry_date',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'entry_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Shape sent to the front-end. */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'client_uuid' => $this->client_uuid,
            'title' => $this->title,
            'category' => $this->category,
            'amount' => (float) $this->amount,
            'status' => $this->status,
            'notes' => $this->notes,
            'entry_date' => $this->entry_date?->format('Y-m-d'),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

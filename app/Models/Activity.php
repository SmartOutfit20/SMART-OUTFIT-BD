<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Activity extends Model
{
    protected $fillable = ['user_id', 'type', 'description', 'status', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function record(?int $userId, string $type, string $description, string $status = 'success', ?float $amount = null): self
    {
        return static::create([
            'user_id' => $userId,
            'type' => $type,
            'description' => $description,
            'status' => $status,
            'amount' => $amount,
        ]);
    }
}

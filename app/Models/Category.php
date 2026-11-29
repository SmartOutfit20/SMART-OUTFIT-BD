<?php

namespace App\Models;

use App\Support\Concerns\LocalizesContent;
use App\Support\ThemeManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use LocalizesContent;

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function getNameAttribute($value)
    {
        return $this->localizedContentValue($value, $this->attributes['name_en'] ?? null);
    }

    public function getDescriptionAttribute($value)
    {
        return $this->localizedContentValue($value, $this->attributes['description_en'] ?? null);
    }

    public function getMetaTitleAttribute($value)
    {
        return $this->localizedContentValue($value, $this->attributes['meta_title_en'] ?? null);
    }

    public function getMetaDescriptionAttribute($value)
    {
        return $this->localizedContentValue($value, $this->attributes['meta_description_en'] ?? null);
    }

    public function getMetaKeywordsAttribute($value)
    {
        return $this->localizedContentValue($value, $this->attributes['meta_keywords_en'] ?? null);
    }

    public function scopeForTheme(Builder $query, ?string $theme = null): Builder
    {
        return $query->where('theme', $theme ?? ThemeManager::activeKey());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('position');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function imageUrl(): string
    {
        return image_url($this->image, $this->slug);
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}

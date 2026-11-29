<?php

namespace App\Models;

use App\Support\ThemeManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    public const PLACEMENTS = [
        'hero'              => 'Hero Main Slider (1200x500px)',
        'hero_side'         => 'Hero Side Banner (480x250px)',
        'category_promo'    => 'Category Promo Banner (300x300px)',
        'middle'            => 'Below Flash Sale Banner (1200x300px)',
        'homepage_ad'       => 'Homepage Promo Ad (1200x300px)',
        'homepage_ad2'      => 'Second Homepage Promo Ad (1200x300px)',
        'hit_deal'          => 'Hit Deals Banner (1200x300px)',
    ];

    public const SIZE_GUIDES = [
        'hero' => [
            'name'        => 'Hero Main Slider',
            'recommended' => '1200 × 500 px',
            'aspect'      => '2.4 : 1 (Wide)',
            'mobile'      => '800 × 450 px (16:9)',
            'description' => 'Shown as the main slider on the homepage. Multiple banners slide automatically.',
            'tip'         => 'Keep the text and main product centred so everything stays visible on small screens and mobile.',
            'badge'       => '1200x500',
        ],
        'hero_side' => [
            'name'        => 'Hero Side Banner',
            'recommended' => '480 × 500 px',
            'aspect'      => '1 : 1 or 4 : 5',
            'mobile'      => '600 × 300 px',
            'description' => 'Appears to the right of the slider on desktop and below it on mobile as an attractive offer card.',
            'tip'         => 'Best for special offers or hot deals.',
            'badge'       => '480x500',
        ],
        'middle' => [
            'name'        => 'Below Flash Sale Banner',
            'recommended' => '1200 × 300 px',
            'aspect'      => '4 : 1 (Ultra Wide)',
            'mobile'      => '800 × 250 px',
            'description' => 'A full-width banner shown right below the flash sale row.',
            'tip'         => 'Ideal for free delivery, mega discounts or festival offers.',
            'badge'       => '1200x300',
        ],
        'category_promo' => [
            'name'        => 'Category Promo Banner',
            'recommended' => '300 × 300 px',
            'aspect'      => '1 : 1 (Square)',
            'mobile'      => '300 × 300 px',
            'description' => 'Four square promo cards shown under the top categories.',
            'tip'         => 'Use one image per category highlight. Upload up to four.',
            'badge'       => '300x300',
        ],
        'homepage_ad' => [
            'name'        => 'Homepage Promo Ad',
            'recommended' => '1200 × 300 px',
            'aspect'      => '4 : 1 (Ultra Wide)',
            'mobile'      => '800 × 250 px',
            'description' => 'Full-width promo banner shown after the hot deals row.',
            'tip'         => 'Best for campaign or seasonal offers.',
            'badge'       => '1200x300',
        ],
        'homepage_ad2' => [
            'name'        => 'Second Homepage Promo Ad',
            'recommended' => '1200 × 300 px',
            'aspect'      => '4 : 1 (Ultra Wide)',
            'mobile'      => '800 × 250 px',
            'description' => 'Full-width promo banner shown between category rows and all products.',
            'tip'         => 'Keep it visually different from the first promo ad.',
            'badge'       => '1200x300',
        ],
        'hit_deal' => [
            'name'        => 'Hit Deals Banner',
            'recommended' => '1200 × 300 px',
            'aspect'      => '4 : 1 (Ultra Wide)',
            'mobile'      => '800 × 250 px',
            'description' => 'Full-width banner shown below the all products row.',
            'tip'         => 'Use for clearance or limited-time deals.',
            'badge'       => '1200x300',
        ],
    ];

    public const STYLES = [
        'brand'  => 'Blue (brand)',
        'amber'  => 'Amber / gold',
        'rose'   => 'Rose / pink',
        'accent' => 'Accent gradient',
    ];

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForTheme(Builder $query, ?string $theme = null): Builder
    {
        return $query->where('theme', $theme ?? ThemeManager::activeKey());
    }

    public function scopePlacement(Builder $query, string $placement): Builder
    {
        return $query->where('placement', $placement);
    }

    public function placementLabel(): string
    {
        return explode(' — ', self::PLACEMENTS[$this->placement] ?? $this->placement)[0];
    }

    public function styleLabel(): string
    {
        return self::STYLES[$this->style] ?? $this->style;
    }

    public function linkHref(): string
    {
        if (! $this->link_url) {
            return route('shop');
        }

        return str_starts_with($this->link_url, 'http') ? $this->link_url : url($this->link_url);
    }

    public function imageUrl(): string
    {
        return image_url($this->image, $this->title ?? 'banner');
    }
}

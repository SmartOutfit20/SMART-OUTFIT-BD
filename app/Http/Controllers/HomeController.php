<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Feature;
use App\Models\Product;
use App\Models\Vendor;
use App\Support\ThemeManager;

class HomeController extends Controller
{
    public function index()
    {
        $withImages = fn ($q) => $q->published()->with('images', 'category')->withExists('variants');

        $banners = fn (string $placement, ?int $limit = null) => Banner::active()
            ->forTheme()
            ->placement($placement)
            ->orderBy('position')
            ->orderBy('id')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get();

        $categories = Category::whereNull('parent_id')
            ->forTheme()
            ->where('is_active', true)
            ->whereHas('products', fn ($q) => $q->published())
            ->withCount(['products as products_count' => fn ($q) => $q->published()])
            ->with(['products' => function ($q) use ($withImages) {
                $withImages($q);
                $q->take(10);
            }])
            ->orderBy('position')
            ->get();

        $menuCategories = Category::whereNull('parent_id')
            ->forTheme()
            ->where('is_active', true)
            ->withCount(['products as products_count' => fn ($q) => $q->published()])
            ->orderBy('position')
            ->orderBy('id')
            ->when(ThemeManager::activeKey() === 'theme5', fn ($q) => $q->limit(12))
            ->get();

        $allProductsTotal = Product::published()->forTheme()->count();

        $brandsEnabled = ThemeManager::featureEnabled(ThemeManager::FEATURE_BRANDS);
        $vendorsEnabled = ThemeManager::featureEnabled(ThemeManager::FEATURE_MULTI_VENDOR);

        $featuredVendors = $vendorsEnabled
            ? Vendor::query()
                ->active()
                ->withCount('products')
                ->orderByDesc('products_count')
                ->orderBy('id')
                ->limit(8)
                ->get(['id', 'shop_name', 'slug', 'logo', 'banner', 'description'])
            : collect();

        $flashProducts = Product::query()->forTheme()->tap($withImages)->where('is_flash_sale', true)->orderBy('flash_sale_position')->orderBy('id')->take(10)->get();
        $allProducts = Product::query()->forTheme()->tap($withImages)->latest('id')->take(15)->get();

        // Theme 6 (Shopzy) pads each home grid to ≥5 items with latest products — same as source HomeController.
        $sectionProducts = function (string $flagColumn) use ($withImages) {
            $flagged = Product::query()->forTheme()->tap($withImages)->where($flagColumn, true)->latest('id')->take(10)->get();
            if ($flagged->count() < 5) {
                $more = Product::query()
                    ->forTheme()
                    ->tap($withImages)
                    ->whereNotIn('id', $flagged->pluck('id'))
                    ->latest('id')
                    ->take(5 - $flagged->count())
                    ->get();
                $flagged = $flagged->concat($more);
            }

            return $flagged;
        };

        $trending = $sectionProducts('is_featured');
        $bestSellers = $sectionProducts('is_best_seller');
        $newArrivals = $sectionProducts('is_new_arrival');

        $payload = [
            'heroBanners'         => $banners('hero'),
            'heroSideBanners'     => $banners('hero_side', 2),
            'heroSideBanner'      => $banners('hero_side', 1)->first(),
            'categoryPromoBanners'=> $banners('category_promo', 4),
            'sliderBottomBanners' => $banners('middle', 3),
            'middleBanners'       => $banners('middle', 6),
            'homepageAds'         => $banners('homepage_ad', 1),
            'homepageAds2'        => $banners('homepage_ad2', 1),
            'hitDealBanners'      => $banners('hit_deal', 1),
            'flashProducts'       => $flashProducts,
            'hotDealProducts'     => $bestSellers,
            'trending'            => $trending,
            'bestSellers'         => $bestSellers,
            'newArrivals'         => $newArrivals,
            'featuredCategories'  => $menuCategories,
            'features'            => Feature::query()->where('is_active', true)->orderBy('position')->orderBy('id')->get(),
            'coupons'             => collect(),
            'reviewScreenshots'   => [],
            'reviewScreenshotsConfig' => [
                'enabled' => setting('review_screenshots_enabled', '0') === '1',
                'title' => setting('review_screenshots_title', 'Customer Reviews'),
                'subtitle' => setting('review_screenshots_subtitle', ''),
                'autoplay' => true,
                'speed' => 'normal',
            ],
            'homeCategories'      => $categories,
            'menuCategories'      => $menuCategories,
            'allProducts'         => $allProducts,
            'allProductsTotal'    => $allProductsTotal,
            'brands'              => $brandsEnabled
                ? Brand::active()->orderBy('position')->orderBy('id')->limit(20)->get()
                : collect(),
            'featuredVendors'     => $featuredVendors,
            'storefrontFeatures'  => ThemeManager::featuresFor(),
            'flashSaleEndsAt'     => setting('flash_sale_ends_at'),
            // Admin Settings uses deal_ends_at; keep hot_deal_ends_at as optional override.
            'hotDealEndsAt'       => setting('hot_deal_ends_at') ?: setting('deal_ends_at'),
            'homeTitles'          => [
                'categories' => setting('home_categories_title', 'Shop by category'),
                'flash'      => setting('home_flash_title', 'Flash Sale'),
                'hot'        => setting('home_hot_deal_title', 'Deal of the day'),
                'featured'   => setting('home_featured_title', 'Recommended for you'),
                'brands'     => setting('home_brands_title', 'Brand avenue'),
                'vendors'    => setting('home_vendors_title', 'Vendor avenue'),
                'today'      => setting('home_today_view_title', "Today's view"),
            ],
        ];

        return Inertia::render('Storefront/Home', $payload);
    }
}

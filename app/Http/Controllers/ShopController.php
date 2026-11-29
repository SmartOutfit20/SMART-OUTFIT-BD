<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use App\Models\Category;
use App\Models\Product;
use App\Support\ThemeManager;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function index(
        Request $request, 
        ?Category $category = null, 
        ?string $pageTitle = null, 
        ?string $pageSubtitle = null, 
        ?string $pageType = null, 
        ?string $customAction = null
    ) {
        $query = Product::published()->forTheme()->with('images', 'category')->withExists('variants');

        if ($category) {
            abort_if($category->theme !== ThemeManager::activeKey(), 404);
            $query->where('category_id', $category->id);
        }

        if ($term = trim((string) $request->input('q'))) {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('name_en', 'like', "%{$term}%")
                    ->orWhere('brand', 'like', "%{$term}%")
                    ->orWhere('short_description', 'like', "%{$term}%")
                    ->orWhere('short_description_en', 'like', "%{$term}%");
            });
        }

        if ($request->filled('min_price')) {
            $query->whereRaw('COALESCE(sale_price, regular_price) >= ?', [(float) $request->input('min_price')]);
        }
        if ($request->filled('max_price')) {
            $query->whereRaw('COALESCE(sale_price, regular_price) <= ?', [(float) $request->input('max_price')]);
        }

        // Flash Sale page: only flash products, ordered by admin flash-sale order
        $isFlashPage = $request->boolean('flash');
        if ($isFlashPage) {
            $query->where('is_flash_sale', true);
        } elseif ($request->boolean('on_sale')) {
            $query->where(function ($q) {
                $q->where('is_flash_sale', true)
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('sale_price')
                            ->whereColumn('sale_price', '<', 'regular_price');
                    });
            });
        }
        if ($request->boolean('in_stock')) {
            $query->where('stock_quantity', '>', 0);
        }
        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }
        if ($request->boolean('new')) {
            $query->where('is_new_arrival', true);
        }
        if ($request->boolean('best')) {
            $query->where('is_best_seller', true);
        }

        if ($brand = trim((string) $request->input('brand'))) {
            if (ThemeManager::featureEnabled(ThemeManager::FEATURE_BRANDS)) {
                $query->where('brand', $brand);
            }
        }

        if ($request->filled('min_rating')) {
            // Round average so 4.5–5.0 counts as 5★ (& Up), 3.5–4.4 as 4★, etc.
            $minStars = max(1, min(5, (int) $request->input('min_rating')));
            $query->whereRaw('ROUND(rating) >= ?', [$minStars]);
        }

        $sort = $request->input('sort');
        if ($isFlashPage && blank($sort)) {
            $query->orderBy('flash_sale_position')->orderBy('id');
        } else {
            match ($sort) {
                'oldest'     => $query->oldest(),
                'price_low'  => $query->orderByRaw('COALESCE(sale_price, regular_price) asc'),
                'price_high' => $query->orderByRaw('COALESCE(sale_price, regular_price) desc'),
                'rating'     => $query->orderByDesc('rating'),
                'name'       => $query->orderBy('name'),
                'name_desc'  => $query->orderByDesc('name'),
                'newest'     => $query->latest(),
                default      => $query->latest(),
            };
        }

        $perPage = (int) $request->input('per_page', 15);
        $perPage = max(4, min(100, $perPage ?: 15));

        $products = $query->paginate($perPage)->withQueryString();

        $priceCeiling = (int) Product::published()->forTheme()
            ->selectRaw('MAX(COALESCE(sale_price, regular_price)) as max_price')
            ->value('max_price');
        $priceCeiling = max(5000, (int) (ceil(max($priceCeiling, 5000) / 50) * 50));

        $categories = Category::whereNull('parent_id')
            ->forTheme()
            ->where('is_active', true)
            ->orderBy('position')
            ->get();

        $subcategories = $category
            ? Category::where('parent_id', $category->id)
                ->forTheme()
                ->where('is_active', true)
                ->orderBy('position')
                ->get()
            : collect();

        $brands = ThemeManager::featureEnabled(ThemeManager::FEATURE_BRANDS)
            ? Product::published()->forTheme()
                ->whereNotNull('brand')
                ->where('brand', '!=', '')
                ->distinct()
                ->orderBy('brand')
                ->pluck('brand')
            : collect();

        return Inertia::render('Storefront/Shop', [
            'products'         => $products,
            'activeCategory'   => $category,
            'categories'       => $categories,
            'subcategories'    => $subcategories,
            'allProductsCount' => Product::published()->forTheme()->count(),
            'sort'             => $request->input('sort'),
            'q'                => $term,
            'priceFloor'       => 0,
            'priceCeiling'     => $priceCeiling,
            'selectedMin'      => $request->input('min_price'),
            'selectedMax'      => $request->input('max_price'),
            'pageTitle'        => $pageTitle,
            'pageSubtitle'     => $pageSubtitle,
            'pageType'         => $pageType,
            'formAction'       => $customAction,
            'perPage'          => $perPage,
            'brands'           => $brands,
            'selectedBrand'    => $request->input('brand'),
        ]);
    }

    public function bestSelling(Request $request)
    {
        $request->merge(['best' => 1]);
        return $this->index(
            $request, 
            null, 
            'Best Selling Products', 
            'Explore our most popular and customer favorite items',
            'best_selling',
            '/best-selling'
        );
    }

    public function newArrivals(Request $request)
    {
        $request->merge(['new' => 1]);
        return $this->index(
            $request, 
            null, 
            'New Arrivals', 
            'Check out our freshest arrivals and new additions',
            'new_arrivals',
            '/new-arrivals'
        );
    }

    public function offers(Request $request)
    {
        $request->merge(['on_sale' => 1]);
        return $this->index(
            $request,
            null,
            'Offers & Deals',
            'Grab the best discounts before they are gone',
            'offers',
            '/offers'
        );
    }

    public function brands()
    {
        abort_unless(ThemeManager::featureEnabled(ThemeManager::FEATURE_BRANDS), 404);

        $brands = Product::published()->forTheme()
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->select('brand', \DB::raw('count(*) as count'))
            ->groupBy('brand')
            ->orderBy('brand')
            ->get();

        return Inertia::render('Storefront/Brands', [
            'brands' => $brands,
            'storefrontFeatures' => ThemeManager::featuresFor(),
        ]);
    }
}

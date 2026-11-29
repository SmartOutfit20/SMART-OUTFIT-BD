<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use App\Models\Product;
use App\Models\ProductReview;
use App\Support\ThemeManager;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function show(Request $request, Product $product)
    {
        abort_unless($product->is_published, 404);
        // Products belong to a theme's own catalog.
        abort_if($product->theme !== ThemeManager::activeKey(), 404);
        // Suspended/pending vendors' products are not publicly viewable.
        abort_if($product->vendor_id && ! $product->vendor?->isActive(), 404);

        // Always expose the canonical slug URL — never leave visitors on /product/{id}.
        $segment = (string) ($request->route()->originalParameter('product') ?? '');
        if ($product->slug && ctype_digit($segment) && $segment !== $product->slug) {
            return redirect()->route('product.show', $product->slug, 301);
        }

        $product->load('images', 'variants', 'category', 'vendor:id,shop_name,slug,logo,status');

        $related = Product::published()->forTheme()
            ->with('images')
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->take(5)
            ->get();

        $sizes   = $product->variants->where('type', 'Size')->values();
        $colors  = $product->variants->where('type', 'Color')->values();
        $weights = $product->variants->where('type', 'Weight')->values();
        $variantGroups = $product->variants->groupBy('type')->map(fn($items, $type) => [
            'name'    => $type,
            'options' => $items->values(),
        ])->values();

        $reviews = $product->approvedReviews()
            ->with('user')
            ->paginate(8, ['*'], 'reviews_page')
            ->withQueryString();

        $canReview = true;
        if ($user = auth()->user()) {
            $canReview = ! ProductReview::query()
                ->where('product_id', $product->id)
                ->where('user_id', $user->id)
                ->whereIn('status', [ProductReview::STATUS_PENDING, ProductReview::STATUS_APPROVED])
                ->exists();
        }

        $seller = null;
        if ($product->vendor && $product->vendor->isActive()) {
            $seller = [
                'shop_name' => $product->vendor->shop_name,
                'slug'      => $product->vendor->slug,
                'logo'      => $product->vendor->logoUrl(),
            ];
        }

        return Inertia::render('Storefront/Product', [
            ...compact(
                'product',
                'related',
                'sizes',
                'colors',
                'weights',
                'variantGroups',
                'reviews',
                'canReview'
            ),
            'seller' => $seller,
        ]);
    }
}

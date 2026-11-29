<?php

namespace App\Http\Controllers;

use App\Models\Vendor;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Public vendor storefront page (/shop/{slug}). */
class VendorShopController extends Controller
{
    public function show(Vendor $vendor, Request $request)
    {
        abort_unless(ThemeManager::featureEnabled(ThemeManager::FEATURE_MULTI_VENDOR), 404);
        abort_unless($vendor->isActive(), 404);

        $products = $vendor->products()
            ->published()
            ->forTheme()
            ->with('images', 'variants:id,product_id')
            ->latest()
            ->paginate(24)
            ->withQueryString()
            ->through(fn ($p) => [
                'id'               => $p->id,
                'name'             => $p->name,
                'slug'             => $p->slug,
                'price'            => (float) $p->price,
                'regular_price'    => (float) $p->regular_price,
                'sale_price'       => $p->sale_price !== null ? (float) $p->sale_price : null,
                'on_sale'          => $p->on_sale,
                'discount_percent' => $p->discount_percent,
                'rating'           => (float) $p->rating,
                'reviews_count'    => $p->reviews_count,
                'stock_quantity'   => $p->stock_quantity,
                'image'            => $p->imageUrl(),
                'variants_exists'  => $p->variants->isNotEmpty(),
            ]);

        return Inertia::render('Vendor/Shop', [
            'shop' => [
                'shop_name'   => $vendor->shop_name,
                'slug'        => $vendor->slug,
                'logo'        => $vendor->logoUrl(),
                'banner'      => $vendor->bannerUrl(),
                'description' => $vendor->description,
                'phone'       => $vendor->phone,
                'address'     => $vendor->address,
                'joined_at'   => $vendor->created_at->toIso8601String(),
            ],
            'products' => $products,
        ]);
    }
}

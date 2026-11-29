<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Vendor-facing product CRUD. Vendors own only their own products and get a
 * simplified form (no variants / marketing flags — those stay admin-only).
 */
class ProductController extends Controller
{
    public function index(Request $request)
    {
        $vendor = Auth::user()->vendor;

        $query = Product::with('category:id,name', 'images')
            ->where('vendor_id', $vendor->id)
            ->latest();

        $term = trim((string) $request->input('q'));
        if ($term !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%"));
        }
        if ($request->filled('status')) {
            $query->where('is_published', $request->input('status') === 'active');
        }

        return Inertia::render('Vendor/Products/Index', [
            'products' => $query->paginate(15)->withQueryString()->through(fn (Product $p) => [
                'id'             => $p->id,
                'name'           => $p->name,
                'sku'            => $p->sku,
                'is_published'   => $p->is_published,
                'regular_price'  => (float) $p->regular_price,
                'sale_price'     => $p->sale_price !== null ? (float) $p->sale_price : null,
                'stock_quantity' => $p->stock_quantity,
                'category'       => $p->category ? ['name' => $p->category->name] : null,
                'primary_image'  => $p->images->firstWhere('is_primary', true)?->path ?? $p->images->first()?->path,
            ]),
            'q'      => $term,
            'status' => $request->input('status'),
        ]);
    }

    public function create()
    {
        return Inertia::render('Vendor/Products/Form', [
            'product'    => [
                'is_published' => true,
                'regular_price' => 0,
                'stock_quantity' => 0,
                'theme' => ThemeManager::DEFAULT_THEME,
                'images' => [],
                'specifications' => [],
            ],
            'categories' => $this->categoryOptions(),
            'themes'     => ThemeManager::options(),
        ]);
    }

    public function store(Request $request)
    {
        $vendor = Auth::user()->vendor;
        $data = $this->validateData($request);

        $product = Product::create([
            ...$data,
            'slug'           => $this->uniqueSlug($data['name']),
            'vendor_id'      => $vendor->id,
            'is_published'   => $request->boolean('is_published', true),
            'is_featured'    => false,
            'is_new_arrival' => false,
            'is_best_seller' => false,
            'is_flash_sale'  => false,
        ]);

        $this->storeImages($product, $request);

        return redirect()->route('vendor.products.edit', $product)->with('status', 'পণ্য যোগ হয়েছে।');
    }

    public function edit(Product $product)
    {
        abort_unless($product->vendor_id === Auth::user()->vendor->id, 404);

        $product->load('images');

        return Inertia::render('Vendor/Products/Form', [
            'product' => [
                'id'                  => $product->id,
                'name'                => $product->getRawOriginal('name'),
                'name_en'             => $product->name_en,
                'category_id'         => $product->category_id,
                'sku'                 => $product->sku,
                'short_description'   => $product->getRawOriginal('short_description'),
                'short_description_en'=> $product->short_description_en,
                'description'         => $product->getRawOriginal('description'),
                'description_en'      => $product->description_en,
                'regular_price'       => (float) $product->regular_price,
                'sale_price'          => $product->sale_price !== null ? (float) $product->sale_price : null,
                'stock_quantity'      => $product->stock_quantity,
                'unit'                => $product->unit,
                'is_published'        => $product->is_published,
                'is_free_shipping'    => $product->is_free_shipping,
                'theme'               => $product->theme,
                'images'              => $product->images->map(fn ($img) => [
                    'id' => $img->id, 'path' => $img->path, 'is_primary' => $img->is_primary,
                ])->values(),
                'specifications'      => $product->specifications ?? [],
            ],
            'categories' => $this->categoryOptions(),
            'themes'     => ThemeManager::options(),
        ]);
    }

    public function update(Request $request, Product $product)
    {
        abort_unless($product->vendor_id === Auth::user()->vendor->id, 404);

        $data = $this->validateData($request);

        $product->update([
            ...$data,
            'slug'             => $this->uniqueSlug($data['name'], $product->id),
            'is_published'     => $request->boolean('is_published'),
            'is_free_shipping' => $request->boolean('is_free_shipping'),
        ]);

        $this->storeImages($product, $request);

        return back()->with('status', 'পণ্য আপডেট হয়েছে।');
    }

    public function toggle(Product $product)
    {
        abort_unless($product->vendor_id === Auth::user()->vendor->id, 404);

        $product->update(['is_published' => ! $product->is_published]);

        return back()->with('status', $product->is_published ? 'পণ্য প্রকাশিত হয়েছে।' : 'পণ্য লুকানো হয়েছে।');
    }

    public function destroy(Product $product)
    {
        abort_unless($product->vendor_id === Auth::user()->vendor->id, 404);

        $paths = $product->images->pluck('path')->filter()->all();
        $product->delete();

        $library = app(MediaLibrary::class);
        foreach ($paths as $path) {
            $library->prune($path);
        }

        return redirect()->route('vendor.products.index')->with('status', 'পণ্য মুছে ফেলা হয়েছে।');
    }

    public function destroyImage(Product $product, ProductImage $image)
    {
        abort_unless($product->vendor_id === Auth::user()->vendor->id, 404);
        abort_unless($image->product_id === $product->id, 404);

        $wasPrimary = $image->is_primary;
        $path = $image->path;
        $image->delete();

        if ($wasPrimary) {
            $product->images()->orderBy('position')->first()?->update(['is_primary' => true]);
        }

        app(MediaLibrary::class)->prune($path);

        return redirect()
            ->route('vendor.products.edit', ['product' => $product->id])
            ->setStatusCode(303)
            ->with('status', 'ছবি মুছে ফেলা হয়েছে।');
    }

    /* ------------------------------------------------------------------ */

    private function categoryOptions()
    {
        // Leaf-most selection is enough for vendors: any active category.
        return Category::where('is_active', true)->orderBy('name')->get(['id', 'name', 'parent_id', 'theme']);
    }

    private function validateData(Request $request): array
    {
        $data = $request->validate([
            'theme'                => ['required', 'string', Rule::in(array_keys(ThemeManager::all()))],
            'category_id'          => [
                'required',
                Rule::exists('categories', 'id')->where(fn ($q) => $q->where('theme', $request->input('theme'))),
            ],
            'name'                 => ['required', 'string', 'max:180'],
            'name_en'              => ['nullable', 'string', 'max:180'],
            'sku'                  => ['nullable', 'string', 'max:60'],
            'short_description'    => ['nullable', 'string'],
            'short_description_en' => ['nullable', 'string'],
            'description'          => ['nullable', 'string'],
            'description_en'       => ['nullable', 'string'],
            'regular_price'        => ['required', 'numeric', 'min:0'],
            'sale_price'           => ['nullable', 'numeric', 'min:0'],
            'stock_quantity'       => ['required', 'integer', 'min:0'],
            'unit'                 => ['nullable', 'string', 'max:40'],
            'spec_labels'          => ['nullable', 'array'],
            'spec_labels.*'        => ['nullable', 'string', 'max:120'],
            'spec_values'          => ['nullable', 'array'],
            'spec_values.*'      => ['nullable', 'string', 'max:255'],
        ]);

        $specs = [];
        foreach ((array) ($data['spec_labels'] ?? []) as $i => $label) {
            $label = trim((string) $label);
            $value = trim((string) ($data['spec_values'][$i] ?? ''));
            if ($label !== '' || $value !== '') {
                $specs[] = ['label' => $label, 'value' => $value];
            }
        }
        $data['specifications'] = $specs;

        unset($data['spec_labels'], $data['spec_values']);

        $data['sale_price'] = isset($data['sale_price']) && trim((string) $data['sale_price']) !== ''
            ? (float) $data['sale_price']
            : null;

        foreach (['name_en', 'sku', 'unit', 'short_description', 'short_description_en', 'description', 'description_en'] as $field) {
            if (isset($data[$field])) {
                $trimmed = trim((string) $data[$field]);
                $data[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        return $data;
    }

    private function uniqueSlug(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: Str::random(8);
        $base = Str::limit($base, 150, '');
        $slug = $base;
        $i = 2;

        while (Product::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    private function storeImages(Product $product, Request $request): void
    {
        $paths = PublicUploader::storeManyFromRequest($request, 'images', 'products');

        foreach ((array) $request->input('media_images', []) as $candidate) {
            if ($path = app(MediaLibrary::class)->resolve($candidate)) {
                $paths[] = $path;
            }
        }

        $attached = $product->images()->pluck('path')->all();
        $paths = array_values(array_diff(array_unique($paths), $attached));
        if ($paths === []) {
            return;
        }

        $hasPrimary = $product->images()->where('is_primary', true)->exists();
        $position = (int) $product->images()->max('position');

        foreach ($paths as $path) {
            ProductImage::create([
                'product_id' => $product->id,
                'path'       => $path,
                'alt'        => $product->name,
                'is_primary' => ! $hasPrimary,
                'position'   => ++$position,
            ]);
            $hasPrimary = true;
        }
    }
}

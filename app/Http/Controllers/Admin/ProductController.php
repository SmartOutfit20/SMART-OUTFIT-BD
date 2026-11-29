<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Vendor;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::with('category', 'images', 'variants', 'vendor:id,shop_name,slug')->latest();
        $term = trim((string) $request->input('q'));

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%");
            });
        }
        $theme = ThemeManager::filterKey($request->input('theme'));
        if ($theme) {
            $query->forTheme($theme);
        }

        $categoryId = $request->input('category');
        if ($categoryId) {
            $categoryMatches = Category::query()->whereKey($categoryId)
                ->when($theme, fn ($q) => $q->where('theme', $theme))
                ->exists();
            if ($categoryMatches) {
                $query->where('category_id', $categoryId);
            } else {
                $categoryId = null;
            }
        }
        if ($request->filled('status')) {
            $query->where('is_published', $request->input('status') === 'active');
        }
        if ($request->filled('vendor')) {
            if ($request->input('vendor') === 'admin') {
                $query->whereNull('vendor_id');
            } else {
                $query->where('vendor_id', $request->input('vendor'));
            }
        }

        return Inertia::render('Admin/Products/Index', [
            'products'   => $query->paginate(15)->withQueryString()->through(fn($p) => [
                'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'is_published' => $p->is_published,
                'theme' => $p->theme,
                'regular_price' => $p->regular_price, 'sale_price' => $p->sale_price,
                'stock_quantity' => $p->stock_quantity,
                'has_variants' => $p->variants->isNotEmpty(),
                'category' => $p->category ? ['name' => $p->category->name] : null,
                'vendor' => $p->vendor ? ['shop_name' => $p->vendor->shop_name, 'slug' => $p->vendor->slug] : null,
                'primary_image' => $p->images->where('is_primary', true)->first()?->path,
            ]),
            'categories' => Category::query()
                ->when($theme, fn ($q) => $q->forTheme($theme))
                ->orderBy('name')->get(['id', 'name', 'theme']),
            'vendors'    => Vendor::orderBy('shop_name')->get(['id', 'shop_name']),
            'themes'     => ThemeManager::options(),
            'q'          => $term,
            'category'   => $categoryId,
            'status'     => $request->input('status'),
            'vendor'     => $request->input('vendor'),
            'theme'      => $theme ?? 'all',
            'activeTheme'=> ThemeManager::activeKey(),
        ]);
    }

    public function create()
    {
        return Inertia::render('Admin/Products/Form', [
            'product'    => [
                'is_published' => true,
                'regular_price' => 0,
                'stock_quantity' => 0,
                'specifications' => [],
                'variants' => [],
                'images' => [],
                'brand_id' => null,
                'theme' => ThemeManager::DEFAULT_THEME,
                'is_digital' => false,
                'download_limit' => 3,
                'has_digital_file' => false,
            ],
            'categories' => Category::orderBy('name')->get(['id', 'name', 'theme']),
            'brands'     => Brand::active()->orderBy('name')->get(['id', 'name', 'slug', 'logo_path']),
            'themes'     => ThemeManager::options(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $data = $this->sanitizeProductData($data, $request);
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? '') ?: $data['name']);
        $this->applyFlags($request, $data, null);
        $data['specifications'] = $this->normalizeSpecifications($request);

        if ($brandImage = PublicUploader::storeFromRequest($request, 'brand_image', 'products/brands')) {
            $data['brand_image'] = $brandImage;
        }

        $this->applyDigitalFile($request, $data, null);

        $product = Product::create($data);
        $this->syncVariants($product, $request);
        $this->storeImages($product, $request);

        return redirect()->route('admin.products.edit', $product)->with('status', 'Product created.');
    }

    public function edit(Product $product)
    {
        $product->load('images', 'variants');

        // Group variants
        $variants = $product->variants->map(fn($v) => [
            'id'            => $v->id,
            'type'          => $v->type,
            'value'         => $v->value,
            'color_code'    => $v->color_code,
            'price_delta'   => $v->price_delta,
            'regular_price' => $v->regular_price,
            'sale_price'    => $v->sale_price,
            'stock'         => $v->stock,
            'image_path'    => $v->image_path,
        ])->values();

        // Custom variant groups (any type other than Size, Color, Weight)
        $customGroups = $product->variants
            ->whereNotIn('type', ['Size', 'Color', 'Weight'])
            ->groupBy('type')
            ->map(fn($items, $type) => [
                'name'    => $type,
                'options' => $items->map(fn($v) => [
                    'id'            => $v->id,
                    'value'         => $v->value,
                    'price_delta'   => $v->price_delta,
                    'regular_price' => $v->regular_price,
                    'sale_price'    => $v->sale_price,
                    'stock'         => $v->stock,
                    'image_path'    => $v->image_path,
                ])->values(),
            ])
            ->values();

        return Inertia::render('Admin/Products/Form', [
            'product'    => array_merge($product->toArray(), [
                'name' => $product->getRawOriginal('name'),
                'short_description' => $product->getRawOriginal('short_description'),
                'description' => $product->getRawOriginal('description'),
                'meta_title' => $product->getRawOriginal('meta_title'),
                'meta_description' => $product->getRawOriginal('meta_description'),
                'meta_keywords' => $product->getRawOriginal('meta_keywords'),
                'images' => $product->images->map(fn($img) => ['id' => $img->id, 'path' => $img->path, 'alt' => $img->alt, 'is_primary' => $img->is_primary])->values(),
                'variants' => $variants,
                'custom_variant_groups' => $customGroups,
                'specifications' => $product->specifications ?? [],
                'brand_id' => $product->brand_id,
                'is_digital' => (bool) $product->is_digital,
                'digital_file_name' => $product->digital_file_name,
                'has_digital_file' => $product->hasDigitalFile(),
                'download_limit' => $product->download_limit,
            ]),
            'categories' => Category::orderBy('name')->get(['id', 'name', 'theme']),
            'brands'     => Brand::active()->orderBy('name')->get(['id', 'name', 'slug', 'logo_path']),
            'themes'     => ThemeManager::options(),
        ]);
    }

    public function update(Request $request, Product $product)
    {
        $data = $this->validateData($request, $product);
        $data = $this->sanitizeProductData($data, $request);
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? '') ?: $data['name'], $product->id);
        $this->applyFlags($request, $data, $product);
        $data['specifications'] = $this->normalizeSpecifications($request);

        $previousBrandImage = $product->brand_image;
        $previousDigitalFile = $product->digital_file_path;
        $previousVariantImages = $product->variants()->whereNotNull('image_path')->pluck('image_path')->all();

        if ($request->boolean('brand_image_remove')) {
            $data['brand_image'] = null;
        } elseif ($brandImage = PublicUploader::storeFromRequest($request, 'brand_image', 'products/brands')) {
            $data['brand_image'] = $brandImage;
        }

        $this->applyDigitalFile($request, $data, $product);

        $product->update($data);
        $this->syncVariants($product, $request);
        $this->storeImages($product, $request);

        if ($previousBrandImage && $previousBrandImage !== $product->brand_image) {
            app(MediaLibrary::class)->prune($previousBrandImage);
        }
        if ($previousDigitalFile && $previousDigitalFile !== $product->digital_file_path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($previousDigitalFile);
        }
        $this->pruneFiles($previousVariantImages);

        return redirect()->route('admin.products.edit', $product)->with('status', 'Product updated.');
    }

    public function destroy(Product $product)
    {
        $paths = $this->productFilePaths($product);
        $digitalPath = $product->digital_file_path;
        $product->delete();
        $this->pruneFiles($paths);
        if ($digitalPath) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($digitalPath);
        }

        return redirect()->route('admin.products.index')->with('status', 'Product deleted.');
    }

    public function toggle(Product $product)
    {
        $product->update(['is_published' => ! $product->is_published]);

        return back()->with(
            'status',
            $product->is_published
                ? 'Product is now Active and visible on the storefront.'
                : 'Product is now Inactive and hidden from the storefront.'
        );
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids'         => ['required', 'array', 'min:1'],
            'ids.*'       => ['integer', 'exists:products,id'],
            'bulk_action' => ['required', 'in:activate,deactivate,delete'],
        ]);

        $ids = $data['ids'];
        $count = count($ids);

        if ($data['bulk_action'] === 'activate') {
            Product::whereIn('id', $ids)->update(['is_published' => true]);

            return back()->with('status', "{$count} product(s) set to Active.");
        }

        if ($data['bulk_action'] === 'deactivate') {
            Product::whereIn('id', $ids)->update(['is_published' => false]);

            return back()->with('status', "{$count} product(s) set to Inactive.");
        }

        $paths = Product::with(['images:id,product_id,path', 'variants:id,product_id,image_path'])
            ->whereIn('id', $ids)
            ->get(['id', 'brand_image'])
            ->flatMap(fn (Product $product) => $this->productFilePaths($product))
            ->all();

        Product::whereIn('id', $ids)->delete();
        $this->pruneFiles($paths);

        return back()->with('status', "{$count} product(s) deleted.");
    }

    public function destroyImage(Product $product, ProductImage $image)
    {
        abort_unless($image->product_id === $product->id, 404);
        $wasPrimary = $image->is_primary;
        $path = $image->path;
        $image->delete();

        if ($wasPrimary) {
            $product->images()->orderBy('position')->first()?->update(['is_primary' => true]);
        }

        app(MediaLibrary::class)->prune($path);

        // 303 forces the follow-up visit to GET. A plain 302 after DELETE can be
        // replayed as DELETE against the edit URL (405), so the gallery never updates.
        return redirect()
            ->route('admin.products.edit', ['product' => $product->id])
            ->setStatusCode(303)
            ->with('status', 'Image removed.');
    }

    /* ------------------------------------------------------------------ */
    private function validateData(Request $request, ?Product $product = null): array
    {
        return $request->validate([
            'product_type'                   => ['nullable', 'string', 'in:simple,variable'],
            'theme'                          => ['required', 'string', Rule::in(array_keys(ThemeManager::all()))],
            'category_id'                    => [
                'required',
                Rule::exists('categories', 'id')->where(fn ($q) => $q->where('theme', $request->input('theme'))),
            ],
            'brand_id'                       => ['nullable', 'exists:brands,id'],
            'name'                           => ['required', 'string', 'max:180'],
            'name_en'                        => ['nullable', 'string', 'max:180'],
            'slug'                           => ['nullable', 'string', 'max:180'],
            'sku'                            => ['nullable', 'string', 'max:60'],
            'brand'                          => ['nullable', 'string', 'max:80'],
            'brand_image'                    => ['nullable'],
            'brand_image_b64'                => ['nullable', 'string'],
            'brand_image_name'               => ['nullable', 'string', 'max:255'],
            'brand_image_remove'             => ['nullable'],
            'media_images'                   => ['nullable', 'array'],
            'media_images.*'                 => ['nullable', 'string', 'max:1000'],
            'short_description'              => ['nullable', 'string'],
            'short_description_en'           => ['nullable', 'string'],
            'description'                    => ['nullable', 'string'],
            'description_en'                 => ['nullable', 'string'],
            'regular_price'                  => ['nullable', 'numeric', 'min:0'],
            'sale_price'                     => ['nullable', 'numeric', 'min:0'],
            'stock_quantity'                 => ['nullable', 'integer', 'min:0'],
            'unit'                           => ['nullable', 'string', 'max:40'],
            'meta_title'                     => ['nullable', 'string', 'max:180'],
            'meta_title_en'                  => ['nullable', 'string', 'max:180'],
            'meta_description'               => ['nullable', 'string', 'max:500'],
            'meta_description_en'            => ['nullable', 'string', 'max:500'],
            'meta_keywords'                  => ['nullable', 'string', 'max:500'],
            'meta_keywords_en'               => ['nullable', 'string', 'max:500'],
            'is_digital'                     => ['nullable', 'boolean'],
            'digital_file'                   => ['nullable', 'file', 'max:51200', 'mimes:zip,pdf,epub,mp3,mp4,rar,7z,doc,docx,xls,xlsx,txt,csv,png,jpg,jpeg,webp'],
            'digital_file_remove'            => ['nullable', 'boolean'],
            'download_limit'                 => ['nullable', 'integer', 'min:1', 'max:1000'],
            'size_variants'                  => ['nullable', 'array'],
            'size_variants.*.value'          => ['nullable', 'string', 'max:60'],
            'size_variants.*.regular_price'  => ['nullable', 'numeric', 'min:0'],
            'size_variants.*.sale_price'     => ['nullable', 'numeric', 'min:0'],
            'size_variants.*.price_delta'    => ['nullable', 'numeric'],
            'size_variants.*.stock'          => ['nullable', 'integer', 'min:0'],
            'size_variants.*.image_path'     => ['nullable', 'string', 'max:500'],
            'size_variants.*.image_b64'      => ['nullable', 'string'],
            'size_variants.*.image_name'     => ['nullable', 'string', 'max:255'],
            'color_variants'                 => ['nullable', 'array'],
            'color_variants.*.value'         => ['nullable', 'string', 'max:60'],
            'color_variants.*.color_code'    => ['nullable', 'string', 'max:30'],
            'color_variants.*.regular_price' => ['nullable', 'numeric', 'min:0'],
            'color_variants.*.sale_price'    => ['nullable', 'numeric', 'min:0'],
            'color_variants.*.price_delta'   => ['nullable', 'numeric'],
            'color_variants.*.stock'         => ['nullable', 'integer', 'min:0'],
            'color_variants.*.image_path'    => ['nullable', 'string', 'max:500'],
            'color_variants.*.image_b64'     => ['nullable', 'string'],
            'color_variants.*.image_name'    => ['nullable', 'string', 'max:255'],
            'weight_variants'                => ['nullable', 'array'],
            'weight_variants.*.value'        => ['nullable', 'string', 'max:60'],
            'weight_variants.*.regular_price'=> ['nullable', 'numeric', 'min:0'],
            'weight_variants.*.sale_price'   => ['nullable', 'numeric', 'min:0'],
            'weight_variants.*.price_delta'  => ['nullable', 'numeric'],
            'weight_variants.*.stock'        => ['nullable', 'integer', 'min:0'],
            'weight_variants.*.image_path'   => ['nullable', 'string', 'max:500'],
            'weight_variants.*.image_b64'    => ['nullable', 'string'],
            'weight_variants.*.image_name'   => ['nullable', 'string', 'max:255'],
            'custom_variant_groups'          => ['nullable', 'array'],
            'custom_variant_groups.*.name'   => ['nullable', 'string', 'max:60'],
            'custom_variant_groups.*.options'=> ['nullable', 'array'],
            'custom_variant_groups.*.options.*.value'       => ['nullable', 'string', 'max:60'],
            'custom_variant_groups.*.options.*.regular_price'=> ['nullable', 'numeric', 'min:0'],
            'custom_variant_groups.*.options.*.sale_price'  => ['nullable', 'numeric', 'min:0'],
            'custom_variant_groups.*.options.*.price_delta' => ['nullable', 'numeric'],
            'custom_variant_groups.*.options.*.stock'       => ['nullable', 'integer', 'min:0'],
            'custom_variant_groups.*.options.*.image_path'  => ['nullable', 'string', 'max:500'],
            'custom_variant_groups.*.options.*.image_b64'   => ['nullable', 'string'],
            'custom_variant_groups.*.options.*.image_name'  => ['nullable', 'string', 'max:255'],
            'spec_labels'                    => ['nullable', 'array'],
            'spec_labels.*'                  => ['nullable', 'string', 'max:120'],
            'spec_values'                    => ['nullable', 'array'],
            'spec_values.*'                  => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function sanitizeProductData(array $data, ?Request $request = null): array
    {
        $isVariable = ($data['product_type'] ?? '') === 'variable';

        unset(
            $data['product_type'],
            $data['spec_labels'],
            $data['spec_values'],
            $data['size_variants'],
            $data['color_variants'],
            $data['weight_variants'],
            $data['custom_variant_groups'],
            $data['images'],
            $data['images_b64'],
            $data['images_name'],
            $data['media_images'],
            $data['brand_image'],
            $data['brand_image_b64'],
            $data['brand_image_name'],
            $data['brand_image_remove'],
            $data['digital_file'],
            $data['digital_file_remove'],
        );

        if (array_key_exists('download_limit', $data)) {
            $limit = trim((string) ($data['download_limit'] ?? ''));
            $data['download_limit'] = $limit === '' ? null : max(1, (int) $limit);
        }

        $data['sale_price'] = (isset($data['sale_price']) && trim((string) $data['sale_price']) !== '')
            ? (float) $data['sale_price']
            : null;

        $regularPrice = (float) ($data['regular_price'] ?? 0);
        $stockQuantity = max(0, (int) ($data['stock_quantity'] ?? 0));

        // For variable products: calculate total variant stock if not explicitly set
        if ($isVariable && $request) {
            $totalVarStock = 0;
            $hasVarStock = false;
            foreach (['color_variants', 'size_variants', 'weight_variants'] as $k) {
                foreach ($request->input($k, []) as $r) {
                    if (! empty($r['value'])) {
                        $totalVarStock += max(0, (int) ($r['stock'] ?? 0));
                        $hasVarStock = true;
                    }
                }
            }
            foreach ($request->input('custom_variant_groups', []) as $g) {
                foreach ($g['options'] ?? [] as $opt) {
                    if (! empty($opt['value'])) {
                        $totalVarStock += max(0, (int) ($opt['stock'] ?? 0));
                        $hasVarStock = true;
                    }
                }
            }
            if ($hasVarStock && $stockQuantity === 0) {
                $stockQuantity = $totalVarStock;
            }
        }

        $data['regular_price'] = $regularPrice;
        $data['stock_quantity'] = $stockQuantity;

        foreach (['name_en', 'sku', 'brand', 'unit', 'short_description', 'short_description_en', 'description', 'description_en', 'meta_title', 'meta_title_en', 'meta_description', 'meta_description_en', 'meta_keywords', 'meta_keywords_en'] as $field) {
            if (isset($data[$field])) {
                $trimmed = trim((string) $data[$field]);
                $data[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        if (! empty($data['brand_id'])) {
            $brandRecord = Brand::find($data['brand_id']);
            if ($brandRecord) {
                if (empty($data['brand'])) {
                    $data['brand'] = $brandRecord->name;
                }
                if (empty($data['brand_image']) && ! empty($brandRecord->logo_path)) {
                    $data['brand_image'] = $brandRecord->logo_path;
                }
            }
        } else {
            $data['brand_id'] = null;
        }

        return $data;
    }

    private function normalizeSpecifications(Request $request): array
    {
        $labels = $request->input('spec_labels', []);
        $values = $request->input('spec_values', []);
        if (! is_array($labels) || ! is_array($values)) {
            return [];
        }

        $rows = [];
        foreach ($labels as $i => $label) {
            $label = trim((string) $label);
            $value = trim((string) ($values[$i] ?? ''));
            if ($label === '' && $value === '') {
                continue;
            }
            $rows[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $rows;
    }

    private function applyFlags(Request $request, array &$data, ?Product $product = null): void
    {
        $data['is_published']     = $request->boolean('is_published');
        $data['is_featured']      = $request->boolean('is_featured');
        $data['is_new_arrival']   = $request->boolean('is_new_arrival');
        $data['is_best_seller']   = $request->boolean('is_best_seller');
        $data['is_flash_sale']    = $request->boolean('is_flash_sale');
        $data['is_free_shipping'] = $request->boolean('is_free_shipping');
        $data['is_digital'] = $request->boolean('is_digital');

        if ($data['is_flash_sale']) {
            $wasFlash = $product?->is_flash_sale ?? false;
            if (! $wasFlash) {
                $data['flash_sale_position'] = (int) Product::where('is_flash_sale', true)->max('flash_sale_position') + 1;
            }
        } else {
            $data['flash_sale_position'] = 0;
        }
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

    private function syncVariants(Product $product, Request $request): void
    {
        // Always replace from the structured variant editor (empty = clear all options).
        $product->variants()->delete();

        // If simple product selected, do not create variants
        if ($request->input('product_type') === 'simple') {
            return;
        }

        $pos = 0;

        // 1. Color Variants
        $colors = collect($request->input('color_variants', []));
        foreach ($colors as $i => $row) {
            $val = trim((string) ($row['value'] ?? ''));
            if ($val === '') continue;

            $imagePath = ! empty($row['image_path']) ? trim((string) $row['image_path']) : null;
            if (! empty($row['image_b64'])) {
                $name = (string) ($row['image_name'] ?? ('color_' . $i . '.jpg'));
                $decoded = PublicUploader::decodeBase64Payload((string) $row['image_b64'], $name, 'variant_image');
                if ($decoded) {
                    $imagePath = PublicUploader::storeBytes($decoded[0], 'products/variants', $decoded[1], 'variant_image');
                }
            }

            $colorCode = ! empty($row['color_code']) ? trim((string) $row['color_code']) : null;
            $regPrice = isset($row['regular_price']) && is_numeric($row['regular_price']) && (float) $row['regular_price'] > 0
                ? (float) $row['regular_price']
                : null;
            $salePrice = isset($row['sale_price']) && is_numeric($row['sale_price']) && (float) $row['sale_price'] > 0
                ? (float) $row['sale_price']
                : null;
            $priceDelta = (float) ($row['price_delta'] ?? 0);

            ProductVariant::create([
                'product_id'    => $product->id,
                'type'          => 'Color',
                'value'         => $val,
                'color_code'    => $colorCode,
                'regular_price' => $regPrice,
                'sale_price'    => $salePrice,
                'price_delta'   => $priceDelta,
                'stock'         => max(0, (int) ($row['stock'] ?? 0)),
                'image_path'    => $imagePath,
                'position'      => $pos++,
            ]);
        }

        // 2. Size Variants
        $sizes = collect($request->input('size_variants', []));
        foreach ($sizes as $i => $row) {
            $val = trim((string) ($row['value'] ?? ''));
            if ($val === '') continue;

            $imagePath = ! empty($row['image_path']) ? trim((string) $row['image_path']) : null;
            if (! empty($row['image_b64'])) {
                $name = (string) ($row['image_name'] ?? ('size_' . $i . '.jpg'));
                $decoded = PublicUploader::decodeBase64Payload((string) $row['image_b64'], $name, 'variant_image');
                if ($decoded) {
                    $imagePath = PublicUploader::storeBytes($decoded[0], 'products/variants', $decoded[1], 'variant_image');
                }
            }

            $regPrice = isset($row['regular_price']) && is_numeric($row['regular_price']) && (float) $row['regular_price'] > 0
                ? (float) $row['regular_price']
                : null;
            $salePrice = isset($row['sale_price']) && is_numeric($row['sale_price']) && (float) $row['sale_price'] > 0
                ? (float) $row['sale_price']
                : null;
            $priceDelta = (float) ($row['price_delta'] ?? 0);

            ProductVariant::create([
                'product_id'    => $product->id,
                'type'          => 'Size',
                'value'         => $val,
                'color_code'    => null,
                'regular_price' => $regPrice,
                'sale_price'    => $salePrice,
                'price_delta'   => $priceDelta,
                'stock'         => max(0, (int) ($row['stock'] ?? 0)),
                'image_path'    => $imagePath,
                'position'      => $pos++,
            ]);
        }

        // 3. Weight / Legacy Variants
        $weights = collect($request->input('weight_variants', []));
        foreach ($weights as $i => $row) {
            $val = trim((string) ($row['value'] ?? ''));
            if ($val === '') continue;

            $imagePath = ! empty($row['image_path']) ? trim((string) $row['image_path']) : null;
            if (! empty($row['image_b64'])) {
                $name = (string) ($row['image_name'] ?? ('weight_' . $i . '.jpg'));
                $decoded = PublicUploader::decodeBase64Payload((string) $row['image_b64'], $name, 'variant_image');
                if ($decoded) {
                    $imagePath = PublicUploader::storeBytes($decoded[0], 'products/variants', $decoded[1], 'variant_image');
                }
            }

            $regPrice = isset($row['regular_price']) && is_numeric($row['regular_price']) && (float) $row['regular_price'] > 0
                ? (float) $row['regular_price']
                : null;
            $salePrice = isset($row['sale_price']) && is_numeric($row['sale_price']) && (float) $row['sale_price'] > 0
                ? (float) $row['sale_price']
                : null;
            $priceDelta = (float) ($row['price_delta'] ?? 0);

            ProductVariant::create([
                'product_id'    => $product->id,
                'type'          => 'Weight',
                'value'         => $val,
                'color_code'    => null,
                'regular_price' => $regPrice,
                'sale_price'    => $salePrice,
                'price_delta'   => $priceDelta,
                'stock'         => max(0, (int) ($row['stock'] ?? 0)),
                'image_path'    => $imagePath,
                'position'      => $pos++,
            ]);
        }

        // 4. Custom Variant Groups (e.g. Storage, Edition, Pack, Material, etc.)
        $customGroups = collect($request->input('custom_variant_groups', []));
        foreach ($customGroups as $gIndex => $group) {
            $groupName = trim((string) ($group['name'] ?? ''));
            if ($groupName === '') continue;

            $options = collect($group['options'] ?? []);
            foreach ($options as $optIndex => $opt) {
                $val = trim((string) ($opt['value'] ?? ''));
                if ($val === '') continue;

                $imagePath = ! empty($opt['image_path']) ? trim((string) $opt['image_path']) : null;
                if (! empty($opt['image_b64'])) {
                    $name = (string) ($opt['image_name'] ?? ("custom_{$gIndex}_{$optIndex}.jpg"));
                    $decoded = PublicUploader::decodeBase64Payload((string) $opt['image_b64'], $name, 'variant_image');
                    if ($decoded) {
                        $imagePath = PublicUploader::storeBytes($decoded[0], 'products/variants', $decoded[1], 'variant_image');
                    }
                }

                $regPrice = isset($opt['regular_price']) && is_numeric($opt['regular_price']) && (float) $opt['regular_price'] > 0
                    ? (float) $opt['regular_price']
                    : null;
                $salePrice = isset($opt['sale_price']) && is_numeric($opt['sale_price']) && (float) $opt['sale_price'] > 0
                    ? (float) $opt['sale_price']
                    : null;
                $priceDelta = (float) ($opt['price_delta'] ?? 0);

                ProductVariant::create([
                    'product_id'    => $product->id,
                    'type'          => $groupName,
                    'value'         => $val,
                    'color_code'    => null,
                    'regular_price' => $regPrice,
                    'sale_price'    => $salePrice,
                    'price_delta'   => $priceDelta,
                    'stock'         => max(0, (int) ($opt['stock'] ?? 0)),
                    'image_path'    => $imagePath,
                    'position'      => $pos++,
                ]);
            }
        }
    }

    /** @return list<string> */
    private function productFilePaths(Product $product): array
    {
        $paths = $product->images->pluck('path')->all();
        $paths[] = $product->brand_image;
        $paths = array_merge($paths, $product->variants->pluck('image_path')->all());

        return array_values(array_filter(array_unique($paths)));
    }

    private function applyDigitalFile(Request $request, array &$data, ?Product $product): void
    {
        $isDigital = $request->boolean('is_digital');
        $data['is_digital'] = $isDigital;

        if (! $isDigital) {
            if ($product?->digital_file_path) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($product->digital_file_path);
            }
            $data['digital_file_path'] = null;
            $data['digital_file_name'] = null;
            $data['download_limit'] = null;

            return;
        }

        if ($request->boolean('digital_file_remove') && ! $request->hasFile('digital_file')) {
            if ($product?->digital_file_path) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($product->digital_file_path);
            }
            $data['digital_file_path'] = null;
            $data['digital_file_name'] = null;
        }

        if ($request->hasFile('digital_file')) {
            $stored = $request->file('digital_file')->store('digital', 'local');
            $data['digital_file_path'] = $stored;
            $data['digital_file_name'] = $request->file('digital_file')->getClientOriginalName();
        } elseif ($product) {
            $data['digital_file_path'] = $product->digital_file_path;
            $data['digital_file_name'] = $product->digital_file_name;
        }

        if (array_key_exists('download_limit', $data) === false) {
            $limit = trim((string) $request->input('download_limit', ''));
            $data['download_limit'] = $limit === '' ? null : max(1, (int) $limit);
        }
    }

    /** @param array<int, string|null> $paths */
    private function pruneFiles(array $paths): void
    {
        $library = app(MediaLibrary::class);

        foreach (array_unique(array_filter($paths)) as $path) {
            $library->prune($path);
        }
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

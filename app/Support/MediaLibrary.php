<?php

namespace App\Support;

use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LandingPage;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\ReviewScreenshot;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Filesystem-backed media inventory for /admin/media.
 *
 * Uploaded images live in public/uploads/{folder}. Rather than mirroring every
 * uploader in the admin, this service indexes the files on disk and resolves
 * which products, banners, brands, pages and settings reference each file.
 */
class MediaLibrary
{
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp'];

    /** Folders that are personal profile photos, not storefront media. */
    private const EXCLUDED_FOLDERS = ['avatars'];

    private ?array $references = null;

    private ?array $alts = null;

    private ?array $primaries = null;

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function all(): Collection
    {
        $references = $this->references();

        $items = collect($this->scan())
            ->map(function (array $file, string $path) use ($references) {
                $source = $this->source($path);
                $usage = $references[$path] ?? [];

                return [
                    'key'          => $this->key($path),
                    'path'         => $path,
                    'name'         => basename($path),
                    'label'        => $this->alts()[$path] ?? ($usage[0]['label'] ?? $this->fallbackLabel($path)),
                    'source'       => $source['key'],
                    'source_label' => $source['label'],
                    'usage'        => $usage,
                    'usage_count'  => count($usage),
                    'is_primary'   => (bool) ($this->primaries()[$path] ?? false),
                    'modified_at'  => Carbon::createFromTimestamp($file['modified'])->translatedFormat('d M Y'),
                    'modified_ts'  => $file['modified'],
                    'size'         => $file['size'],
                    'size_label'   => $this->formatBytes($file['size']),
                ];
            })
            ->sortByDesc('modified_ts')
            ->values();

        return $items;
    }

    /** Resolve a base64url key from the delete route to a safe path inside public/uploads. */
    public function pathFromKey(string $key): ?string
    {
        $decoded = $this->decodeKey($key);

        return $decoded === null ? null : $this->safeRelative($decoded);
    }

    /**
     * Resolve a path submitted by the media picker (uploads/... or /uploads/...)
     * to a real file inside public/uploads, or null when it is not a library image.
     */
    public function resolve(?string $value): ?string
    {
        $relative = $this->normalize($value);

        return $relative === null ? null : $this->safeRelative($relative);
    }

    /**
     * Remove a replaced/removed image only when nothing else references it.
     * Call this after the owning record has been updated.
     */
    public function prune(?string $value): void
    {
        $path = $this->resolve($value);
        if ($path === null) {
            return;
        }

        if (($this->references()[$path] ?? []) === []) {
            PublicUploader::delete($path);
        }
    }

    /**
     * Delete the file and detach every reference so no storefront page keeps a
     * dangling image URL. Returns the references that were removed.
     *
     * @return list<array<string, string>>
     */
    public function delete(string $path): array
    {
        $usage = $this->references()[$path] ?? [];
        $variants = $this->pathVariants($path);

        $images = ProductImage::query()->whereIn('path', $variants)->get();
        $primaryProductIds = [];
        foreach ($images as $image) {
            if ($image->is_primary && $image->product_id) {
                $primaryProductIds[$image->product_id] = true;
            }
            $image->delete();
        }

        foreach (array_keys($primaryProductIds) as $productId) {
            ProductImage::query()
                ->where('product_id', $productId)
                ->orderBy('position')
                ->first()
                ?->update(['is_primary' => true]);
        }

        Product::query()->whereIn('brand_image', $variants)->update(['brand_image' => null]);
        ProductVariant::query()->whereIn('image_path', $variants)->update(['image_path' => null]);
        Banner::query()->whereIn('image', $variants)->update(['image' => null]);
        Brand::query()->whereIn('logo_path', $variants)->update(['logo_path' => null]);
        Category::query()->whereIn('image', $variants)->update(['image' => null]);
        Category::query()->whereIn('icon_image', $variants)->update(['icon_image' => null]);
        ReviewScreenshot::query()->whereIn('image', $variants)->delete();

        LandingPage::query()->get()->each(function (LandingPage $page) use ($path) {
            $content = $page->content ?? [];

            if ($this->blankPathInArray($content, $path)) {
                $page->update(['content' => $content]);
            }
        });

        $this->clearSettings($path);

        PublicUploader::delete($path);

        return $usage;
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0) . ' KB';
        }

        return $bytes . ' B';
    }

    /** @return array<string, array{modified: int, size: int}> */
    private function scan(): array
    {
        $root = public_path('uploads');
        if (! is_dir($root)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $pathname = str_replace('\\', '/', $file->getPathname());
            $relative = 'uploads/' . ltrim(substr($pathname, strlen(str_replace('\\', '/', $root))), '/');

            if ($this->isExcluded($relative)) {
                continue;
            }

            if (! in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                continue;
            }

            $files[$relative] = [
                'modified' => (int) $file->getMTime(),
                'size'     => (int) $file->getSize(),
            ];
        }

        return $files;
    }

    private function isExcluded(string $path): bool
    {
        foreach (self::EXCLUDED_FOLDERS as $folder) {
            if (str_starts_with($path, 'uploads/' . $folder . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, list<array{type: string, label: string, detail: string, url?: string}>>
     */
    private function references(): array
    {
        if ($this->references !== null) {
            return $this->references;
        }

        $references = [];

        ProductImage::query()
            ->with('product:id,name')
            ->whereNotNull('product_id')
            ->get()
            ->each(function (ProductImage $image) use (&$references) {
                $path = $this->normalize($image->path);
                if (! $path) {
                    return;
                }

                $references[$path][] = [
                    'type'   => 'product',
                    'label'  => $image->product?->name ?? 'Product #' . $image->product_id,
                    'detail' => $image->is_primary ? 'Product · Primary image' : 'Product · Gallery image',
                    'url'    => route('admin.products.edit', $image->product_id, false),
                ];
            });

        Product::query()
            ->whereNotNull('brand_image')
            ->where('brand_image', '!=', '')
            ->get(['id', 'name', 'brand_image'])
            ->each(function (Product $product) use (&$references) {
                $path = $this->normalize($product->brand_image);
                if (! $path) {
                    return;
                }

                $references[$path][] = [
                    'type'   => 'product_brand',
                    'label'  => $product->name,
                    'detail' => 'Product · Brand image',
                    'url'    => route('admin.products.edit', $product->id, false),
                ];
            });

        ProductVariant::query()
            ->with('product:id,name')
            ->whereNotNull('image_path')
            ->where('image_path', '!=', '')
            ->get()
            ->each(function (ProductVariant $variant) use (&$references) {
                $path = $this->normalize($variant->image_path);
                if (! $path) {
                    return;
                }

                $references[$path][] = [
                    'type'   => 'variant',
                    'label'  => $variant->product?->name ?? 'Product #' . $variant->product_id,
                    'detail' => 'Product · Variant ' . trim($variant->type . ' ' . $variant->value),
                    'url'    => route('admin.products.edit', $variant->product_id, false),
                ];
            });

        Banner::query()->get()->each(function (Banner $banner) use (&$references) {
            $path = $this->normalize($banner->image);
            if (! $path) {
                return;
            }

            $references[$path][] = [
                'type'   => 'banner',
                'label'  => $banner->title ?: 'Untitled banner',
                'detail' => 'Banner · ' . Str::before($banner->placementLabel(), ' ('),
                'url'    => route('admin.banners.edit', $banner->id, false),
            ];
        });

        Brand::query()->get()->each(function (Brand $brand) use (&$references) {
            $path = $this->normalize($brand->logo_path);
            if (! $path) {
                return;
            }

            $references[$path][] = [
                'type'   => 'brand',
                'label'  => $brand->name,
                'detail' => 'Brand · Logo',
                'url'    => route('admin.brands.index', [], false),
            ];
        });

        Category::query()->get()->each(function (Category $category) use (&$references) {
            foreach ([
                'image'      => 'Category · Image',
                'icon_image' => 'Category · Header icon',
            ] as $field => $detail) {
                $path = $this->normalize($category->{$field});
                if (! $path) {
                    continue;
                }

                $references[$path][] = [
                    'type'   => 'category',
                    'label'  => $category->name,
                    'detail' => $detail,
                    'url'    => route('admin.categories.edit', $category->id, false),
                ];
            }
        });

        ReviewScreenshot::query()->get()->each(function (ReviewScreenshot $screenshot) use (&$references) {
            $path = $this->normalize($screenshot->image);
            if (! $path) {
                return;
            }

            $references[$path][] = [
                'type'   => 'review',
                'label'  => $screenshot->title ?: ($screenshot->customer_name ?: 'Review screenshot'),
                'detail' => 'Review screenshot',
                'url'    => route('admin.review-screenshots.index', [], false),
            ];
        });

        LandingPage::query()->get(['id', 'title', 'content'])->each(function (LandingPage $page) use (&$references) {
            $paths = [];
            $this->collectPaths($page->content ?? [], $paths);

            foreach (array_unique($paths) as $path) {
                $references[$path][] = [
                    'type'   => 'landing',
                    'label'  => $page->title,
                    'detail' => 'Landing page · Image',
                    'url'    => route('admin.landing-pages.edit', $page->id, false),
                ];
            }
        });

        $brandingSettings = [
            'header_logo' => 'Header logo',
            'footer_logo' => 'Footer logo',
            'favicon'     => 'Favicon',
        ];

        foreach (\App\Support\ThemeManager::all() as $theme) {
            $brandingSettings[\App\Support\ThemeManager::logoSettingKey($theme['key'])] = ($theme['name'] ?? $theme['key']).' logo';
        }

        foreach ($brandingSettings as $key => $label) {
            $value = (string) Setting::get($key, '');
            if ($value === '') {
                continue;
            }

            $path = $this->normalize($value) ?? 'uploads/branding/' . basename($value);
            $references[$path][] = [
                'type'   => 'branding',
                'label'  => $label,
                'detail' => 'Branding',
                'url'    => route('admin.settings.edit', ['tab' => 'brand'], false),
            ];
        }

        $popupImage = (string) Setting::get('popup_image', '');
        if ($popupImage !== '' && ($path = $this->normalize($popupImage))) {
            $references[$path][] = [
                'type'   => 'popup',
                'label'  => 'Popup notification',
                'detail' => 'Popup · Image',
                'url'    => route('admin.popup-notification.index', [], false),
            ];
        }

        return $this->references = $references;
    }

    /** @return array<string, string> */
    private function alts(): array
    {
        if ($this->alts !== null) {
            return $this->alts;
        }

        $alts = [];
        ProductImage::query()
            ->whereNotNull('alt')
            ->where('alt', '!=', '')
            ->orderByDesc('id')
            ->get(['path', 'alt'])
            ->each(function (ProductImage $image) use (&$alts) {
                $path = $this->normalize($image->path);
                if ($path && ! isset($alts[$path])) {
                    $alts[$path] = $image->alt;
                }
            });

        return $this->alts = $alts;
    }

    /** @return array<string, bool> */
    private function primaries(): array
    {
        if ($this->primaries !== null) {
            return $this->primaries;
        }

        $primaries = [];
        ProductImage::query()
            ->where('is_primary', true)
            ->get(['path'])
            ->each(function (ProductImage $image) use (&$primaries) {
                $path = $this->normalize($image->path);
                if ($path) {
                    $primaries[$path] = true;
                }
            });

        return $this->primaries = $primaries;
    }

    /** @return array{key: string, label: string} */
    private function source(string $path): array
    {
        $folder = Str::after($path, 'uploads/');

        if (str_starts_with($folder, 'products/variants/')) {
            return ['key' => 'product-variants', 'label' => 'Product variants'];
        }

        if (str_starts_with($folder, 'products/brands/')) {
            return ['key' => 'product-brands', 'label' => 'Product brand images'];
        }

        if (str_starts_with($folder, 'landing/')) {
            return ['key' => 'landing', 'label' => 'Landing pages'];
        }

        $top = Str::before($folder, '/');

        return match ($top) {
            'products'           => ['key' => 'products', 'label' => 'Product images'],
            'banners'            => ['key' => 'banners', 'label' => 'Banners'],
            'brands'             => ['key' => 'brands', 'label' => 'Brand logos'],
            'categories'         => ['key' => 'categories', 'label' => 'Categories'],
            'media'              => ['key' => 'media', 'label' => 'Media library'],
            'review_screenshots' => ['key' => 'reviews', 'label' => 'Review screenshots'],
            'popups'             => ['key' => 'popups', 'label' => 'Popup'],
            'branding'           => ['key' => 'branding', 'label' => 'Branding'],
            default              => ['key' => 'other', 'label' => Str::headline($top ?: 'Uploads')],
        };
    }

    private function fallbackLabel(string $path): string
    {
        $name = pathinfo($path, PATHINFO_FILENAME);

        // UUID file names carry no meaning; show the folder instead.
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $name)) {
            return Str::headline(str_replace(['/', '_'], ' ', Str::after($path, 'uploads/')));
        }

        return Str::headline(str_replace(['-', '_'], ' ', $name));
    }

    private function key(string $path): string
    {
        return rtrim(strtr(base64_encode($path), '+/', '-_'), '=');
    }

    private function decodeKey(string $key): ?string
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 1024) {
            return null;
        }

        $base64 = strtr($key, '-_', '+/');
        $padding = strlen($base64) % 4;
        if ($padding) {
            $base64 .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($base64, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    private function safeRelative(?string $decoded): ?string
    {
        $relative = ltrim((string) $decoded, '/');
        if (! str_starts_with($relative, 'uploads/')) {
            return null;
        }

        foreach (self::EXCLUDED_FOLDERS as $folder) {
            if (str_starts_with($relative, 'uploads/' . $folder . '/')) {
                return null;
            }
        }

        $root = realpath(public_path('uploads'));
        $full = realpath(public_path($relative));

        if (! $root || ! $full || ! is_file($full)) {
            return null;
        }

        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (! str_starts_with($full, $rootPrefix)) {
            return null;
        }

        $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
        if (! in_array($ext, self::EXTENSIONS, true)) {
            return null;
        }

        return $relative;
    }

    private function normalize(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '' || str_starts_with($value, 'data:')) {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            $path = parse_url($value, PHP_URL_PATH);
            $value = is_string($path) ? $path : '';
        }

        $value = ltrim($value, '/');
        $value = preg_split('/[?#]/', $value, 2)[0] ?? $value;

        return str_starts_with($value, 'uploads/') ? $value : null;
    }

    /** @return list<string> */
    private function pathVariants(string $path): array
    {
        return array_values(array_unique([
            $path,
            '/' . $path,
            asset($path),
            url('/' . $path),
        ]));
    }

    /** @param array<mixed> $data */
    private function collectPaths(array $data, array &$paths): void
    {
        foreach ($data as $value) {
            if (is_array($value)) {
                $this->collectPaths($value, $paths);
            } elseif (is_string($value) && ($path = $this->normalize($value))) {
                $paths[] = $path;
            }
        }
    }

    /** @param array<mixed> $data */
    private function blankPathInArray(array &$data, string $path): bool
    {
        $changed = false;

        foreach ($data as &$value) {
            if (is_array($value)) {
                $changed = $this->blankPathInArray($value, $path) || $changed;
            } elseif (is_string($value) && $this->normalize($value) === $path) {
                $value = '';
                $changed = true;
            }
        }

        unset($value);

        return $changed;
    }

    private function clearSettings(string $path): void
    {
        foreach (array_merge(
            ['header_logo', 'footer_logo', 'favicon', 'popup_image'],
            \App\Support\ThemeManager::logoSettingKeys(),
        ) as $key) {
            $value = Setting::get($key);
            if (! is_string($value) || $value === '') {
                continue;
            }

            $matches = $this->normalize($value) === $path
                || (str_starts_with($path, 'uploads/branding/') && basename($value) === basename($path));

            if ($matches) {
                Setting::put($key, '');
            }
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Support\ThemeManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;

class ImportTheme6FromShopzy extends Command
{
    protected $signature = 'theme6:import-shopzy
        {--fresh : Delete existing theme6 categories/products/banners first}
        {--settings-only : Only sync appearance/settings + branding assets}';

    protected $description = 'Import Theme 6 catalog + pixel-match appearance settings from the local theme6 MySQL demo';

    private const THEME = 'theme6';

    private const SOURCE_ROOT = 'theme6/public';

    /** Settings copied from theme6 for pixel-perfect storefront match. */
    private const APPEARANCE_KEYS = [
        'site_name', 'tagline', 'footer_text', 'search_placeholder',
        'header_template', 'header_nav_bg', 'header_nav_text', 'header_nav_hover',
        'header_promo_text', 'header_promo_link',
        'product_card_preset', 'product_card_bg_color', 'product_card_text_color',
        'product_card_btn_bg_color', 'product_card_btn_text_color',
        'product_card_secondary_btn_bg_color', 'product_card_secondary_btn_text_color',
        'product_card_buy_text', 'product_card_view_text', 'product_card_options_text',
        'product_cta_action', 'product_card_shadow_style', 'product_card_shadow_color',
        'product_card_border_color', 'product_card_border_radius',
        'product_page_add_cart_text', 'product_page_add_cart_bg_color', 'product_page_add_cart_text_color',
        'product_page_buy_text', 'product_page_buy_bg_color', 'product_page_buy_text_color',
        'product_page_cod_enabled', 'product_page_cod_text', 'product_page_cod_bg_color', 'product_page_cod_text_color',
        'product_page_whatsapp_enabled', 'product_page_whatsapp_text', 'product_page_whatsapp_number',
        'product_page_whatsapp_bg_color', 'product_page_whatsapp_text_color',
        'product_page_call_enabled', 'product_page_call_text', 'product_page_call_number',
        'product_page_call_bg_color', 'product_page_call_text_color',
        'product_mobile_sticky_enabled',
        'product_mobile_sticky_add_cart_text', 'product_mobile_sticky_add_cart_bg_color',
        'product_mobile_sticky_add_cart_text_color', 'product_mobile_sticky_add_cart_border_color',
        'product_mobile_sticky_buy_text', 'product_mobile_sticky_buy_bg_color', 'product_mobile_sticky_buy_text_color',
        'default_cta_text', 'home_view_more_label',
        'chat_enabled', 'whatsapp_number', 'call_number', 'messenger_page',
        'contact_phone', 'contact_email', 'contact_address', 'contact_hours',
        'facebook_url', 'instagram_url', 'twitter_url',
        'footer_credit_enabled', 'footer_credit_prefix', 'footer_credit_name', 'footer_credit_url',
        'show_cards_in_footer', 'currency_symbol',
        'flash_sale_ends_at', 'deal_ends_at',
        'review_screenshots_enabled', 'review_screenshots_title', 'review_screenshots_subtitle',
        'admin_primary_color', 'admin_link_color', 'admin_theme_preset',
    ];

    public function handle(): int
    {
        $source = $this->openSource();
        if ($source === null) {
            return self::FAILURE;
        }

        if ($this->option('settings-only')) {
            $this->syncAppearance($source);
            $this->info('Theme 6 appearance settings synced.');

            return self::SUCCESS;
        }

        if ($this->option('fresh')) {
            $this->wipeTheme6();
        }

        $catMap = $this->seedCategories($source);
        $this->seedProducts($source, $catMap);
        $this->seedBanners($source);
        $this->seedFeatures($source);
        $this->syncAppearance($source);
        $this->ensurePreviewImage();

        $this->info('Theme 6 catalog imported from theme6 MySQL + uploads.');
        $this->line('Categories: '.Category::forTheme(self::THEME)->count());
        $this->line('Products:   '.Product::forTheme(self::THEME)->count());
        $this->line('Banners:    '.Banner::forTheme(self::THEME)->count());
        $this->line('Features:   '.Feature::count());

        return self::SUCCESS;
    }

    private function openSource(): ?PDO
    {
        try {
            $pdo = new PDO('mysql:host=127.0.0.1;dbname=theme6;charset=utf8mb4', 'root', '');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

            return $pdo;
        } catch (\Throwable $e) {
            $this->error('Could not connect to MySQL database `theme6`: '.$e->getMessage());

            return null;
        }
    }

    private function wipeTheme6(): void
    {
        $productIds = Product::forTheme(self::THEME)->pluck('id');
        ProductImage::whereIn('product_id', $productIds)->delete();
        Product::forTheme(self::THEME)->delete();
        Category::forTheme(self::THEME)->delete();
        Banner::forTheme(self::THEME)->delete();
        $this->warn('Cleared existing theme6 catalog.');
    }

    /** @return array<int, int> source category id => host category id */
    private function seedCategories(PDO $source): array
    {
        $rows = $source->query(
            'SELECT id, parent_id, name, slug, icon, image, description, position, is_active, meta_title, meta_description, meta_keywords
             FROM categories
             ORDER BY parent_id IS NOT NULL, position, id'
        )->fetchAll();

        $map = [];
        $created = 0;

        // Parents first
        foreach ($rows as $row) {
            if ($row['parent_id'] !== null) {
                continue;
            }
            $map[(int) $row['id']] = $this->upsertCategory($row, null);
            $created++;
        }

        foreach ($rows as $row) {
            if ($row['parent_id'] === null) {
                continue;
            }
            $parentHostId = $map[(int) $row['parent_id']] ?? null;
            if ($parentHostId === null) {
                // orphan child — promote to root
                $parentHostId = null;
            }
            $map[(int) $row['id']] = $this->upsertCategory($row, $parentHostId);
            $created++;
        }

        $this->info("Seeded {$created} categories.");

        return $map;
    }

    private function upsertCategory(array $row, ?int $parentId): int
    {
        $slug = $this->uniqueSlug('categories', $this->safeSlug($row['slug'] ?: $row['name']), self::THEME);
        $image = $this->copyUploadPath($row['image'] ?? null, 'category');

        $category = Category::create([
            'theme' => self::THEME,
            'parent_id' => $parentId,
            'name' => $row['name'],
            'slug' => $slug,
            'icon' => $row['icon'] ?: null,
            'image' => $image,
            'icon_image' => $image,
            'description' => $row['description'] ?: null,
            'position' => (int) ($row['position'] ?? 0),
            'is_active' => (bool) ($row['is_active'] ?? 1),
            'meta_title' => $row['meta_title'] ?: null,
            'meta_description' => $row['meta_description'] ?: null,
            'meta_keywords' => $row['meta_keywords'] ?: null,
        ]);

        return $category->id;
    }

    /** @param array<int, int> $catMap */
    private function seedProducts(PDO $source, array $catMap): void
    {
        $products = $source->query(
            'SELECT * FROM products ORDER BY id'
        )->fetchAll();

        $imagesStmt = $source->prepare(
            'SELECT path, alt, is_primary, position FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, position, id'
        );

        $count = 0;
        foreach ($products as $row) {
            $sourceCatId = (int) $row['category_id'];
            $categoryId = $catMap[$sourceCatId] ?? null;
            if ($categoryId === null) {
                $this->warn('Skip product without category map: '.$row['name']);

                continue;
            }

            $slug = $this->uniqueSlug('products', $this->safeSlug(($row['slug'] ?: $row['name']).'-t6'), self::THEME);

            $product = Product::create([
                'theme' => self::THEME,
                'category_id' => $categoryId,
                'name' => $row['name'],
                'slug' => $slug,
                'sku' => $row['sku'] ?: ('T6-'.$row['id']),
                'brand' => $row['brand'] ?: null,
                'short_description' => $row['short_description'] ?: null,
                'description' => $row['description'] ?: null,
                'specifications' => $this->decodeJson($row['specifications'] ?? null),
                'regular_price' => $row['regular_price'],
                'sale_price' => $row['sale_price'],
                'stock_quantity' => (int) ($row['stock_quantity'] ?? 0),
                'unit' => $row['unit'] ?: null,
                'is_published' => (bool) ($row['is_published'] ?? 1),
                'is_featured' => (bool) ($row['is_featured'] ?? 0),
                'is_new_arrival' => (bool) ($row['is_new_arrival'] ?? 0),
                'is_best_seller' => (bool) ($row['is_best_seller'] ?? 0),
                'is_flash_sale' => (bool) ($row['is_flash_sale'] ?? 0),
                'flash_sale_position' => (int) ($row['flash_sale_position'] ?? 0),
                'rating' => $row['rating'] ?? 0,
                'reviews_count' => (int) ($row['reviews_count'] ?? 0),
                'meta_title' => $row['meta_title'] ?: null,
                'meta_description' => $row['meta_description'] ?: null,
                'meta_keywords' => $row['meta_keywords'] ?: null,
            ]);

            $imagesStmt->execute([(int) $row['id']]);
            $imgPos = 0;
            foreach ($imagesStmt->fetchAll() as $img) {
                $path = $this->copyUploadPath($img['path'] ?? null, 'product');
                if (! $path && is_string($img['path'] ?? null) && str_starts_with($img['path'], 'http')) {
                    $path = $img['path'];
                }
                if (! $path) {
                    continue;
                }
                ProductImage::create([
                    'product_id' => $product->id,
                    'path' => $path,
                    'alt' => $img['alt'] ?: $product->name,
                    'is_primary' => (bool) ($img['is_primary'] ?? ($imgPos === 0)),
                    'position' => (int) ($img['position'] ?? $imgPos),
                ]);
                $imgPos++;
            }

            $count++;
        }

        $this->info("Seeded {$count} products.");
    }

    private function seedBanners(PDO $source): void
    {
        $rows = $source->query(
            'SELECT title, subtitle, badge, image, link_url, button_text, placement, style, position, is_active
             FROM banners
             WHERE is_active = 1
             ORDER BY placement, position, id'
        )->fetchAll();

        $count = 0;
        foreach ($rows as $row) {
            $image = $this->copyUploadPath($row['image'] ?? null, 'banner');
            if (! $image) {
                $this->warn('Missing banner image: '.($row['image'] ?? ''));

                continue;
            }

            Banner::create([
                'theme' => self::THEME,
                'title' => $row['title'],
                'subtitle' => $row['subtitle'] ?? null,
                'badge' => $row['badge'] ?? null,
                'image' => $image,
                'link_url' => $row['link_url'] ?: '/shop',
                'button_text' => $row['button_text'] ?? null,
                'placement' => $row['placement'] ?: 'hero',
                'style' => $row['style'] ?: 'brand',
                'position' => (int) ($row['position'] ?? 0),
                'is_active' => true,
            ]);
            $count++;
        }

        $this->info("Seeded {$count} banners.");
    }

    private function seedFeatures(PDO $source): void
    {
        $rows = $source->query(
            'SELECT icon, title, subtitle, position, is_active FROM features WHERE is_active = 1 ORDER BY position, id'
        )->fetchAll();

        if ($rows === []) {
            return;
        }

        Feature::query()->delete();
        foreach ($rows as $row) {
            Feature::create([
                'icon' => $row['icon'],
                'title' => $row['title'],
                'subtitle' => $row['subtitle'],
                'position' => (int) ($row['position'] ?? 0),
                'is_active' => true,
            ]);
        }

        $this->info('Seeded '.count($rows).' homepage features.');
    }

    private function ensurePreviewImage(): void
    {
        $destWebp = public_path('theme-previews/theme6.webp');
        $destJpg = public_path('theme-previews/theme6.jpg');
        File::ensureDirectoryExists(dirname($destWebp));

        $banner = Banner::forTheme(self::THEME)->where('placement', 'hero')->orderBy('position')->first();
        if (! $banner || ! $banner->image) {
            return;
        }

        $src = public_path(ltrim(str_replace('\\', '/', $banner->image), '/'));
        if (! is_file($src)) {
            return;
        }

        File::copy($src, $destJpg);
        File::copy($src, $destWebp);
    }

    private function syncAppearance(PDO $source): void
    {
        $rows = $source->query('SELECT `key`, `value` FROM settings')->fetchAll();
        $bag = [];
        foreach ($rows as $row) {
            $bag[$row['key']] = $row['value'];
        }

        $synced = 0;
        foreach (self::APPEARANCE_KEYS as $key) {
            if (! array_key_exists($key, $bag)) {
                continue;
            }
            Setting::put($key, $bag[$key]);
            $synced++;
        }

        // Theme 6 brand green (Shopzy uses admin_primary_color as --brand-primary).
        $brand = $bag['admin_primary_color'] ?? '#039137';
        Setting::put('theme6_primary_color', $brand);
        Setting::put(ThemeManager::footerAccentSettingKey(self::THEME), $brand);
        Setting::put(ThemeManager::footerBgSettingKey(self::THEME), '#0f172a');

        // Per-theme scrolling notice (ThemeManager::promoText prefers theme6_header_promo_text).
        ThemeManager::setPromo(
            self::THEME,
            $bag['header_promo_text'] ?? '',
            $bag['header_promo_link'] ?? '',
        );

        $logo = $this->copyUploadPath($bag['logo'] ?? null, 'branding');
        if ($logo) {
            Setting::put(ThemeManager::logoSettingKey(self::THEME), $logo);
            Setting::put('header_logo', $logo);
            Setting::put('logo', $logo);
        }

        $favicon = $this->copyUploadPath($bag['favicon'] ?? null, 'branding');
        if ($favicon) {
            Setting::put('favicon', $favicon);
        }

        $this->info("Synced {$synced} appearance settings + branding (primary {$brand}).");
    }

    private function copyUploadPath(?string $path, string $folder): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $relative = ltrim($path, '/');
        // Source files live under theme6/public/uploads/...
        $source = base_path(self::SOURCE_ROOT.'/'.$relative);
        if (! is_file($source)) {
            // Already may exist on host public/
            if (is_file(public_path($relative))) {
                // Re-home under theme6 folder for isolation
                $name = basename($relative);
                $destRel = 'uploads/theme6/'.$folder.'/'.$name;
                $destAbs = public_path($destRel);
                File::ensureDirectoryExists(dirname($destAbs));
                if (! is_file($destAbs)) {
                    File::copy(public_path($relative), $destAbs);
                }

                return $destRel;
            }

            $this->warn('Missing upload: '.$relative);

            return null;
        }

        $name = basename($relative);
        $destRel = 'uploads/theme6/'.$folder.'/'.$name;
        $destAbs = public_path($destRel);
        File::ensureDirectoryExists(dirname($destAbs));
        if (! is_file($destAbs)) {
            File::copy($source, $destAbs);
        }

        return $destRel;
    }

    private function decodeJson(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function safeSlug(string $value): string
    {
        $slug = Str::slug($value);
        if ($slug !== '') {
            return $slug;
        }

        return 'item-'.substr(md5($value), 0, 8);
    }

    private function uniqueSlug(string $table, string $slug, string $theme): string
    {
        $base = $slug;
        $i = 1;
        while (DB::table($table)->where('theme', $theme)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}

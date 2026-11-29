<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;

class ImportTheme4FromEcom7 extends Command
{
    protected $signature = 'theme4:import-ecom7
        {--fresh : Delete existing theme4 categories/products/banners first}
        {--db=ecom7 : Source MySQL database name}
        {--host=127.0.0.1}
        {--username=root}
        {--password=}';

    protected $description = 'Import ecom7 categories, products and banners as Theme 4 demo catalog';

    private const THEME = 'theme4';

    /** ecom7 banner_categories.id → local Banner::placement */
    private const BANNER_MAP = [
        1 => 'hero',
        5 => 'middle',
        9 => 'hit_deal',
        10 => 'homepage_ad',
        11 => 'homepage_ad2',
    ];

    public function handle(): int
    {
        $pdo = $this->source();
        if (! $pdo) {
            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $this->wipeTheme4();
        }

        $catMap = $this->importCategories($pdo);
        $this->importProducts($pdo, $catMap);
        $this->importBanners($pdo);

        $this->info('Theme 4 demo catalog imported from ecom7.');
        $this->line('Categories: '.Category::forTheme(self::THEME)->count());
        $this->line('Products:   '.Product::forTheme(self::THEME)->count());
        $this->line('Banners:    '.Banner::forTheme(self::THEME)->count());

        return self::SUCCESS;
    }

    private function source(): ?PDO
    {
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $this->option('host'), $this->option('db')),
                (string) $this->option('username'),
                (string) $this->option('password'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $this->info('Connected to '.$this->option('db'));

            return $pdo;
        } catch (\Throwable $e) {
            $this->error('Cannot connect to ecom7 DB: '.$e->getMessage());

            return null;
        }
    }

    private function wipeTheme4(): void
    {
        $productIds = Product::forTheme(self::THEME)->pluck('id');
        ProductImage::whereIn('product_id', $productIds)->delete();
        Product::forTheme(self::THEME)->delete();
        Category::forTheme(self::THEME)->delete();
        Banner::forTheme(self::THEME)->delete();
        $this->warn('Cleared existing theme4 catalog.');
    }

    /** @return array<int,int> ecom7 category id => local id */
    private function importCategories(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT * FROM categories WHERE status = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        $position = 0;

        foreach ($rows as $row) {
            $parentId = (int) ($row['parent_id'] ?? 0);
            $slug = $this->uniqueSlug('categories', $this->safeSlug($row['slug'] ?: $row['name']), self::THEME);
            $image = $this->copyUpload($row['image'] ?? null, 'category');
            $icon = $this->copyUpload($row['icon'] ?? null, 'category') ?: $image;

            $category = Category::create([
                'theme' => self::THEME,
                'parent_id' => ($parentId > 0 && isset($map[$parentId])) ? $map[$parentId] : null,
                'name' => $row['name'],
                'slug' => $slug,
                'image' => $image,
                'icon' => null,
                'icon_image' => $icon,
                'position' => $position++,
                'is_active' => true,
                'meta_title' => $row['meta_title'] ?? null,
                'meta_description' => $row['meta_description'] ?? null,
                'meta_keywords' => $row['meta_keyword'] ?? null,
            ]);

            $map[(int) $row['id']] = $category->id;
        }

        $this->info('Imported '.count($map).' categories.');

        return $map;
    }

    /** @param array<int,int> $catMap */
    private function importProducts(PDO $pdo, array $catMap): void
    {
        $rows = $pdo->query('SELECT * FROM products WHERE status = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $count = 0;

        foreach ($rows as $row) {
            $ecomCat = (int) ($row['category_id'] ?? 0);
            $categoryId = $catMap[$ecomCat] ?? null;
            if (! $categoryId) {
                // Attach to first theme4 category if source category missing.
                $categoryId = Category::forTheme(self::THEME)->orderBy('id')->value('id');
            }

            $old = (float) ($row['old_price'] ?? 0);
            $new = (float) ($row['new_price'] ?? 0);
            if ($old > 0 && $new > 0 && $new < $old) {
                $regular = $old;
                $sale = $new;
            } else {
                $regular = max($old, $new, 0);
                $sale = null;
            }

            $baseSlug = $this->safeSlug(($row['slug'] ?: $row['name']).'-t4');
            $slug = $this->uniqueSlug('products', $baseSlug, self::THEME);

            $product = Product::create([
                'theme' => self::THEME,
                'category_id' => $categoryId,
                'name' => $row['name'],
                'slug' => $slug,
                'sku' => $row['product_code'] ?: ('T4-'.$row['id']),
                'description' => $row['description'] ?? null,
                'regular_price' => $regular,
                'sale_price' => $sale,
                'stock_quantity' => (int) ($row['stock'] ?? 0),
                'unit' => $row['pro_unit'] ?? null,
                'is_published' => true,
                'is_featured' => (int) ($row['feature_product'] ?? 0) === 1,
                'is_best_seller' => (int) ($row['topsale'] ?? 0) === 1,
                'is_flash_sale' => (int) ($row['flashsale'] ?? 0) === 1,
                'is_free_shipping' => (int) ($row['free_delivery'] ?? 0) === 1,
                'flash_sale_position' => $count,
                'rating' => $row['ratting'] ?? 0,
                'meta_title' => $row['meta_title'] ?? null,
                'meta_description' => $row['meta_description'] ?? null,
                'meta_keywords' => $row['meta_keywords'] ?? null,
            ]);

            $images = $pdo->prepare('SELECT * FROM productimages WHERE product_id = ? ORDER BY id');
            $images->execute([(int) $row['id']]);
            $position = 0;
            $seen = [];
            foreach ($images->fetchAll(PDO::FETCH_ASSOC) as $img) {
                $src = (string) ($img['image'] ?? '');
                if ($src === '' || isset($seen[$src])) {
                    continue;
                }
                $seen[$src] = true;
                $path = $this->copyUpload($src, 'product');
                if (! $path) {
                    continue;
                }
                ProductImage::create([
                    'product_id' => $product->id,
                    'path' => $path,
                    'alt' => $product->name,
                    'is_primary' => $position === 0,
                    'position' => $position++,
                ]);
            }

            $count++;
        }

        $this->info("Imported {$count} products.");
    }

    private function importBanners(PDO $pdo): void
    {
        $rows = $pdo->query('SELECT * FROM banners WHERE status = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $count = 0;
        $position = [];

        foreach ($rows as $row) {
            $placement = self::BANNER_MAP[(int) ($row['category_id'] ?? 0)] ?? null;
            if (! $placement) {
                continue;
            }
            $image = $this->copyUpload($row['image'] ?? null, 'banner');
            if (! $image) {
                continue;
            }
            $position[$placement] = ($position[$placement] ?? 0) + 1;
            Banner::create([
                'theme' => self::THEME,
                'title' => 'Theme 4 '.Str::headline($placement),
                'image' => $image,
                'link_url' => $row['link'] && $row['link'] !== '#' ? $row['link'] : '/shop',
                'placement' => $placement,
                'position' => $position[$placement],
                'is_active' => true,
            ]);
            $count++;
        }

        $this->info("Imported {$count} banners.");
    }

    private function copyUpload(?string $dbPath, string $folder): ?string
    {
        if (! $dbPath) {
            return null;
        }

        $relative = ltrim(preg_replace('#^public/#', '', str_replace('\\', '/', $dbPath)), '/');
        $source = $this->findSourceFile($dbPath, $relative);
        if (! $source) {
            return null;
        }

        $name = basename($relative);
        $destRel = 'uploads/theme4/'.$folder.'/'.$name;
        $destAbs = public_path($destRel);
        File::ensureDirectoryExists(dirname($destAbs));
        if (! is_file($destAbs)) {
            File::copy($source, $destAbs);
        }

        return $destRel;
    }

    private function findSourceFile(string $dbPath, string $relative): ?string
    {
        $candidates = [
            base_path('ecom7/public/'.$relative),
            base_path('ecom7/'.$dbPath),
            base_path('ecom7/'.$relative),
            public_path($relative),
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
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

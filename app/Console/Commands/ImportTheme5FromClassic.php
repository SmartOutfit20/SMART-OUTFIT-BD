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

class ImportTheme5FromClassic extends Command
{
    protected $signature = 'theme5:import-classic {--fresh : Delete existing theme5 categories/products/banners first} {--append-categories : Add missing demo categories only (no wipe)}';

    protected $description = 'Seed Theme 5 demo catalog from classic-ltr (Meblya) assets';

    private const THEME = 'theme5';

    /** @var list<array{name: string, image: string}> */
    private const CATEGORIES = [
        ['name' => 'Sofas & Couches', 'image' => 'categories/category1.jpg'],
        ['name' => 'Living Room', 'image' => 'categories/category2.jpg'],
        ['name' => 'Bedroom', 'image' => 'categories/category3.jpg'],
        ['name' => 'Accent Furniture', 'image' => 'categories/category4.jpg'],
        ['name' => 'Home Office', 'image' => 'categories/category5.jpg'],
        ['name' => 'Kitchen & Dining', 'image' => 'categories/category6.jpg'],
        ['name' => 'Bathroom', 'image' => 'categories/category7.jpg'],
        ['name' => 'Mattresses', 'image' => 'categories/category8.jpg'],
        ['name' => 'Kids', 'image' => 'categories/category9.jpg'],
        ['name' => 'Outdoor', 'image' => 'categories/category10.jpg'],
        ['name' => 'Lighting', 'image' => 'categories/category11.jpg'],
        ['name' => 'Storage & Shelves', 'image' => 'categories/category12.jpg'],
    ];

    /** @var list<array{name: string, image: string, regular: float, sale: ?float, featured: bool, flash: bool, best: bool}> */
    private const PRODUCTS = [
        ['name' => 'Aluminum Chandelier', 'image' => 'products/product1-1.jpg', 'regular' => 699.00, 'sale' => 549.00, 'featured' => true, 'flash' => true, 'best' => true],
        ['name' => 'Bedside Lamp', 'image' => 'products/product2-1.jpg', 'regular' => 89.00, 'sale' => null, 'featured' => true, 'flash' => false, 'best' => false],
        ['name' => 'Wooden Closet', 'image' => 'products/product3-1.jpg', 'regular' => 1299.00, 'sale' => 1099.00, 'featured' => false, 'flash' => true, 'best' => false],
        ['name' => 'Monero Chair', 'image' => 'products/product4-1.jpg', 'regular' => 249.00, 'sale' => null, 'featured' => true, 'flash' => false, 'best' => true],
        ['name' => 'Shoe Cabinet', 'image' => 'products/product5-1.jpg', 'regular' => 399.00, 'sale' => 349.00, 'featured' => false, 'flash' => false, 'best' => false],
        ['name' => 'Stylish Armchair', 'image' => 'products/product6-1.jpg', 'regular' => 459.00, 'sale' => null, 'featured' => true, 'flash' => false, 'best' => false],
        ['name' => 'White Sofa', 'image' => 'products/product7-1.jpg', 'regular' => 1899.00, 'sale' => 1599.00, 'featured' => true, 'flash' => true, 'best' => true],
        ['name' => 'Black Leather Chair', 'image' => 'products/product8-1.jpg', 'regular' => 329.00, 'sale' => null, 'featured' => false, 'flash' => false, 'best' => true],
        ['name' => 'Magic Lamp', 'image' => 'products/product9-1.jpg', 'regular' => 119.00, 'sale' => 99.00, 'featured' => false, 'flash' => true, 'best' => false],
        ['name' => 'Meridian Day', 'image' => 'products/product10-1.jpg', 'regular' => 799.00, 'sale' => null, 'featured' => false, 'flash' => false, 'best' => false],
    ];

    /** @var list<array{image: string, title: string}> */
    private const HERO_SLIDES = [
        ['image' => 'slides/slide1.jpg', 'title' => 'Theme 5 Hero Slide 1'],
        ['image' => 'slides/slide2.jpg', 'title' => 'Theme 5 Hero Slide 2'],
        ['image' => 'slides/slide3.jpg', 'title' => 'Theme 5 Hero Slide 3'],
    ];

    public function handle(): int
    {
        if ($this->option('append-categories')) {
            $this->appendMissingCategories();

            return self::SUCCESS;
        }

        if ($this->option('fresh')) {
            $this->wipeTheme5();
        }

        $catIds = $this->seedCategories();
        $this->seedProducts($catIds);
        $this->seedHeroBanners();
        $this->seedCollectionBanners();

        $this->info('Theme 5 demo catalog imported from classic-ltr assets.');
        $this->line('Categories: '.Category::forTheme(self::THEME)->count());
        $this->line('Products:   '.Product::forTheme(self::THEME)->count());
        $this->line('Banners:    '.Banner::forTheme(self::THEME)->count());

        return self::SUCCESS;
    }

    private function wipeTheme5(): void
    {
        $productIds = Product::forTheme(self::THEME)->pluck('id');
        ProductImage::whereIn('product_id', $productIds)->delete();
        Product::forTheme(self::THEME)->delete();
        Category::forTheme(self::THEME)->delete();
        Banner::forTheme(self::THEME)->delete();
        $this->warn('Cleared existing theme5 catalog.');
    }

    /** @return list<int> */
    private function seedCategories(): array
    {
        $ids = [];
        $position = 0;

        foreach (self::CATEGORIES as $row) {
            $slug = $this->uniqueSlug('categories', $this->safeSlug($row['name']), self::THEME);
            $image = $this->copyAssetImage($row['image'], 'category');

            $category = Category::create([
                'theme' => self::THEME,
                'parent_id' => null,
                'name' => $row['name'],
                'slug' => $slug,
                'image' => $image,
                'icon' => null,
                'icon_image' => $image,
                'position' => $position++,
                'is_active' => true,
            ]);

            $ids[] = $category->id;
        }

        $this->info('Seeded '.count($ids).' categories.');

        return $ids;
    }

    /** Add classic demo categories that are not in the DB yet (keeps existing rows). */
    private function appendMissingCategories(): void
    {
        $position = (int) (Category::forTheme(self::THEME)->max('position') ?? -1) + 1;
        $added = 0;

        foreach (self::CATEGORIES as $row) {
            $slugBase = $this->safeSlug($row['name']);
            $already = Category::forTheme(self::THEME)
                ->where(function ($q) use ($row, $slugBase) {
                    $q->where('name', $row['name'])
                        ->orWhere('slug', $slugBase)
                        ->orWhere('slug', 'like', $slugBase.'-%');
                })
                ->exists();

            if ($already) {
                continue;
            }

            $image = $this->copyAssetImage($row['image'], 'category');
            Category::create([
                'theme' => self::THEME,
                'parent_id' => null,
                'name' => $row['name'],
                'slug' => $this->uniqueSlug('categories', $slugBase, self::THEME),
                'image' => $image,
                'icon' => null,
                'icon_image' => $image,
                'position' => $position++,
                'is_active' => true,
            ]);
            $added++;
        }

        $this->info("Added {$added} theme5 categories (".Category::forTheme(self::THEME)->count().' total).');
    }

    /** @param list<int> $catIds */
    private function seedProducts(array $catIds): void
    {
        if ($catIds === []) {
            return;
        }

        $count = 0;
        foreach (self::PRODUCTS as $i => $row) {
            $categoryId = $catIds[$i % count($catIds)];
            $slug = $this->uniqueSlug('products', $this->safeSlug($row['name'].'-t5'), self::THEME);
            $imagePath = $this->copyAssetImage($row['image'], 'product');

            $product = Product::create([
                'theme' => self::THEME,
                'category_id' => $categoryId,
                'name' => $row['name'],
                'slug' => $slug,
                'sku' => 'T5-'.($i + 1),
                'description' => 'Classic furniture demo item from Meblya storefront.',
                'regular_price' => $row['regular'],
                'sale_price' => $row['sale'],
                'stock_quantity' => 25,
                'is_published' => true,
                'is_featured' => $row['featured'],
                'is_best_seller' => $row['best'],
                'is_flash_sale' => $row['flash'],
                'is_free_shipping' => $i % 3 === 0,
                'flash_sale_position' => $row['flash'] ? $count : 0,
                'rating' => 4.5,
            ]);

            if ($imagePath) {
                ProductImage::create([
                    'product_id' => $product->id,
                    'path' => $imagePath,
                    'alt' => $product->name,
                    'is_primary' => true,
                    'position' => 0,
                ]);
            }

            $count++;
        }

        $this->info("Seeded {$count} products.");
    }

    private function seedHeroBanners(): void
    {
        $position = 0;
        foreach (self::HERO_SLIDES as $slide) {
            $image = $this->copyAssetImage($slide['image'], 'banner');
            if (! $image) {
                continue;
            }
            Banner::create([
                'theme' => self::THEME,
                'title' => $slide['title'],
                'image' => $image,
                'link_url' => '/shop',
                'placement' => 'hero',
                'position' => ++$position,
                'is_active' => true,
            ]);
        }

        $this->info('Seeded '.$position.' hero banners.');
    }

    private function seedCollectionBanners(): void
    {
        $rows = [
            [
                'title' => 'Sunny Wind',
                'subtitle' => 'Lorem ipsum dolor sit amet, consectetur adipiscing magna. Mauris sed coqut odio.',
                'image' => 'collections/collection1-lg.jpg',
                'placement' => 'homepage_ad',
                'position' => 1,
            ],
            [
                'title' => 'Anero Monero',
                'subtitle' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Integer in feugiat lorem.',
                'image' => 'collections/collection2-lg.jpg',
                'placement' => 'homepage_ad2',
                'position' => 1,
            ],
        ];

        $count = 0;
        foreach ($rows as $row) {
            $image = $this->copyAssetImage($row['image'], 'banner');
            if (! $image) {
                continue;
            }
            $payload = [
                'theme' => self::THEME,
                'title' => $row['title'],
                'image' => $image,
                'link_url' => '/shop',
                'placement' => $row['placement'],
                'position' => $row['position'],
                'is_active' => true,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('banners', 'subtitle')) {
                $payload['subtitle'] = $row['subtitle'];
            }
            Banner::create($payload);
            $count++;
        }

        $this->info("Seeded {$count} collection banners.");
    }

    private function copyAssetImage(string $assetRelative, string $folder): ?string
    {
        $assetRelative = ltrim(str_replace('\\', '/', $assetRelative), '/');
        $source = public_path('assets/theme5/images/'.$assetRelative);
        if (! is_file($source)) {
            $this->warn('Missing asset: '.$assetRelative);

            return null;
        }

        $name = basename($assetRelative);
        $destRel = 'uploads/theme5/'.$folder.'/'.$name;
        $destAbs = public_path($destRel);
        File::ensureDirectoryExists(dirname($destAbs));
        if (! is_file($destAbs)) {
            File::copy($source, $destAbs);
        }

        return $destRel;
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

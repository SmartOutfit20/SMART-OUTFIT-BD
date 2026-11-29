<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('theme')->default('theme1')->index()->after('id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('theme')->default('theme1')->index()->after('id');
        });

        Schema::table('banners', function (Blueprint $table) {
            $table->string('theme')->default('theme1')->index()->after('id');
        });

        $this->copyCatalog('demo', 'demo');
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('theme'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('theme'));
        Schema::table('banners', fn (Blueprint $table) => $table->dropColumn('theme'));
    }

    private function copyCatalog(string $theme, string $suffix): void
    {
        $uniqueSlug = function (string $table, string $base) use ($suffix): string {
            $slug = substr($base, 0, 240) . '-' . $suffix;
            $i = 1;
            while (DB::table($table)->where('slug', $slug)->exists()) {
                $slug = substr($base, 0, 230) . '-' . $suffix . '-' . $i++;
            }

            return $slug;
        };

        $categoryMap = [];
        $theme1Categories = DB::table('categories')->where('theme', 'theme1')
            ->orderByRaw('parent_id IS NULL DESC')->orderBy('position')->orderBy('id')->get();

        foreach ($theme1Categories as $category) {
            $attrs = (array) $category;
            unset($attrs['id'], $attrs['theme'], $attrs['slug'], $attrs['parent_id']);
            $attrs['slug'] = $uniqueSlug('categories', $category->slug);
            $attrs['theme'] = $theme;
            $attrs['parent_id'] = $categoryMap[$category->parent_id] ?? null;
            $attrs['created_at'] = now();
            $attrs['updated_at'] = now();

            $categoryMap[$category->id] = DB::table('categories')->insertGetId($attrs);
        }

        $productMap = [];
        $theme1Products = DB::table('products')->where('theme', 'theme1')->orderBy('id')->get();

        foreach ($theme1Products as $product) {
            $attrs = (array) $product;
            unset($attrs['id'], $attrs['theme'], $attrs['slug'], $attrs['category_id']);
            $attrs['slug'] = $uniqueSlug('products', $product->slug);
            $attrs['theme'] = $theme;
            $attrs['category_id'] = $categoryMap[$product->category_id] ?? $product->category_id;
            $attrs['created_at'] = now();
            $attrs['updated_at'] = now();

            $newProductId = DB::table('products')->insertGetId($attrs);
            $productMap[$product->id] = $newProductId;

            foreach (['product_images', 'product_variants'] as $childTable) {
                foreach (DB::table($childTable)->where('product_id', $product->id)->get() as $child) {
                    $childAttrs = (array) $child;
                    unset($childAttrs['id']);
                    $childAttrs['product_id'] = $newProductId;
                    DB::table($childTable)->insert($childAttrs);
                }
            }
        }

        foreach (DB::table('banners')->where('theme', 'theme1')->orderBy('id')->get() as $banner) {
            $attrs = (array) $banner;
            unset($attrs['id'], $attrs['theme']);
            $attrs['theme'] = $theme;
            $attrs['created_at'] = now();
            $attrs['updated_at'] = now();

            DB::table('banners')->insert($attrs);
        }
    }
};

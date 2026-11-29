<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class NormalizeProductSlugs extends Command
{
    protected $signature = 'products:normalize-slugs {--dry-run : Preview changes without saving}';

    protected $description = 'Strip trailing numeric IDs from product slugs so storefront URLs use clean slugs only.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $updated = 0;
        $skipped = 0;

        Product::query()->orderBy('id')->chunkById(100, function ($products) use ($dry, &$updated, &$skipped) {
            foreach ($products as $product) {
                $current = trim((string) $product->slug);
                $desired = $this->desiredSlug($product);

                if ($desired === '' || $desired === $current) {
                    $skipped++;
                    continue;
                }

                $unique = $this->uniqueSlug($desired, (int) $product->id);

                $this->line(sprintf(
                    '%s #%d  %s  →  %s',
                    $dry ? '[dry]' : '[fix]',
                    $product->id,
                    $current,
                    $unique
                ));

                if (! $dry) {
                    $product->forceFill(['slug' => $unique])->save();
                }

                $updated++;
            }
        });

        $this->info(($dry ? 'Would update' : 'Updated').": {$updated}; unchanged: {$skipped}");

        return self::SUCCESS;
    }

    private function desiredSlug(Product $product): string
    {
        $current = trim((string) $product->slug);
        $fromName = Str::slug((string) $product->name) ?: '';

        // Import leftovers like "258-t4-258" — rebuild from the product name.
        if ($current !== '' && preg_match('/^\d+-t\d+-\d+$/', $current)) {
            return $fromName !== '' ? $fromName : 'product-'.$product->id;
        }

        // Strip a trailing -{digits} source ID, keep the rest of the slug intact.
        if ($current !== '' && preg_match('/^(.*)-\d+$/u', $current, $match)) {
            $withoutId = trim($match[1], '-');
            if ($withoutId !== '') {
                return $withoutId;
            }
        }

        if ($current === '' && $fromName !== '') {
            return $fromName;
        }

        return $current;
    }

    private function uniqueSlug(string $base, int $ignoreId): string
    {
        $base = trim($base);
        if ($base === '') {
            $base = Str::random(8);
        }

        $base = mb_substr($base, 0, 160);
        $slug = $base;
        $i = 2;

        while (
            Product::query()
                ->where('slug', $slug)
                ->where('id', '!=', $ignoreId)
                ->exists()
        ) {
            $slug = mb_substr($base, 0, 150).'-'.$i;
            $i++;
        }

        return $slug;
    }
}

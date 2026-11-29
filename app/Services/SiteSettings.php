<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\PublicUploader;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Key/value site settings (name, logos, favicon, currency) with a cache layer.
 * Uploaded files live on the "branding" disk (public/uploads/branding).
 */
class SiteSettings
{
    public const CACHE_KEY = 'site.settings';

    /** Settings that hold an uploaded file path (theme logos are appended dynamically). */
    public const FILE_KEYS = ['header_logo', 'footer_logo', 'favicon'];

    /** @return list<string> */
    public static function fileKeys(): array
    {
        return array_values(array_unique([
            ...self::FILE_KEYS,
            ...\App\Support\ThemeManager::logoSettingKeys(),
        ]));
    }

    /** @return array<string, string|null> */
    public function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => Setting::query()->pluck('value', 'key')->all());
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    /** @param array<string, string|null> $values */
    public function set(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        Cache::forget(self::CACHE_KEY);
        Setting::forgetCache();
    }

    public function disk(): Filesystem
    {
        return Storage::disk('branding');
    }

    /** Longest side (px) kept per setting; favicons never need to be large. */
    private const MAX_SIDE = ['favicon' => 256];

    /**
     * Convert an uploaded image to WebP (max ~200 KB, best quality that fits), store it for `$key`
     * and delete the previous file. Returns the new file name.
     */
    public function storeFile(string $key, UploadedFile $file): string
    {
        $contents = app(ImageOptimizer::class)->toWebp($file, 200 * 1024, self::MAX_SIDE[$key] ?? 1600);
        $name = Str::slug(str_replace('_', '-', $key)).'-'.Str::lower(Str::random(12)).'.webp';

        $this->deleteFile($key);
        $this->disk()->put($name, $contents);

        return $name;
    }

    public function deleteFile(string $key): void
    {
        $current = $this->get($key);

        if ($current && $this->disk()->exists($current)) {
            $this->disk()->delete($current);
        }
    }

    /**
     * Copy an image that already lives in the media library into the branding disk,
     * so the setting keeps its bare-filename convention. Returns the new file name.
     */
    public function adoptMedia(string $key, string $relative): ?string
    {
        $relative = ltrim($relative, '/');
        if (! str_starts_with($relative, 'uploads/')) {
            return null;
        }

        $source = public_path($relative);
        if (! is_file($source)) {
            return null;
        }

        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp'], true)) {
            return null;
        }

        [$binary, $storedExt] = PublicUploader::optimizeImage(
            (string) file_get_contents($source),
            $ext,
            $key,
            self::MAX_SIDE[$key] ?? 1600,
        );

        $name = Str::slug(str_replace('_', '-', $key)).'-'.Str::lower(Str::random(12)).'.'.$storedExt;
        $this->deleteFile($key);

        return $this->disk()->put($name, $binary) ? $name : null;
    }

    public function url(?string $file): ?string
    {
        return $file ? $this->disk()->url($file) : null;
    }

    /** @return array{code: string, name: string, symbol: string, decimals: int} */
    public function currency(): array
    {
        $list = config('currencies.list');
        $code = $this->get('currency');
        $code = isset($list[$code]) ? $code : config('currencies.default');

        return ['code' => $code, ...$list[$code]];
    }

    /** Text on the left of the footer; defaults to a copyright line. `{year}` = current year. */
    public function footerCreditLeft(): string
    {
        return str_replace('{year}', date('Y'), trim((string) $this->get('footer_credit_left')) ?: $this->defaultFooterCreditLeft());
    }

    public function defaultFooterCreditLeft(): string
    {
        $name = $this->get('site_name') ?: config('app.name');

        return '© {year} '.$name.'. All rights reserved by '.$name.'.';
    }

    public const THEMES = ['light', 'dark', 'system'];

    /** Default colour theme (browsers can still override it with the top-bar toggle). */
    public function theme(): string
    {
        $theme = $this->get('theme');

        return in_array($theme, self::THEMES, true) ? $theme : 'system';
    }

    /** Default admin language (browsers can still override it with the language menu). */
    public function locale(): string
    {
        $locale = $this->get('admin_locale');
        $list = config('locales.list');

        return is_string($locale) && isset($list[$locale]) ? $locale : config('locales.default', 'en');
    }

    /** Default storefront language (visitors can still override it with the header switcher). */
    public function storefrontLocale(): string
    {
        $locale = $this->get('storefront_locale');
        $list = config('locales.list');

        return is_string($locale) && isset($list[$locale]) ? $locale : config('locales.default', 'en');
    }

    /** Everything the front-end needs (shared with every Inertia page and the Blade root view). */
    public function payload(): array
    {
        return [
            'site_name' => $this->get('site_name') ?: config('app.name'),
            'header_logo_url' => $this->url($this->get('header_logo')),
            'footer_logo_url' => $this->url($this->get('footer_logo')),
            'footer_credit_left' => $this->footerCreditLeft(),
            // The client renders its localized default line when no custom text is saved.
            'footer_credit_is_default' => trim((string) $this->get('footer_credit_left')) === '',
            'favicon_url' => favicon_url(),
            'currency' => $this->currency(),
            'theme' => $this->theme(),
            'admin_locale' => $this->locale(),
            'storefront_locale' => $this->storefrontLocale(),
        ];
    }
}

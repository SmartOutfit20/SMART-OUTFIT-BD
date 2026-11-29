<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Registry of installable storefront frontends. Each theme owns its own
 * Inertia entry (React/Vue) and root Blade view; URLs and controllers are shared.
 */
class ThemeManager
{
    public const SETTING_KEY = 'frontend_theme';

    public const DEFAULT_THEME = 'theme1';

    public const PREVIEW_SESSION_KEY = 'storefront_theme_preview';

    public const FEATURE_BRANDS = 'brands';

    public const FEATURE_MULTI_VENDOR = 'multi_vendor';

    /** Request-scoped override used by /preview/{theme} demos (does not change the live setting). */
    protected static ?string $forcedKey = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'theme1' => [
                'key' => 'theme1',
                'name' => 'Theme 1',
                'tagline' => 'Modern Storefront',
                'description' => 'The complete Vue storefront: hero banners, category navigation, flash sale, product pages, cart drawer and a fast checkout.',
                'version' => '1.0.0',
                'root_view' => 'themes.theme1.app',
                'preview' => '/theme-previews/theme1.webp',
                'color_setting' => 'storefront_primary_color',
                'color_default' => '#1d1b1b',
                'colors' => ['#f15a24', '#0a2a22', '#fbbf24'],
                'features' => ['Vue 3 + Inertia', 'Cart drawer & quick checkout', 'Landing pages', 'Mobile-first navigation'],
            ],
            'theme2' => [
                'key' => 'theme2',
                'name' => 'Theme 2',
                'tagline' => 'Super Ecommerce Storefront',
                'description' => 'The Super Ecommerce layout: scrolling notice, hero slider, flash sale with countdown and stock progress, hot deals, category-wise product rows, brand wall, mini-cart dropdown and mobile bottom navigation.',
                'version' => '1.0.0',
                'root_view' => 'themes.theme2.app',
                'preview' => '/theme-previews/theme2.webp',
                'colors' => ['#df2d4d', '#1a1a1a', '#fbbf24'],
                'color_setting' => 'theme2_primary_color',
                'color_default' => '#df2d4d',
                'features' => ['Vue 3 + Inertia', 'Flash sale & hot deal countdowns', 'Mini-cart dropdown', 'Mobile-first bottom nav'],
            ],
            'theme3' => [
                'key' => 'theme3',
                'name' => 'Theme 3',
                'tagline' => 'Category Slider Storefront',
                'description' => 'Vue storefront with a top category slider, promo banners, flash sale, hot deals, category product rows and a mobile bottom navigation.',
                'version' => '1.0.0',
                'root_view' => 'themes.theme3.app',
                'preview' => '/theme-previews/theme3.webp',
                'colors' => ['#df2d4d', '#222222', '#198754'],
                'color_setting' => 'theme3_primary_color',
                'color_default' => '#df2d4d',
                'features' => ['Vue 3 + Inertia', 'Top category slider', 'Category promo banners', 'Flash sale & hot deals'],
            ],
            'theme4' => [
                'key' => 'theme4',
                'name' => 'Theme 4',
                'tagline' => 'Super Ecommerce (ecom7)',
                'description' => 'ecom7 Super Ecommerce frontend: left category sidebar with hero slider, trust strip, flash sale, hot deals, category rows and mobile-first navigation. Own categories, products and banners.',
                'version' => '1.0.0',
                'root_view' => 'themes.theme4.app',
                'preview' => '/theme-previews/theme4.webp',
                'colors' => ['#fd5001', '#df2d4d', '#1a1a1a'],
                'color_setting' => 'theme4_primary_color',
                'color_default' => '#fd5001',
                'features' => ['Vue 3 + Inertia', 'Category sidebar + hero slider', 'Flash sale & hot deals', 'Separate demo catalog from ecom7'],
            ],
            'theme5' => [
                'key' => 'theme5',
                'name' => 'Theme 5',
                'tagline' => 'Classic LTR (Meblya)',
                'description' => 'Classic furniture storefront (Meblya LTR): category megamenu, hero slider, product grids and furniture-focused catalog. Own categories, products and banners.',
                'version' => '1.0.0',
                'root_view' => 'themes.theme5.app',
                'preview' => '/theme-previews/theme5.webp',
                'colors' => ['#f26924', '#333333', '#f5f5f5'],
                'color_setting' => 'theme5_primary_color',
                'color_default' => '#f26924',
                'features' => ['Vue Inertia', 'Classic furniture storefront', 'Separate demo catalog'],
            ],
            'theme6' => [
                'key' => 'theme6',
                'name' => 'Theme 6',
                'tagline' => 'Shopzy Marketplace',
                'description' => 'Modern marketplace storefront (Shopzy/Projoss): Inter Tight, green brand accents, hero slider, flash/trending/best-seller grids, cart drawer and mobile bottom nav. Fully dynamic catalog.',
                'version' => '1.0.0',
                'root_view' => 'themes.theme6.app',
                'preview' => '/theme-previews/theme6.webp',
                'colors' => ['#039137', '#0A2A22', '#16a34a'],
                'color_setting' => 'theme6_primary_color',
                'color_default' => '#039137',
                'features' => ['React + Inertia', 'Marketplace layout', 'Dynamic catalog & banners'],
            ],
        ];
    }

    /** Theme picklist for admin forms (list-shaped so Inertia serializes it as an array). */
    public static function options(): array
    {
        return array_values(array_map(
            fn ($t) => ['key' => $t['key'], 'name' => $t['name']],
            self::all()
        ));
    }

    /**
     * Admin catalog filter. "all" shows every theme. A missing or unknown
     * value falls back to the storefront that customers currently see.
     */
    public static function filterKey(mixed $requested): ?string
    {
        if ($requested === 'all') {
            return null;
        }

        if (! is_string($requested) || $requested === '' || ! array_key_exists($requested, self::all())) {
            return self::activeKey();
        }

        return $requested;
    }

    /** The theme customers see on `/` when no preview session is active. */
    public static function liveKey(): string
    {
        $key = (string) Setting::get(self::SETTING_KEY, self::DEFAULT_THEME);

        return array_key_exists($key, self::all()) ? $key : self::DEFAULT_THEME;
    }

    /**
     * Theme used for the current request (preview override wins over the live setting).
     */
    public static function activeKey(): string
    {
        if (self::$forcedKey !== null && array_key_exists(self::$forcedKey, self::all())) {
            return self::$forcedKey;
        }

        return self::liveKey();
    }

    public static function force(?string $key): void
    {
        self::$forcedKey = ($key !== null && array_key_exists($key, self::all())) ? $key : null;
    }

    public static function forcedKey(): ?string
    {
        return self::$forcedKey;
    }

    public static function isPreviewing(): bool
    {
        return self::$forcedKey !== null;
    }

    /** Apex host from APP_URL (e.g. localhost, shop.com) — demos use {theme}.{apex}. */
    public static function apexHost(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $host = strtolower(trim($host, '[]'));

        return preg_replace('/^www\./i', '', $host) ?: 'localhost';
    }

    /** Detect a theme forced by subdomain, e.g. theme2.localhost → theme2. */
    public static function themeFromHost(?string $host): ?string
    {
        $host = strtolower(trim((string) $host, '[]'));
        if ($host === '') {
            return null;
        }

        $apex = self::apexHost();

        foreach (array_keys(self::all()) as $key) {
            if ($host === strtolower($key).'.'.$apex) {
                return $key;
            }
        }

        return null;
    }

    /** Live storefront URL (main domain — active theme from admin). */
    public static function liveUrl(string $path = '/'): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }

    /** path = /preview/theme1 (default); subdomain = theme1.domain if STOREFRONT_DEMO_LINKS=subdomain */
    public static function demoLinkStyle(): string
    {
        $style = strtolower(trim((string) env('STOREFRONT_DEMO_LINKS', 'path')));

        return in_array($style, ['path', 'subdomain'], true) ? $style : 'path';
    }

    public static function usesPathDemoLinks(): bool
    {
        return self::demoLinkStyle() === 'path';
    }

    /** Separate demo URL per theme: https://yourdomain.com/preview/theme1 */
    public static function demoUrl(string $themeKey, string $path = '/'): string
    {
        if (! array_key_exists($themeKey, self::all())) {
            return self::liveUrl($path);
        }

        if (self::demoLinkStyle() === 'subdomain') {
            return self::demoSubdomainUrl($themeKey, $path);
        }

        return self::liveUrl('/preview/'.$themeKey);
    }

    /** theme1.shop.com — each theme its own host (needs DNS / cPanel subdomain or wildcard). */
    public static function demoSubdomainUrl(string $themeKey, string $path = '/'): string
    {
        if (! array_key_exists($themeKey, self::all())) {
            return self::liveUrl($path);
        }

        $parts = parse_url((string) config('app.url')) ?: [];
        $scheme = $parts['scheme'] ?? 'http';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $basePath = rtrim($parts['path'] ?? '', '/');
        $suffix = $path === '/' ? '' : '/'.ltrim($path, '/');

        return $scheme.'://'.$themeKey.'.'.self::apexHost().$port.$basePath.$suffix;
    }

    /** Public URL for admin theme card thumbnail (webp/png/jpg under theme-previews, then fallbacks). */
    public static function previewUrl(string $themeKey): string
    {
        $candidates = [
            "theme-previews/{$themeKey}.webp",
            "theme-previews/{$themeKey}.jpg",
            "theme-previews/{$themeKey}.jpeg",
            "theme-previews/{$themeKey}.png",
        ];

        foreach ($candidates as $relative) {
            $full = public_path($relative);
            if (is_file($full)) {
                // Bust browser cache when the preview file is replaced.
                return '/'.$relative.'?v='.filemtime($full);
            }
        }

        $fallbacks = [
            'theme1' => 'frontEnd/images/banner.png',
            'theme2' => 'assets/theme2/images/banner-1.jpeg',
            'theme3' => 'assets/theme4/images/banner-1.jpeg',
            'theme4' => 'uploads/theme4/banner/1790706765-6abc044db2efe-1.webp',
            'theme5' => 'uploads/theme5/banner/slide1.jpg',
            'theme6' => 'theme-previews/theme6.webp',
        ];

        $relative = $fallbacks[$themeKey] ?? null;
        if ($relative && is_file(public_path($relative))) {
            return '/'.$relative.'?v='.filemtime(public_path($relative));
        }

        $configured = self::all()[$themeKey]['preview'] ?? null;

        return is_string($configured) ? $configured : '/images/no-image.png';
    }

    /** Setting key that stores a per-theme storefront logo (falls back to header_logo). */
    public static function logoSettingKey(string $themeKey): string
    {
        return $themeKey.'_logo';
    }

    /** @return list<string> */
    public static function logoSettingKeys(): array
    {
        return array_map(fn (string $key) => self::logoSettingKey($key), array_keys(self::all()));
    }

    /** @return array<string, mixed> */
    public static function active(): array
    {
        return self::all()[self::activeKey()];
    }

    public static function rootView(): string
    {
        return self::active()['root_view'];
    }

    /** Resolve a Blade view inside the active theme, falling back to the shared view. */
    public static function view(string $name, array $data = [])
    {
        $themeView = 'themes.' . self::activeKey() . '.' . $name;

        return view(view()->exists($themeView) ? $themeView : $name, $data);
    }

    public const UI_SCALE_DEFAULT = 100;

    public const UI_SCALE_MIN = 85;

    public const UI_SCALE_MAX = 125;

    public static function featureSettingKey(string $themeKey, string $feature): string
    {
        return $themeKey.'_storefront_'.$feature.'_enabled';
    }

    public static function uiScaleSettingKey(string $themeKey): string
    {
        return $themeKey.'_ui_scale';
    }

    /** Storefront UI scale percent for a theme (85–125, default 100). */
    public static function uiScale(?string $themeKey = null): int
    {
        $themeKey = $themeKey ?? self::activeKey();
        if (! array_key_exists($themeKey, self::all())) {
            return self::UI_SCALE_DEFAULT;
        }

        $raw = (int) Setting::get(self::uiScaleSettingKey($themeKey), self::UI_SCALE_DEFAULT);
        if ($raw < self::UI_SCALE_MIN || $raw > self::UI_SCALE_MAX) {
            return self::UI_SCALE_DEFAULT;
        }

        return $raw;
    }

    public static function setUiScale(string $themeKey, int $scale): void
    {
        if (! array_key_exists($themeKey, self::all())) {
            return;
        }

        $scale = max(self::UI_SCALE_MIN, min(self::UI_SCALE_MAX, $scale));
        // Snap to 5% steps so the admin slider stays tidy.
        $scale = (int) (round($scale / 5) * 5);

        Setting::put(self::uiScaleSettingKey($themeKey), (string) $scale);
    }

    /**
     * @return array<string, int>
     */
    public static function allUiScales(): array
    {
        $out = [];
        foreach (array_keys(self::all()) as $key) {
            $out[$key] = self::uiScale($key);
        }

        return $out;
    }

    public static function footerBgSettingKey(string $themeKey): string
    {
        return $themeKey.'_footer_bg_color';
    }

    public static function footerAccentSettingKey(string $themeKey): string
    {
        return $themeKey.'_footer_accent_color';
    }

    /** Default footer background when a theme has never been customized. */
    public static function footerBgDefault(string $themeKey): string
    {
        return match ($themeKey) {
            'theme1' => '#2c2b2b',
            'theme2' => '#1a1a1a',
            'theme3' => '#222222',
            'theme4' => '#111111',
            'theme5' => '#333333',
            'theme6' => '#0f172a',
            default => '#222222',
        };
    }

    public static function footerAccentDefault(string $themeKey): string
    {
        return match ($themeKey) {
            'theme1' => '#f26924',
            'theme5' => '#f26924',
            'theme6' => '#039137',
            default => ThemeColors::normalizeHex(
                (self::all()[$themeKey]['color_default'] ?? null),
                '#9e0078',
            ),
        };
    }

    /**
     * Move legacy global footer_*_color into the live theme's per-theme keys once,
     * so older installs keep their look while every theme stays independent.
     */
    public static function migrateLegacyFooterColors(): void
    {
        $live = self::liveKey();
        $bgKey = self::footerBgSettingKey($live);
        $accentKey = self::footerAccentSettingKey($live);

        if (ThemeColors::normalizeHex(Setting::get($bgKey, ''), '') === '') {
            $global = ThemeColors::normalizeHex(Setting::get('footer_bg_color', ''), '');
            if ($global !== '') {
                Setting::put($bgKey, $global);
            }
        }

        if (ThemeColors::normalizeHex(Setting::get($accentKey, ''), '') === '') {
            $global = ThemeColors::normalizeHex(Setting::get('footer_accent_color', ''), '');
            if ($global !== '') {
                Setting::put($accentKey, $global);
            }
        }
    }

    /** Per-theme footer background (theme-specific setting, else that theme's default). */
    public static function footerBg(?string $themeKey = null): string
    {
        $themeKey = $themeKey ?? self::activeKey();
        if (! array_key_exists($themeKey, self::all())) {
            return self::footerBgDefault(self::DEFAULT_THEME);
        }

        $specific = ThemeColors::normalizeHex(
            Setting::get(self::footerBgSettingKey($themeKey), ''),
            '',
        );

        return $specific !== '' ? $specific : self::footerBgDefault($themeKey);
    }

    public static function footerAccent(?string $themeKey = null): string
    {
        $themeKey = $themeKey ?? self::activeKey();
        if (! array_key_exists($themeKey, self::all())) {
            return self::footerAccentDefault(self::DEFAULT_THEME);
        }

        $specific = ThemeColors::normalizeHex(
            Setting::get(self::footerAccentSettingKey($themeKey), ''),
            '',
        );

        return $specific !== '' ? $specific : self::footerAccentDefault($themeKey);
    }

    public static function setFooterColors(string $themeKey, ?string $bg, ?string $accent): void
    {
        if (! array_key_exists($themeKey, self::all())) {
            return;
        }

        if ($bg !== null && $bg !== '') {
            Setting::put(self::footerBgSettingKey($themeKey), ThemeColors::normalizeHex($bg, self::footerBgDefault($themeKey)));
        }
        if ($accent !== null && $accent !== '') {
            Setting::put(self::footerAccentSettingKey($themeKey), ThemeColors::normalizeHex($accent, self::footerAccentDefault($themeKey)));
        }
    }

    /**
     * @return array<string, array{bg: string, accent: string}>
     */
    public static function allFooterColors(): array
    {
        $out = [];
        foreach (array_keys(self::all()) as $key) {
            $out[$key] = [
                'bg' => self::footerBg($key),
                'accent' => self::footerAccent($key),
            ];
        }

        return $out;
    }

    public static function promoTextSettingKey(string $themeKey): string
    {
        return $themeKey.'_header_promo_text';
    }

    public static function promoLinkSettingKey(string $themeKey): string
    {
        return $themeKey.'_header_promo_link';
    }

    /** Scrolling notice text for a theme (falls back to global header_promo_text). */
    public static function promoText(?string $themeKey = null): string
    {
        $themeKey = $themeKey ?? self::activeKey();
        if (array_key_exists($themeKey, self::all())) {
            $specific = trim((string) Setting::get(self::promoTextSettingKey($themeKey), ''));
            if ($specific !== '') {
                return $specific;
            }
        }

        return trim((string) Setting::get('header_promo_text', ''));
    }

    public static function promoLink(?string $themeKey = null): string
    {
        $themeKey = $themeKey ?? self::activeKey();
        if (array_key_exists($themeKey, self::all())) {
            $specific = trim((string) Setting::get(self::promoLinkSettingKey($themeKey), ''));
            if ($specific !== '') {
                return $specific;
            }
        }

        return trim((string) Setting::get('header_promo_link', ''));
    }

    public static function setPromo(string $themeKey, ?string $text, ?string $link): void
    {
        if (! array_key_exists($themeKey, self::all())) {
            return;
        }

        Setting::put(self::promoTextSettingKey($themeKey), trim((string) $text));
        Setting::put(self::promoLinkSettingKey($themeKey), trim((string) $link));
    }

    /**
     * @return array<string, array{text: string, link: string}>
     */
    public static function allPromoSettings(): array
    {
        $out = [];
        foreach (array_keys(self::all()) as $key) {
            $out[$key] = [
                'text' => self::promoText($key),
                'link' => self::promoLink($key),
            ];
        }

        return $out;
    }

    /** Whether a storefront module is on for the given theme (defaults to on). */
    public static function featureEnabled(string $feature, ?string $themeKey = null): bool
    {
        $themeKey = $themeKey ?? self::activeKey();
        if (! array_key_exists($themeKey, self::all())) {
            return true;
        }

        $value = Setting::get(self::featureSettingKey($themeKey, $feature), '1');

        return $value !== '0' && $value !== 0 && $value !== false;
    }

    public static function setFeatureEnabled(string $themeKey, string $feature, bool $enabled): void
    {
        if (! array_key_exists($themeKey, self::all())) {
            return;
        }

        Setting::put(self::featureSettingKey($themeKey, $feature), $enabled ? '1' : '0');
    }

    /**
     * @return array{brands: bool, multiVendor: bool}
     */
    public static function featuresFor(?string $themeKey = null): array
    {
        return [
            'brands'      => self::featureEnabled(self::FEATURE_BRANDS, $themeKey),
            'multiVendor' => self::featureEnabled(self::FEATURE_MULTI_VENDOR, $themeKey),
        ];
    }

    /**
     * @return array<string, array{brands: bool, multiVendor: bool}>
     */
    public static function allFeatureSettings(): array
    {
        $out = [];
        foreach (array_keys(self::all()) as $key) {
            $out[$key] = self::featuresFor($key);
        }

        return $out;
    }
}

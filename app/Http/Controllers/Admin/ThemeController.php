<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\SiteSettings;
use App\Support\MediaLibrary;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ThemeController extends Controller
{
    public function index(SiteSettings $site)
    {
        $themes = collect(ThemeManager::all())
            ->map(function (array $theme) use ($site) {
                $logoKey = ThemeManager::logoSettingKey($theme['key']);

                return [
                    ...$theme,
                    'logo_url' => $site->url($site->get($logoKey)),
                    'demo_url' => ThemeManager::demoUrl($theme['key']),
                    'preview' => ThemeManager::previewUrl($theme['key']),
                ];
            })
            ->values()
            ->all();

        ThemeManager::migrateLegacyFooterColors();

        return Inertia::render('Admin/ThemeSettings', [
            'themes' => $themes,
            'activeTheme' => ThemeManager::liveKey(),
            'themeColors' => collect(ThemeManager::all())
                ->filter(fn ($t) => ! empty($t['color_setting']))
                ->mapWithKeys(fn ($t, $key) => [$key => (string) Setting::get($t['color_setting'], $t['color_default'] ?? '#df2d4d')])
                ->all(),
            'globalLogoUrl' => $site->url($site->get('header_logo')),
            'storefrontMeta' => [
                'live_url' => ThemeManager::liveUrl('/'),
                'apex_host' => ThemeManager::apexHost(),
                'theme_count' => count(ThemeManager::all()),
            ],
            'themeFeatures' => ThemeManager::allFeatureSettings(),
            'themeScales' => ThemeManager::allUiScales(),
            'scaleLimits' => [
                'min' => ThemeManager::UI_SCALE_MIN,
                'max' => ThemeManager::UI_SCALE_MAX,
                'default' => ThemeManager::UI_SCALE_DEFAULT,
            ],
            'themePromos' => ThemeManager::allPromoSettings(),
            'themeFooters' => ThemeManager::allFooterColors(),
        ]);
    }

    public function update(Request $request, SiteSettings $site)
    {
        $themeKeys = array_keys(ThemeManager::all());

        $data = $request->validate([
            'theme' => ['required', 'string', Rule::in($themeKeys)],
            'colors' => ['nullable', 'array'],
            'colors.*' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
            'color_theme' => ['nullable', 'string', Rule::in($themeKeys)],
            'scale_theme' => ['nullable', 'string', Rule::in($themeKeys)],
            'ui_scale' => ['nullable', 'integer', 'min:'.ThemeManager::UI_SCALE_MIN, 'max:'.ThemeManager::UI_SCALE_MAX],
            'promo_theme' => ['nullable', 'string', Rule::in($themeKeys)],
            'promo_text' => ['nullable', 'string', 'max:300'],
            'promo_link' => ['nullable', 'string', 'max:255'],
            'footer_theme' => ['nullable', 'string', Rule::in($themeKeys)],
            'footer_bg_color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
            'footer_accent_color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
            'logo_theme' => ['nullable', 'string', Rule::in($themeKeys)],
            'logo_file' => ['nullable', 'file', 'mimes:png,jpg,jpeg,svg,webp', 'max:4096'],
            'logo_media' => ['nullable', 'string', 'max:1000'],
            'remove_logo' => ['nullable', 'boolean'],
            'feature_theme' => ['nullable', 'string', Rule::in($themeKeys)],
            'brands_enabled' => ['nullable', 'boolean'],
            'multi_vendor_enabled' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['feature_theme'])) {
            ThemeManager::setFeatureEnabled(
                $data['feature_theme'],
                ThemeManager::FEATURE_BRANDS,
                $request->boolean('brands_enabled'),
            );
            ThemeManager::setFeatureEnabled(
                $data['feature_theme'],
                ThemeManager::FEATURE_MULTI_VENDOR,
                $request->boolean('multi_vendor_enabled'),
            );

            return back()->with('success', 'Storefront options updated for '.(ThemeManager::all()[$data['feature_theme']]['name'] ?? $data['feature_theme']).'.');
        }

        if (! empty($data['scale_theme']) && array_key_exists('ui_scale', $data) && $data['ui_scale'] !== null) {
            ThemeManager::setUiScale($data['scale_theme'], (int) $data['ui_scale']);

            return back()->with('success', 'UI scale updated for '.(ThemeManager::all()[$data['scale_theme']]['name'] ?? $data['scale_theme']).'.');
        }

        if (! empty($data['promo_theme'])) {
            ThemeManager::setPromo(
                $data['promo_theme'],
                $data['promo_text'] ?? '',
                $data['promo_link'] ?? '',
            );

            return back()->with('success', 'Scrolling text updated for '.(ThemeManager::all()[$data['promo_theme']]['name'] ?? $data['promo_theme']).'.');
        }

        if (! empty($data['footer_theme'])) {
            ThemeManager::setFooterColors(
                $data['footer_theme'],
                $data['footer_bg_color'] ?? null,
                $data['footer_accent_color'] ?? null,
            );

            return back()->with('success', 'Footer colors updated for '.(ThemeManager::all()[$data['footer_theme']]['name'] ?? $data['footer_theme']).'.');
        }

        if (! empty($data['color_theme']) && ! empty($data['colors'])) {
            foreach ($data['colors'] as $themeKey => $color) {
                $theme = ThemeManager::all()[$themeKey] ?? null;
                if ($theme && ! empty($theme['color_setting']) && is_string($color) && $color !== '') {
                    Setting::put($theme['color_setting'], '#'.ltrim($color, '#'));
                }
            }

            return back()->with('success', 'Primary color updated for '.(ThemeManager::all()[$data['color_theme']]['name'] ?? $data['color_theme']).'.');
        }

        if (! empty($data['logo_theme'])) {
            $this->handleThemeLogo($request, $site, $data['logo_theme']);

            return back()->with('success', 'Theme logo updated.');
        }

        Setting::put(ThemeManager::SETTING_KEY, $data['theme']);
        // Clear personal demo preview so the live site matches what was just activated.
        $request->session()->forget(ThemeManager::PREVIEW_SESSION_KEY);
        ThemeManager::force(null);

        foreach (($data['colors'] ?? []) as $themeKey => $color) {
            $theme = ThemeManager::all()[$themeKey] ?? null;
            if ($theme && ! empty($theme['color_setting']) && is_string($color) && $color !== '') {
                Setting::put($theme['color_setting'], '#'.ltrim($color, '#'));
            }
        }

        return back()->with('success', 'Frontend theme updated.');
    }

    private function handleThemeLogo(Request $request, SiteSettings $site, string $themeKey): void
    {
        $settingKey = ThemeManager::logoSettingKey($themeKey);

        if ($request->boolean('remove_logo')) {
            $site->deleteFile($settingKey);
            Setting::put($settingKey, '');

            return;
        }

        if ($request->hasFile('logo_file')) {
            $name = $site->storeFile($settingKey, $request->file('logo_file'));
            Setting::put($settingKey, $name);

            return;
        }

        $media = app(MediaLibrary::class)->resolve($request->input('logo_media'));
        if ($media && ($name = $site->adoptMedia($settingKey, $media))) {
            Setting::put($settingKey, $name);
        }
    }
}

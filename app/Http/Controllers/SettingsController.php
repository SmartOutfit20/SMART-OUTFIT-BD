<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Services\SiteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly SiteSettings $settings) {}

    public function edit(): Response
    {
        $site = $this->settings->payload();

        return Inertia::render('Admin/Settings/General', [
            'settings' => [
                'site_name' => $site['site_name'],
                'currency' => $site['currency']['code'],
                'theme' => $site['theme'],
                'admin_locale' => $site['admin_locale'],
                'storefront_locale' => $site['storefront_locale'],
                'otp_admin_login' => (string) $this->settings->get('otp_admin_login', '0') === '1',
                'otp_customer_registration' => (string) $this->settings->get('otp_customer_registration', '1') === '1',
                'header_logo_url' => $site['header_logo_url'],
                'footer_logo_url' => $site['footer_logo_url'],
                // Raw text as saved (empty = default), so the form shows exactly what was typed.
                'footer_credit_left' => (string) $this->settings->get('footer_credit_left', ''),
                'default_footer_credit_left' => $this->settings->defaultFooterCreditLeft(),
                'favicon_url' => $site['favicon_url'],
            ],
            'currencies' => collect(config('currencies.list'))
                ->map(fn ($c, $code) => ['code' => $code, ...$c])
                ->values(),
            'locales' => collect(config('locales.list'))
                ->map(fn ($locale, $code) => ['code' => $code, ...$locale])
                ->values(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'site_name' => ['required', 'string', 'max:60'],
            'currency' => ['required', Rule::in(array_keys(config('currencies.list')))],
            'theme' => ['required', Rule::in(SiteSettings::THEMES)],
            'admin_locale' => ['required', Rule::in(array_keys(config('locales.list')))],
            'storefront_locale' => ['nullable', Rule::in(array_keys(config('locales.list')))],
            'otp_admin_login' => ['nullable', 'boolean'],
            'otp_customer_registration' => ['nullable', 'boolean'],
            // Any upload is converted to WebP (<= ~200 KB), so the input limit can be generous.
            'header_logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'footer_logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'footer_credit_left' => ['nullable', 'string', 'max:160'],
            'favicon' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'header_logo_media' => ['nullable', 'string', 'max:1000'],
            'footer_logo_media' => ['nullable', 'string', 'max:1000'],
            'favicon_media' => ['nullable', 'string', 'max:1000'],
        ], [
            'header_logo.max' => 'The header logo may not be larger than 5 MB.',
            'footer_logo.max' => 'The footer logo may not be larger than 5 MB.',
            'favicon.max' => 'The favicon may not be larger than 5 MB.',
        ]);

        $values = [
            'site_name' => trim($data['site_name']),
            'currency' => $data['currency'],
            'theme' => $data['theme'],
            'admin_locale' => $data['admin_locale'],
            'storefront_locale' => $data['storefront_locale'] ?? $this->settings->storefrontLocale(),
            'footer_credit_left' => trim((string) ($data['footer_credit_left'] ?? '')) ?: null,
        ];

        // Toggles are only written when the form actually submitted them, so
        // partial saves (tests, other tabs) never silently flip them.
        if ($request->has('otp_admin_login')) {
            $values['otp_admin_login'] = $request->boolean('otp_admin_login') ? '1' : '0';
        }
        if ($request->has('otp_customer_registration')) {
            $values['otp_customer_registration'] = $request->boolean('otp_customer_registration') ? '1' : '0';
        }

        foreach (SiteSettings::FILE_KEYS as $key) {
            if ($request->hasFile($key)) {
                try {
                    $values[$key] = $this->settings->storeFile($key, $request->file($key));
                } catch (RuntimeException) {
                    throw ValidationException::withMessages([$key => 'This image could not be processed. Try a different file.']);
                }
            } elseif ($request->boolean("remove_{$key}")) {
                $this->settings->deleteFile($key);
                $values[$key] = null;
            } elseif ($media = app(\App\Support\MediaLibrary::class)->resolve($request->input("{$key}_media"))) {
                if ($name = $this->settings->adoptMedia($key, $media)) {
                    $values[$key] = $name;
                }
            }
        }

        $this->settings->set($values);

        Activity::record($request->user()->id, 'settings.updated', 'Updated general settings');

        return back()->with('success', 'Settings saved.');
    }
}

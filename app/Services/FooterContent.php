<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\ThemeManager;

/**
 * Builds the storefront footer payload from admin-managed settings so every
 * label, link, social profile and app badge can be edited without code changes.
 */
class FooterContent
{
    public function payload(): array
    {
        ThemeManager::migrateLegacyFooterColors();

        $siteName = site_name();
        $facebook = $this->urlSetting('facebook_url');

        $whatsapp = $this->urlSetting('whatsapp_url');
        if ($whatsapp === '') {
            $number = preg_replace('/\D+/', '', (string) setting('whatsapp_number', ''));
            $whatsapp = $number !== '' ? 'https://wa.me/' . $number : '';
        }

        $socials = array_values(array_filter([
            ['key' => 'facebook', 'label' => 'Facebook', 'url' => $facebook],
            ['key' => 'twitter', 'label' => 'X', 'url' => $this->urlSetting('twitter_url')],
            ['key' => 'whatsapp', 'label' => 'WhatsApp', 'url' => $whatsapp],
            ['key' => 'youtube', 'label' => 'YouTube', 'url' => $this->urlSetting('youtube_url')],
            ['key' => 'instagram', 'label' => 'Instagram', 'url' => $this->urlSetting('instagram_url')],
        ], fn ($item) => $item['url'] !== ''));

        $payload = [
            'about' => $this->text(
                'footer_about_text',
                (string) setting('footer_text', ''),
            ) ?: 'Your one-stop marketplace for quality products at great prices. We deliver the best items directly to your doorstep with care.',
            'tagline' => trim((string) setting('tagline', '')),
            'logo_url' => logo_url('footer'),
            'has_footer_logo' => (bool) setting('footer_logo'),
            'socials' => $socials,
            'links' => [
                'title' => $this->textWithDefault('footer_links_title', 'প্রয়োজনীয় লিঙ্ক'),
                'items' => $this->parseLinks(Setting::get('footer_links_items'), [
                    ['আমাদের সম্পর্কে', '/contact'],
                    ['নিবন্ধ ও শর্তাবলী', '/terms'],
                    ['প্রিভেসি পলিসি', '/privacy'],
                    ['রিফান্ড পলিসি', '/refund-policy'],
                ]),
            ],
            'services' => [
                'title' => $this->textWithDefault('footer_services_title', 'আমাদের গ্রাহক সেবা'),
                'items' => $this->parseLinks(Setting::get('footer_services_items'), [
                    ['আমার অ্যাকাউন্ট', '/account'],
                    ['অর্ডার ট্র্যাক করুন', '/track'],
                    ['যোগাযোগ করুন', '/contact'],
                    ['আমাদের রুম', '/shop'],
                ]),
            ],
            'newsletter' => [
                'enabled' => setting('footer_newsletter_enabled', '1') !== '0',
                'title' => $this->textWithDefault('footer_newsletter_title', 'নিউজলেটার'),
                'text' => $this->textWithDefault('footer_newsletter_text', 'নতুন পণ্য, অফার ও আপডেট সরাসরি আপনার ইমেইলে সাবস্ক্রাইব করুন'),
                'placeholder' => $this->textWithDefault('footer_newsletter_placeholder', 'আপনার ইমেইল দিন'),
                'button' => $this->textWithDefault('footer_newsletter_button', 'সাবস্ক্রাইব'),
                'success' => $this->textWithDefault('footer_newsletter_success', 'ধন্যবাদ! আপনি সফলভাবে সাবস্ক্রাইব করেছেন।'),
            ],
            'apps' => [
                'enabled' => setting('footer_apps_enabled', '1') !== '0',
                'title' => $this->textWithDefault('footer_apps_title', 'আমাদের অ্যাপ ডাউনলোড করুন'),
                'playstore_url' => $this->urlSetting('footer_playstore_url'),
                'appstore_url' => $this->urlSetting('footer_appstore_url'),
            ],
            'bottom' => [
                'copyright' => $this->replaceTokens(
                    $this->textWithDefault('footer_copyright_text', '© {year} সবকিছু স্বত্বাধিকার সংরক্ষিত। {site}'),
                    $siteName,
                ),
                'links' => $this->parseLinks(Setting::get('footer_bottom_links'), array_values(array_filter([
                    ['সকল ক্যাটাগরি সমূহ', '/shop'],
                    $facebook !== '' ? ['ফেসবুক পেজ', $facebook] : null,
                ]))),
            ],
            'colors' => [
                'bg' => ThemeManager::footerBg(),
                'accent' => ThemeManager::footerAccent(),
            ],
            'credit' => [
                'enabled' => setting('footer_credit_enabled', '1') !== '0',
                'prefix' => trim((string) setting('footer_credit_prefix', 'DESIGNED BY')),
                'name' => footer_credit_name(),
                'url' => footer_credit_url(),
            ],
        ];

        // Theme 1, 5 & 6 use the classic English 4-column footer copy.
        if (in_array(ThemeManager::activeKey(), ['theme1', 'theme5', 'theme6'], true)) {
            return $this->classicEnglishFooter($payload, $siteName);
        }

        return $payload;
    }

    /** Classic LTR English footer copy used by Theme 1, Theme 5 and Theme 6. */
    private function classicEnglishFooter(array $payload, string $siteName): array
    {
        $payload['about'] = $payload['about'] ?: 'Your one-stop marketplace for quality products at great prices. We deliver the best items directly to your doorstep with care.';
        $payload['links'] = [
            'title' => 'Useful Links',
            'items' => [
                ['label' => 'About Us', 'url' => '/contact'],
                ['label' => 'Terms & Conditions', 'url' => '/terms'],
                ['label' => 'Privacy Policy', 'url' => '/privacy'],
                ['label' => 'Refund Policy', 'url' => '/refund-policy'],
            ],
        ];
        $payload['services'] = [
            'title' => 'Customer Service',
            'items' => [
                ['label' => 'My Account', 'url' => '/account'],
                ['label' => 'Track Order', 'url' => '/track'],
                ['label' => 'Contact Us', 'url' => '/contact'],
                ['label' => 'Our Blog', 'url' => '/blog'],
            ],
        ];
        $payload['newsletter'] = [
            ...($payload['newsletter'] ?? []),
            'title' => 'Newsletter',
            'text' => 'Subscribe to get updates on new products, offers and news directly in your email.',
            'placeholder' => 'Enter your email',
            'button' => 'Subscribe',
            'success' => 'Thank you! You have subscribed successfully.',
        ];
        $payload['apps'] = [
            ...($payload['apps'] ?? []),
            'title' => 'Download our app',
        ];
        $payload['bottom'] = [
            ...($payload['bottom'] ?? []),
            'copyright' => '© '.date('Y').' All rights reserved. '.$siteName,
            'links' => [
                ['label' => 'All categories', 'url' => '/shop'],
                ...array_values(array_filter(
                    $payload['bottom']['links'] ?? [],
                    fn (array $item) => str_starts_with($item['url'] ?? '', 'http'),
                )),
            ],
        ];

        return $payload;
    }

    private function text(string $key, string $fallback = ''): string
    {
        $value = Setting::get($key);

        return trim((string) ($value ?? $fallback));
    }

    private function textWithDefault(string $key, string $default): string
    {
        $value = Setting::get($key);

        return $value === null ? $default : trim((string) $value);
    }

    private function urlSetting(string $key): string
    {
        $value = trim((string) setting($key, ''));

        // Accept bare domains such as "facebook.com/page" without losing the link.
        if ($value !== '' && ! str_starts_with($value, '/') && ! preg_match('#^[a-z][a-z0-9+.-]*:#i', $value)) {
            $value = 'https://' . $value;
        }

        return $this->isSafeUrl($value) && $value !== '#' ? $value : '';
    }

    /** @return array<int, array{label: string, url: string}> */
    private function parseLinks(?string $raw, array $fallback): array
    {
        if ($raw === null) {
            return array_map(fn ($item) => ['label' => $item[0], 'url' => $item[1]], $fallback);
        }

        $items = [];

        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $parts = array_map('trim', explode('|', $line, 2));
            $label = $parts[0];
            $url = $parts[1] ?? '/';

            if ($label === '' || ! $this->isSafeUrl($url)) {
                continue;
            }

            $items[] = ['label' => $label, 'url' => $url];
            if (count($items) >= 12) {
                break;
            }
        }

        return $items;
    }

    private function isSafeUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        return (bool) preg_match('#^(https?://|mailto:|tel:|/|\#)#i', $url);
    }

    private function replaceTokens(string $text, string $siteName): string
    {
        return str_replace(['{year}', '{site}'], [date('Y'), $siteName], $text);
    }

    private function color(string $key, string $default): string
    {
        $value = trim((string) setting($key, ''));

        return preg_match('/^#[0-9a-f]{3,8}$/i', $value) ? $value : $default;
    }
}

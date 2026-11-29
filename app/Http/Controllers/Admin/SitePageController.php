<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class SitePageController extends Controller
{
    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        return [
            'about' => [
                'key'         => 'about',
                'title'       => 'About Us',
                'description' => 'Company story, banner and highlights on /about.',
                'url'         => '/about',
                'type'        => 'about',
            ],
            'terms' => [
                'key'         => 'terms',
                'title'       => 'Terms & Conditions',
                'description' => 'Legal terms shown on /terms.',
                'url'         => '/terms',
                'type'        => 'legal',
                'content_key' => 'terms_content',
            ],
            'privacy' => [
                'key'         => 'privacy',
                'title'       => 'Privacy Policy',
                'description' => 'Privacy policy shown on /privacy.',
                'url'         => '/privacy',
                'type'        => 'legal',
                'content_key' => 'privacy_content',
            ],
            'refund' => [
                'key'         => 'refund',
                'title'       => 'Refund Policy',
                'description' => 'Refund and return policy on /refund-policy.',
                'url'         => '/refund-policy',
                'type'        => 'legal',
                'content_key' => 'refund_content',
            ],
            'faq' => [
                'key'         => 'faq',
                'title'       => 'FAQ',
                'description' => 'Frequently asked questions on /faq.',
                'url'         => '/faq',
                'type'        => 'faq',
            ],
            'cookie' => [
                'key'         => 'cookie',
                'title'       => 'Cookie Policy',
                'description' => 'Cookie policy shown on /cookie-policy.',
                'url'         => '/cookie-policy',
                'type'        => 'legal',
                'content_key' => 'cookie_content',
            ],
        ];
    }

    public function index(): Response
    {
        $pages = collect(self::catalog())
            ->map(fn (array $page) => [
                ...$page,
                'has_content' => $this->hasContent($page),
            ])
            ->values()
            ->all();

        return Inertia::render('Admin/Pages/Index', [
            'pages' => $pages,
        ]);
    }

    public function edit(string $page): Response
    {
        $meta = $this->resolve($page);

        return Inertia::render('Admin/Pages/Edit', [
            'page'    => $meta,
            'fields'  => $this->fieldsFor($meta),
            'preview' => url($meta['url']),
        ]);
    }

    public function update(Request $request, string $page)
    {
        $meta = $this->resolve($page);

        if ($meta['type'] === 'about') {
            $this->updateAbout($request);
        } elseif ($meta['type'] === 'faq') {
            $this->updateFaq($request);
        } else {
            $this->updateLegal($request, $meta['content_key']);
        }

        return back()->with('success', $meta['title'].' saved successfully.');
    }

    /** @return array<string, mixed> */
    private function resolve(string $page): array
    {
        $catalog = self::catalog();
        if (! isset($catalog[$page])) {
            abort(404);
        }

        return $catalog[$page];
    }

    /** @param  array<string, mixed>  $page */
    private function hasContent(array $page): bool
    {
        if ($page['type'] === 'about') {
            return trim((string) Setting::get('about_content', '')) !== ''
                || trim((string) Setting::get('about_heading', '')) !== '';
        }

        if ($page['type'] === 'faq') {
            return trim((string) Setting::get('faq_items', '')) !== '';
        }

        $key = (string) ($page['content_key'] ?? '');

        return $key !== '' && trim((string) Setting::get($key, '')) !== '';
    }

    /** @param  array<string, mixed>  $meta */
    private function fieldsFor(array $meta): array
    {
        if ($meta['type'] === 'about') {
            $banner = (string) Setting::get('about_banner_image', '');

            return [
                'about_banner_title'  => (string) Setting::get('about_banner_title', ''),
                'about_banner_image'  => $banner,
                'about_banner_url'    => $this->publicUrl($banner),
                'about_subtitle'      => (string) Setting::get('about_subtitle', 'Who we are'),
                'about_heading'       => (string) Setting::get('about_heading', ''),
                'about_content'       => (string) Setting::get('about_content', ''),
                'about_content_en'    => (string) Setting::get('about_content_en', ''),
                'about_points'        => (string) Setting::get('about_points', ''),
                'about_quote'         => (string) Setting::get('about_quote', ''),
                'about_quote_author'  => (string) Setting::get('about_quote_author', ''),
                'about_quote_role'    => (string) Setting::get('about_quote_role', ''),
            ];
        }

        if ($meta['type'] === 'faq') {
            $raw = trim((string) Setting::get('faq_items', ''));
            $items = [];
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $items = collect($decoded)
                        ->filter(fn ($item) => is_array($item))
                        ->map(fn ($item) => [
                            'q' => (string) ($item['q'] ?? ''),
                            'a' => (string) ($item['a'] ?? ''),
                        ])
                        ->values()
                        ->all();
                }
            }

            return [
                'faq_title'    => (string) Setting::get('faq_title', 'Frequently Asked Questions'),
                'faq_subtitle' => (string) Setting::get('faq_subtitle', 'Everything you need to know before placing an order.'),
                'faq_items'    => $items,
            ];
        }

        $key = (string) $meta['content_key'];

        return [
            'content'    => (string) Setting::get($key, ''),
            'content_en' => (string) Setting::get($key.'_en', ''),
        ];
    }

    private function updateAbout(Request $request): void
    {
        $data = $request->validate([
            'about_banner_title' => ['nullable', 'string', 'max:180'],
            'about_subtitle'     => ['nullable', 'string', 'max:180'],
            'about_heading'      => ['nullable', 'string', 'max:255'],
            'about_content'      => ['nullable', 'string', 'max:20000'],
            'about_content_en'   => ['nullable', 'string', 'max:20000'],
            'about_points'       => ['nullable', 'string', 'max:4000'],
            'about_quote'        => ['nullable', 'string', 'max:1000'],
            'about_quote_author' => ['nullable', 'string', 'max:120'],
            'about_quote_role'   => ['nullable', 'string', 'max:120'],
            'banner_file'        => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'banner_media'       => ['nullable', 'string', 'max:1000'],
            'remove_banner'      => ['nullable', 'boolean'],
        ]);

        foreach ([
            'about_banner_title',
            'about_subtitle',
            'about_heading',
            'about_content',
            'about_content_en',
            'about_points',
            'about_quote',
            'about_quote_author',
            'about_quote_role',
        ] as $key) {
            Setting::put($key, (string) ($data[$key] ?? ''));
        }

        if ($request->boolean('remove_banner')) {
            Setting::put('about_banner_image', '');
        } elseif ($path = PublicUploader::storeFromRequest($request, 'banner_file', 'pages', 'jpg')) {
            Setting::put('about_banner_image', '/'.ltrim($path, '/'));
        } elseif ($media = app(MediaLibrary::class)->resolve($request->input('banner_media'))) {
            Setting::put('about_banner_image', '/'.ltrim($media, '/'));
        }
    }

    private function updateFaq(Request $request): void
    {
        $data = $request->validate([
            'faq_title'       => ['nullable', 'string', 'max:180'],
            'faq_subtitle'    => ['nullable', 'string', 'max:255'],
            'faq_items'       => ['nullable', 'array', 'max:50'],
            'faq_items.*.q'   => ['nullable', 'string', 'max:400'],
            'faq_items.*.a'   => ['nullable', 'string', 'max:4000'],
        ]);

        Setting::put('faq_title', (string) ($data['faq_title'] ?? ''));
        Setting::put('faq_subtitle', (string) ($data['faq_subtitle'] ?? ''));

        $items = collect($data['faq_items'] ?? [])
            ->map(fn ($item) => [
                'q' => trim((string) ($item['q'] ?? '')),
                'a' => trim((string) ($item['a'] ?? '')),
            ])
            ->filter(fn ($item) => $item['q'] !== '')
            ->values()
            ->all();

        Setting::put('faq_items', $items === [] ? '' : json_encode($items, JSON_UNESCAPED_UNICODE));
    }

    private function updateLegal(Request $request, string $contentKey): void
    {
        $data = $request->validate([
            'content'    => ['nullable', 'string', 'max:20000'],
            'content_en' => ['nullable', 'string', 'max:20000'],
        ]);

        Setting::put($contentKey, (string) ($data['content'] ?? ''));
        Setting::put($contentKey.'_en', (string) ($data['content_en'] ?? ''));
    }

    private function publicUrl(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        return '/'.ltrim($path, '/');
    }
}

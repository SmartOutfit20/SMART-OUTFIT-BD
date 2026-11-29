<?php

namespace App\Http\Middleware;

use App\Models\SiteVisit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TrackSiteVisit
{
    // Back-office / internal prefixes that must never count as storefront traffic.
    private const EXCLUDED_PREFIXES = [
        'admin', 'vendor', 'dashboard', 'analytics', 'notifications', 'profile',
        'entries', 'staff', 'settings', 'sync', 'api', 'build', 'images', 'uploads',
        'up', 'payment/callback', 'lp', 'campaign',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->shouldTrack($request)) {
            $this->trackVisit($request, $response);
            $this->captureOrderSource($request);
        }

        return $response;
    }

    private function shouldTrack(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return false;
        }

        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if ($request->is($prefix) || $request->is($prefix . '/*')) {
                return false;
            }
        }

        // Skip bots and prefetches.
        $ua = (string) $request->userAgent();
        if ($ua === '' || preg_match('/bot|crawler|spider|slurp|curl|wget|facebookexternalhit/i', $ua)) {
            return false;
        }

        return true;
    }

    private function trackVisit(Request $request, Response $response): void
    {
        // Rate-limit refreshes from the same session to one counted view per minute.
        if ($request->session()->get('visit_tracked_at')?->gt(now()->subMinute())) {
            return;
        }
        $request->session()->put('visit_tracked_at', now());

        $today = now()->toDateString();
        $isNewVisitor = ! $request->cookies->has('sv_' . $today);

        // Portable upsert: MySQL's values() syntax is unavailable on SQLite,
        // so a returning visitor just adds zero unique visitors.
        SiteVisit::upsert(
            [[
                'date'            => $today,
                'page_views'      => 1,
                'unique_visitors' => $isNewVisitor ? 1 : 0,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]],
            ['date'],
            [
                'page_views'      => DB::raw('page_views + 1'),
                'unique_visitors' => DB::raw('unique_visitors + ' . ($isNewVisitor ? 1 : 0)),
            ],
        );

        if ($isNewVisitor) {
            $response->headers->setCookie(cookie("sv_{$today}", '1', 60 * 24));
        }
    }

    /**
     * Remember the first-touch platform for this session so the checkout can
     * stamp it on the order. UTM source wins; referrer host is the fallback.
     */
    private function captureOrderSource(Request $request): void
    {
        if ($request->session()->has('order_source')) {
            return;
        }

        $utm = strtolower(trim((string) $request->query('utm_source')));
        if ($utm !== '') {
            $request->session()->put('order_source', $this->normalize($utm));

            return;
        }

        $referer = (string) $request->headers->get('referer');
        $ownHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if ($referer !== '') {
            $host = strtolower((string) parse_url($referer, PHP_URL_HOST));

            if ($host !== '' && $host !== $ownHost && ! str_ends_with($host, '.' . $ownHost)) {
                $request->session()->put('order_source', $this->normalize(str_replace('www.', '', $host)));

                return;
            }
        }

        $request->session()->put('order_source', 'direct');
    }

    private function normalize(string $value): string
    {
        $map = [
            'facebook'  => ['fb', 'facebook', 'm.facebook', 'l.facebook', 'lm.facebook', 'business.facebook'],
            'instagram' => ['instagram', 'ig'],
            'google'    => ['google', 'google.com'],
            'youtube'   => ['youtube', 'youtu.be'],
            'tiktok'    => ['tiktok', 'vm.tiktok'],
            'whatsapp'  => ['whatsapp', 'wa.me', 'api.whatsapp'],
            'messenger' => ['messenger', 'm.me'],
            'twitter'   => ['twitter', 'x.com', 't.co'],
            'linkedin'  => ['linkedin'],
            'pinterest' => ['pinterest', 'pin.it'],
            'snapchat'  => ['snapchat'],
            'telegram'  => ['t.me', 'telegram'],
        ];

        foreach ($map as $canonical => $aliases) {
            if (in_array($value, $aliases, true)) {
                return $canonical;
            }
        }

        return substr($value, 0, 40);
    }
}

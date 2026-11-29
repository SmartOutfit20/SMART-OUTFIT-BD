<?php

namespace App\Http\Middleware;

use App\Support\ThemeManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forces a storefront theme from:
 * 1) /preview/{theme} session (main domain — no subdomain)
 * 2) subdomain demo hosts (theme1.example.com) if DNS is configured
 * 3) legacy session set by /preview/{theme}
 *
 * Does not change the live frontend_theme setting.
 */
class ApplyStorefrontThemePreview
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->shouldSkip($request)) {
            return $next($request);
        }

        $fromHost = ThemeManager::themeFromHost($request->getHost());
        if ($fromHost) {
            ThemeManager::force($fromHost);

            return $next($request);
        }

        $preview = $request->session()->get(ThemeManager::PREVIEW_SESSION_KEY);
        if (is_string($preview) && array_key_exists($preview, ThemeManager::all())) {
            ThemeManager::force($preview);
        }

        return $next($request);
    }

    private function shouldSkip(Request $request): bool
    {
        return $request->is(
            'admin',
            'admin/*',
            'vendor',
            'vendor/*',
            'dashboard',
            'analytics',
            'notifications',
            'notifications/*',
            'profile',
            'profile/*',
            'entries',
            'entries/*',
            'staff',
            'staff/*',
            'settings',
            'settings/*',
            'sync',
            'sync/*',
            'login',
            'logout',
            'register',
            'password/*',
            'otp/*',
        );
    }
}

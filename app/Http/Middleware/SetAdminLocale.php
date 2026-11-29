<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class SetAdminLocale
{
    /**
     * Admin pages use the language picked in the top-bar switcher (stored in a cookie
     * by the Vue i18n module), so validation and server-side flash text match the UI.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(...self::ADMIN_AREAS)) {
            $locale = $request->cookie('admin_locale');

            if (in_array($locale, ['en', 'bn'], true)) {
                app()->setLocale($locale);
                Carbon::setLocale($locale);
            }
        }

        return $next($request);
    }

    private const ADMIN_AREAS = [
        'admin', 'admin/*',
        'dashboard',
        'analytics',
        'notifications', 'notifications/*',
        'profile', 'profile/*',
        'entries', 'entries/*',
        'staff', 'staff/*',
        'settings', 'settings/*',
        'sync', 'sync/*',
    ];
}

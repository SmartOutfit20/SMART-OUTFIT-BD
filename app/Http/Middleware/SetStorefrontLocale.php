<?php

namespace App\Http\Middleware;

use App\Services\SiteSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class SetStorefrontLocale
{
    /**
     * The storefront language is picked in the header switcher and stored in a
     * browser cookie, so Laravel validation/flash text follows the chosen locale.
     * Visitors who never picked one get the default saved in General Settings.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->cookie('storefront_locale');

        if (! in_array($locale, ['en', 'bn'], true)) {
            $locale = app(SiteSettings::class)->storefrontLocale();
        }

        app()->setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }
}

<?php

namespace App\Providers;

use App\Services\SiteSettings;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Site name + favicon for the Inertia root template.
        View::composer('app', fn ($view) => $view->with('site', app(SiteSettings::class)->payload()));

        View::composer([
            'themes.theme1.app',
            'themes.theme2.app',
            'themes.theme3.app',
            'themes.theme4.app',
            'themes.theme5.app',
            'themes.theme6.app',
        ], function ($view) {
            $view->with('storefrontSeo', storefront_seo_for_request());
        });
    }
}

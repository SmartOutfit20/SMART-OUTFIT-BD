<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Plain JS cookies written by the language switchers (never encrypted).
        $middleware->encryptCookies(except: ['admin_locale', 'storefront_locale']);

        $middleware->web(append: [
            \App\Http\Middleware\SetAdminLocale::class,
            \App\Http\Middleware\SetStorefrontLocale::class,
            \App\Http\Middleware\ApplyStorefrontThemePreview::class,
            \App\Http\Middleware\TrackSiteVisit::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'vendor' => \App\Http\Middleware\EnsureVendor::class,
            'testing.readonly' => \App\Http\Middleware\BlockMutationsInTestingMode::class,
        ]);

        // Payment gateways POST their result back without a Laravel session token.
        $middleware->validateCsrfTokens(except: [
            'payment/callback/*',
            'webhooks/courier-status',
        ]);

        $middleware->redirectGuestsTo(function (Request $request) {
            $adminAreas = [
                'admin', 'admin/*',
                'vendor', 'vendor/*',
                'dashboard',
                'analytics',
                'notifications', 'notifications/*',
                'profile', 'profile/*',
                'entries', 'entries/*',
                'staff', 'staff/*',
                'settings', 'settings/*',
                'sync', 'sync/*',
            ];

            return $request->is(...$adminAreas) ? route('admin.login') : route('login');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            $user = $request->user();

            if ($user?->isAdmin()) {
                return route('admin.dashboard');
            }

            if ($user?->vendor) {
                return $user->vendor->isActive()
                    ? route('vendor.dashboard')
                    : route('vendor.status');
            }

            return route('account');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Expired CSRF/session token (419) or rate limit (429): bounce back with a friendly
        // message instead of showing a raw error page inside an Inertia modal.
        // JSON callers (the offline-sync endpoint) keep the real status code.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return $response;
            }

            return match ($response->getStatusCode()) {
                419 => back()->with('error', 'Your session expired. Please try again.'),
                429 => back()->with('error', 'Too many attempts. Please wait a moment and try again.'),
                default => $response,
            };
        });
    })->create();

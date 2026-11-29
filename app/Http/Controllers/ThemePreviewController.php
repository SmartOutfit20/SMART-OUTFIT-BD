<?php

namespace App\Http\Controllers;

use App\Support\ThemeManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ThemePreviewController extends Controller
{
    /** Open this theme's own demo link (subdomain or /preview path from STOREFRONT_DEMO_LINKS). */
    public function start(Request $request, string $theme): RedirectResponse
    {
        abort_unless(array_key_exists($theme, ThemeManager::all()), 404);

        if (ThemeManager::usesPathDemoLinks()) {
            $request->session()->put(ThemeManager::PREVIEW_SESSION_KEY, $theme);

            return redirect()->route('home');
        }

        $request->session()->forget(ThemeManager::PREVIEW_SESSION_KEY);

        return redirect()->away(ThemeManager::demoUrl($theme));
    }

    /** Leave demo preview and return to the live (admin-activated) storefront. */
    public function exit(Request $request): RedirectResponse
    {
        $request->session()->forget(ThemeManager::PREVIEW_SESSION_KEY);
        ThemeManager::force(null);

        return redirect()->route('home');
    }
}

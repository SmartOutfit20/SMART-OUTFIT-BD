<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ApplicationCacheClear;
use Inertia\Inertia;

class CacheClearController extends Controller
{
    public function index(ApplicationCacheClear $cacheClear)
    {
        return Inertia::render('Admin/CacheClear/Index', [
            'lastRun' => $cacheClear->lastRun(),
            'steps'   => $cacheClear->plannedSteps(),
            'driver'  => (string) config('cache.default'),
        ]);
    }

    public function run(ApplicationCacheClear $cacheClear)
    {
        $result = $cacheClear->run();
        $failed = collect($result['steps'] ?? [])->contains(fn (array $step) => ($step['success'] ?? false) === false);

        if ($failed) {
            return back()->with('status', 'Cache clear finished, but one or more steps reported a warning.');
        }

        return back()->with('status', 'Application cache cleared successfully.');
    }
}

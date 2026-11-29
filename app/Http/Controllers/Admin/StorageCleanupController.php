<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\StorageCleanup;
use Illuminate\Http\Request;
use Inertia\Inertia;

class StorageCleanupController extends Controller
{
    public function index(StorageCleanup $cleanup)
    {
        return Inertia::render('Admin/StorageCleanup/Index', [
            'stats'       => $cleanup->stats(),
            'lastRun'     => $cleanup->lastRun(),
            'autoEnabled' => $cleanup->autoEnabled(),
        ]);
    }

    public function update(Request $request, StorageCleanup $cleanup)
    {
        $request->validate([
            'auto_enabled' => ['required', 'boolean'],
        ]);

        $cleanup->setAutoEnabled($request->boolean('auto_enabled'));

        return back()->with('status', 'Storage cleanup settings saved.');
    }

    public function run(StorageCleanup $cleanup)
    {
        $result = $cleanup->run();

        return back()->with('status', sprintf(
            'Storage cleanup complete. %d file(s) removed, %s freed.',
            $result['total_files'],
            $result['total_label'],
        ));
    }
}

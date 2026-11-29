<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\BdCourierService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class FraudApiController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/FraudApi/Index', [
            'settings' => Setting::pluck('value', 'key'),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'fog_bdcourier_enabled'             => ['nullable', 'boolean'],
            'fog_bdcourier_api_key'             => ['nullable', 'string', 'max:200'],
            'fog_bdcourier_auto_check_checkout' => ['nullable', 'boolean'],
            'fog_bdcourier_min_success_rate'    => ['nullable', 'integer', 'min:0', 'max:100'],
            'fog_bdcourier_block_risk_levels'   => ['nullable', 'string', 'max:100'],
        ]);

        Setting::put('fog_bdcourier_enabled', $request->boolean('fog_bdcourier_enabled') ? '1' : '0');
        Setting::put('fog_bdcourier_auto_check_checkout', $request->boolean('fog_bdcourier_auto_check_checkout') ? '1' : '0');
        Setting::put('fog_bdcourier_min_success_rate', (string) ($data['fog_bdcourier_min_success_rate'] ?? 0));
        Setting::put('fog_bdcourier_block_risk_levels', trim((string) ($data['fog_bdcourier_block_risk_levels'] ?? '')));

        if ($request->filled('fog_bdcourier_api_key')) {
            Setting::put('fog_bdcourier_api_key', trim((string) $request->input('fog_bdcourier_api_key')));
        }

        return back()->with('status', 'Fraud API settings saved.');
    }

    public function checkPhone(Request $request)
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $apiKey = $request->filled('api_key')
            ? trim((string) $request->input('api_key'))
            : (string) setting('fog_bdcourier_api_key', '');

        if ($apiKey === '') {
            return response()->json(['error' => 'BD Courier API key is not configured.'], 422);
        }

        $result = (new BdCourierService($apiKey))->check($request->input('phone'));

        if (! $result) {
            return response()->json(['error' => 'Could not reach BD Courier API. Check your API key or try again.'], 422);
        }

        return response()->json($result);
    }
}

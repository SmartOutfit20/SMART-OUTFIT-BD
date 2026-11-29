<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CourierSettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/Courier/Index', [
            'settings' => Setting::pluck('value', 'key'),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'courier_default'       => ['nullable', 'in:steadfast,pathao,redx'],
            'steadfast_api_key'     => ['nullable', 'string', 'max:120'],
            'steadfast_secret_key'  => ['nullable', 'string', 'max:120'],
            'pathao_environment'    => ['nullable', 'in:live,sandbox'],
            'pathao_client_id'      => ['nullable', 'string', 'max:120'],
            'pathao_client_secret'  => ['nullable', 'string', 'max:120'],
            'pathao_username'       => ['nullable', 'string', 'max:120'],
            'pathao_password'       => ['nullable', 'string', 'max:120'],
            'pathao_store_id'       => ['nullable', 'string', 'max:120'],
            'redx_api_token'        => ['nullable', 'string', 'max:240'],
        ]);

        foreach ($data as $key => $value) {
            if (in_array($key, ['steadfast_secret_key', 'pathao_client_secret', 'pathao_password', 'redx_api_token'], true) && trim((string) $value) === '') {
                continue;
            }
            Setting::put($key, trim((string) ($value ?? '')));
        }

        return back()->with('status', 'Courier service settings saved.');
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PaymentGatewayController extends Controller
{
    public function index(PaymentGatewayManager $gateways)
    {
        return Inertia::render('Admin/PaymentGateways', [
            'gateways' => $gateways->adminPayload(),
        ]);
    }

    public function update(Request $request, string $gateway, PaymentGatewayManager $gateways)
    {
        abort_unless($gateways->has($gateway), 404);

        $definition = $gateways->definition($gateway);
        $data = $request->validate([
            'enabled'  => ['boolean'],
            'mode'     => ['required', Rule::in(['sandbox', 'live'])],
            'fields'   => ['array'],
            'fields.*' => ['nullable', 'string', 'max:10000'],
        ]);

        $prefix = $gateways->settingPrefix($gateway);
        $enabled = (bool) ($data['enabled'] ?? false);
        $submitted = (array) ($data['fields'] ?? []);
        $values = [];

        foreach ($definition['fields'] as $field) {
            $key = $field['key'];
            $value = trim((string) ($submitted[$key] ?? ''));

            // Blank secret inputs keep the previously stored value.
            if (($field['secret'] ?? false) && $value === '') {
                $value = (string) setting($prefix.$key, '');
            }

            if ($enabled && ($field['required'] ?? false) && $value === '') {
                throw ValidationException::withMessages([
                    'fields.'.$key => $field['label'].' is required to enable '.$definition['label'].'.',
                ]);
            }

            $values[$key] = $value;
        }

        Setting::put($prefix.'mode', $data['mode']);

        foreach ($values as $key => $value) {
            Setting::put($prefix.$key, $value);
        }

        Setting::put($prefix.'enabled', $enabled ? '1' : '0');

        return back()->with('status', $definition['label'].' settings saved.');
    }
}

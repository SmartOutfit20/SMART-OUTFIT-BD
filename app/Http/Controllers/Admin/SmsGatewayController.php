<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SmsGatewayController extends Controller
{
    private const FLAGS = [
        'sms_enabled',
        'sms_notify_order_placed',
        'sms_notify_order_delivered',
        'sms_notify_order_cancelled',
    ];

    private const TEXTS = [
        'sms_api_key',
        'sms_sender_id',
        'sms_template_order_placed',
        'sms_template_order_delivered',
        'sms_template_order_cancelled',
        'sms_template_password_reset',
    ];

    public function index()
    {
        return Inertia::render('Admin/SmsGateway', [
            'settings' => Setting::pluck('value', 'key'),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'sms_enabled'                  => ['nullable', 'boolean'],
            'sms_api_key'                  => ['nullable', 'string', 'max:200'],
            'sms_sender_id'                => ['nullable', 'string', 'max:60'],
            'sms_notify_order_placed'      => ['nullable', 'boolean'],
            'sms_notify_order_delivered'   => ['nullable', 'boolean'],
            'sms_notify_order_cancelled'   => ['nullable', 'boolean'],
            'sms_template_order_placed'    => ['nullable', 'string', 'max:1000'],
            'sms_template_order_delivered' => ['nullable', 'string', 'max:1000'],
            'sms_template_order_cancelled' => ['nullable', 'string', 'max:1000'],
            'sms_template_password_reset'  => ['nullable', 'string', 'max:1000'],
        ]);

        foreach (self::FLAGS as $key) {
            Setting::put($key, $request->boolean($key) ? '1' : '0');
        }

        foreach (self::TEXTS as $key) {
            if (array_key_exists($key, $data)) {
                Setting::put($key, trim((string) ($data[$key] ?? '')));
            }
        }

        return back()->with('status', 'SMS gateway settings saved.');
    }

    /** Send a test SMS using the provided or saved BulkSMSBD credentials. */
    public function test(Request $request)
    {
        $validated = $request->validate([
            'sms_test_number' => ['required', 'string', 'max:20'],
        ]);

        $result = SmsService::sendTest(
            $validated['sms_test_number'],
            $request->filled('sms_api_key') ? (string) $request->input('sms_api_key') : null,
            $request->filled('sms_sender_id') ? (string) $request->input('sms_sender_id') : null
        );

        return response()->json($result, $result['success'] ? 200 : 422);
    }
}

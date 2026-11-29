<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class OtpController extends Controller
{
    public function show(Request $request)
    {
        if (! $request->session()->has('otp_email')) {
            return redirect()->route('login');
        }

        return Inertia::render('Storefront/Auth/Verify', [
            'email'       => $request->session()->get('otp_email'),
            'purpose'     => $request->session()->get('otp_purpose', 'register'),
            'channel'     => $request->session()->get('otp_channel', 'email'),
            'destination' => $request->session()->get('otp_destination', $request->session()->get('otp_email')),
        ]);
    }

    public function verify(Request $request, OtpService $otp)
    {
        $email   = $request->session()->get('otp_email');
        $purpose = $request->session()->get('otp_purpose', 'register');

        if ($email === null) {
            return redirect()->route('login');
        }

        if ($email === '') {
            return back()->withErrors(['code' => 'That code is invalid or has expired.']);
        }

        $request->validate(['code' => ['required', 'digits:6']]);

        if (! $otp->verify($email, $request->input('code'), $purpose)) {
            return back()->withErrors(['code' => 'That code is invalid or has expired.']);
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            return back()->withErrors(['code' => 'That code is invalid or has expired.']);
        }

        $request->session()->forget(['otp_email', 'otp_purpose', 'otp_channel', 'otp_destination']);

        if ($purpose === 'reset') {
            $request->session()->put('reset_verified', $email);

            return redirect()->route('password.reset');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        if (Auth::check() && Auth::user()->isAdmin()) {
            return redirect()->route('admin.dashboard')->with('status', 'Customer account verified. You are still signed in as admin.');
        }

        Auth::login($user, true);

        return redirect()->route('account')->with('status', 'Your email has been verified.');
    }

    public function resend(Request $request, OtpService $otp)
    {
        $email   = $request->session()->get('otp_email');
        $purpose = $request->session()->get('otp_purpose', 'register');
        $channel = $request->session()->get('otp_channel', 'email');

        if ($email === null) {
            return redirect()->route('login');
        }

        // Unknown reset identifiers keep the same response without sending anything.
        $user = $email === '' ? null : User::where('email', $email)->first();

        if (! $user) {
            return back()->with('status', 'A new code has been sent.');
        }

        if ($purpose === 'reset' && $channel === 'sms' && $user->phone) {
            $send = $otp->sendSms($user->email, $user->phone, $user->name);
            $code = $send['code'];
            $sent = (bool) ($send['result']['success'] ?? false);
        } else {
            $code = $otp->send($email, $purpose, $user->name);
            $sent = true;
        }

        return back()
            ->with('status', 'A new code has been sent.')
            ->with('dev_otp', app()->environment('local') && $sent ? $code : null);
    }
}

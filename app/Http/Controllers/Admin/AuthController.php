<?php

namespace App\Http\Controllers\Admin;

use App\Models\User;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AuthController
{
    public function showLogin(Request $request)
    {
        if (Auth::check() && Auth::user()->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        // A customer or vendor session in this browser must not stay signed in
        // on the admin login screen, or /admin keeps showing that account.
        if (Auth::check()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return Inertia::render('Auth/Login');
    }

    public function login(Request $request, OtpService $otp)
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required'],
        ]);

        // Pre-check: only run Auth::attempt() when the account is an admin or staff member.
        // Running attempt() on a customer account first would reveal via timing whether
        // a customer email+password combo is valid — a subtle credential oracle.
        $user = User::where('email', $credentials['email'])
            ->whereIn('role', User::STAFF_ROLES)
            ->first();

        if (! $user || ! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'These credentials do not match our records.'])->onlyInput('email');
        }

        // Optional second factor: confirm a code emailed to the admin before the session starts.
        if (otp_admin_login_enabled()) {
            Auth::logout();
            $code = $otp->send($user->email, 'admin_login', $user->name);
            $request->session()->put([
                'otp_email'       => $user->email,
                'otp_purpose'     => 'admin_login',
                'otp_destination' => $user->email,
            ]);

            return redirect()->route('admin.verify')
                ->with('status', 'We sent a verification code to your email.')
                ->with('dev_otp', app()->environment('local') && ! app()->isProduction() ? $code : null);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('admin.dashboard'));
    }

    public function showVerify(Request $request)
    {
        if ($request->session()->get('otp_purpose') !== 'admin_login' || ! $request->session()->has('otp_email')) {
            return redirect()->route('admin.login');
        }

        return Inertia::render('Auth/Verify', [
            'email'       => $request->session()->get('otp_email'),
            'destination' => $request->session()->get('otp_destination', $request->session()->get('otp_email')),
            // Flash only survives one hop; read it here so the dev code is visible after resends too.
            'devOtp'      => app()->environment('local') && ! app()->isProduction() ? $request->session()->get('dev_otp') : null,
        ]);
    }

    public function verify(Request $request, OtpService $otp)
    {
        $email = $request->session()->get('otp_email');

        if ($email === null || $request->session()->get('otp_purpose') !== 'admin_login') {
            return redirect()->route('admin.login');
        }

        $request->validate(['code' => ['required', 'digits:6']]);

        if (! $otp->verify($email, $request->input('code'), 'admin_login')) {
            return back()->withErrors(['code' => 'That code is invalid or has expired.']);
        }

        $user = User::where('email', $email)->whereIn('role', User::STAFF_ROLES)->first();

        if (! $user) {
            return redirect()->route('admin.login');
        }

        $request->session()->forget(['otp_email', 'otp_purpose', 'otp_channel', 'otp_destination']);
        $request->session()->regenerate();
        Auth::login($user);

        return redirect()->intended(route('admin.dashboard'))->with('status', 'Welcome back!');
    }

    public function resend(Request $request, OtpService $otp)
    {
        $email = $request->session()->get('otp_email');

        if ($email === null || $request->session()->get('otp_purpose') !== 'admin_login') {
            return redirect()->route('admin.login');
        }

        $code = $otp->send($email, 'admin_login');

        return back()
            ->with('status', 'A new code has been sent.')
            ->with('dev_otp', app()->environment('local') && ! app()->isProduction() ? $code : null);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}

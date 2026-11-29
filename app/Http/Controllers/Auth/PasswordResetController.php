<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SmsService;
use App\Support\BdPhoneValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class PasswordResetController extends Controller
{
    public function showRequest()
    {
        return Inertia::render('Storefront/Auth/ForgotPassword');
    }

    public function sendCode(Request $request, OtpService $otp)
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:120'],
        ]);

        $identifier = trim($validated['identifier']);
        $channel = 'email';

        if (! filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $channel = 'sms';
            $phoneDigits = preg_replace('/\D+/', '', BdPhoneValidator::normalize($identifier)) ?: '';

            if (! BdPhoneValidator::isValid($phoneDigits)) {
                return back()->withInput()->withErrors([
                    'identifier' => 'Enter a valid email address or Bangladeshi mobile number.',
                ]);
            }

            if (! SmsService::isEnabled()) {
                return back()->withInput()->withErrors([
                    'identifier' => 'SMS password reset is not available right now. Please use your email address.',
                ]);
            }
        }

        $user = $channel === 'email'
            ? User::whereRaw('LOWER(email) = ?', [mb_strtolower($identifier)])->first()
            : $this->findUserByPhone($identifier);

        $destination = $channel === 'email'
            ? $this->maskEmail($user->email ?? $identifier)
            : $this->maskPhone($user->phone ?? $identifier);

        $devOtp = null;

        // Always continue to the code screen so the response does not reveal whether an account exists.
        if ($user) {
            if ($channel === 'email') {
                $code = $otp->send($user->email, 'reset', $user->name);
                $devOtp = app()->environment('local') ? $code : null;
            } else {
                $send = $otp->sendSms($user->email, (string) ($user->phone ?: $identifier), $user->name);
                $devOtp = app()->environment('local') && ($send['result']['success'] ?? false) ? $send['code'] : null;
            }
        }

        $request->session()->put([
            'otp_email'       => $user?->email ?? '',
            'otp_purpose'     => 'reset',
            'otp_channel'     => $channel,
            'otp_destination' => $destination,
        ]);

        return redirect()->route('verify')
            ->with('status', 'If the details match an account, we sent a 6-digit reset code.')
            ->with('dev_otp', $devOtp);
    }

    private function findUserByPhone(string $phone): ?User
    {
        $raw = trim($phone);
        $digits = preg_replace('/\D+/', '', $raw) ?: '';
        $local = preg_replace('/\D+/', '', BdPhoneValidator::normalize($raw)) ?: '';

        $variants = [$raw, $digits, $local];

        if (strlen($local) === 11 && str_starts_with($local, '0')) {
            $national = substr($local, 1);
            $variants[] = '88'.$national;
            $variants[] = '+88'.$national;
            $variants[] = '880'.$national;
        }

        $variants = array_values(array_unique(array_filter($variants)));

        return User::whereIn('phone', $variants)->first();
    }

    private function maskEmail(string $email): string
    {
        if (! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).str_repeat('*', max(2, mb_strlen($local) - 1)).'@'.$domain;
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?: '';

        if (strlen($digits) < 7) {
            return $phone;
        }

        return substr($digits, 0, 5).str_repeat('*', max(2, strlen($digits) - 8)).substr($digits, -3);
    }

    public function showReset(Request $request)
    {
        if (! $request->session()->has('reset_verified')) {
            return redirect()->route('password.request');
        }

        return Inertia::render('Storefront/Auth/ResetPassword', [
            'email' => $request->session()->get('reset_verified'),
        ]);
    }

    public function reset(Request $request)
    {
        $email = $request->session()->get('reset_verified');
        if (! $email) {
            return redirect()->route('password.request');
        }

        $request->validate(['password' => ['required', 'confirmed', Password::min(8)]]);

        $user = User::where('email', $email)->firstOrFail();
        $user->update(['password' => $request->input('password')]); // hashed by cast
        $request->session()->forget('reset_verified');

        Auth::login($user);

        return redirect()->route('account')->with('status', 'Your password has been updated.');
    }
}

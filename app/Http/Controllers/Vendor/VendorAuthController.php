<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Vendor;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class VendorAuthController extends Controller
{
    /** Public vendor registration form (guests only). */
    public function showRegister()
    {
        abort_unless(ThemeManager::featureEnabled(ThemeManager::FEATURE_MULTI_VENDOR), 404);

        return Inertia::render('Vendor/Register');
    }

    /** Create the user + pending vendor; admin approval activates the shop. */
    public function store(Request $request)
    {
        abort_unless(ThemeManager::featureEnabled(ThemeManager::FEATURE_MULTI_VENDOR), 404);

        $data = $request->validate([
            'name'          => ['required', 'string', 'max:120'],
            'email'         => ['required', 'email', 'max:120', 'unique:users,email'],
            'phone'         => ['required', 'string', 'max:40', 'unique:vendors,phone'],
            'password'      => ['required', 'confirmed', Password::min(8)],
            'shop_name'     => ['required', 'string', 'max:120'],
            'description'   => ['nullable', 'string', 'max:1000'],
            'address'       => ['required', 'string', 'max:255'],
        ]);

        $user = User::create([
            'name'     => $data['name'],
            'email'    => $data['email'],
            'phone'    => $data['phone'],
            'password' => $data['password'],
            'role'     => 'customer',
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        Vendor::create([
            'user_id'         => $user->id,
            'shop_name'       => $data['shop_name'],
            'slug'            => $this->uniqueSlug($data['shop_name']),
            'description'     => $data['description'] ?? null,
            'phone'           => $data['phone'],
            'email'           => $data['email'],
            'address'         => $data['address'],
            'status'          => Vendor::STATUS_PENDING,
            'commission_rate' => Vendor::defaultCommissionRate(),
        ]);

        if (Auth::check() && Auth::user()->isAdmin()) {
            return redirect()->route('admin.dashboard')->with('status', 'Vendor account created. You are still signed in as admin.');
        }

        Auth::login($user, true);

        return redirect()->route('vendor.status');
    }

    /** Waiting-room page for pending / suspended vendors. */
    public function status()
    {
        $vendor = Auth::user()?->vendor;

        if (! $vendor) {
            return redirect()->route('vendor.register');
        }

        if ($vendor->isActive()) {
            return redirect()->route('vendor.dashboard');
        }

        return Inertia::render('Vendor/Status', [
            'vendor' => $vendor,
        ]);
    }

    private function uniqueSlug(string $shopName): string
    {
        $base = Str::slug($shopName) ?: 'shop';
        $slug = $base;
        $i = 1;

        while (Vendor::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }
}

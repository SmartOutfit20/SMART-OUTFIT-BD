<?php

namespace App\Http\Controllers;

use App\Services\ImageOptimizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        return Inertia::render('Admin/Profile', [
            'profile' => [
                'name' => $request->user()->name,
                'email' => $request->user()->email,
                'avatar_url' => $request->user()->avatarUrl(),
                'member_since' => $request->user()->created_at?->toIso8601String(),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users')->ignore($request->user()->id)],
        ]);

        $request->user()->update($data);

        return back()->with('success', 'Profile updated.');
    }

    /** Upload (or replace) the profile photo: centre-cropped square, WebP, <= ~200 KB. */
    public function updateAvatar(Request $request, ImageOptimizer $optimizer): RedirectResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
        ], ['avatar.max' => 'The photo may not be larger than 5 MB.']);

        try {
            $contents = $optimizer->toWebp($request->file('avatar'), 200 * 1024, 512, square: true);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['avatar' => 'This image could not be processed. Try a different file.']);
        }

        $user = $request->user();
        $disk = Storage::disk('avatars');
        $name = 'user-'.$user->id.'-'.Str::lower(Str::random(12)).'.webp';

        $disk->put($name, $contents);
        if ($user->avatar) {
            $disk->delete($user->avatar);
        }

        $user->forceFill(['avatar' => $name])->save();

        return back()->with('success', 'Profile photo updated.');
    }

    public function destroyAvatar(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->avatar) {
            Storage::disk('avatars')->delete($user->avatar);
            $user->forceFill(['avatar' => null])->save();
        }

        return back()->with('success', 'Profile photo removed.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $request->user()->update(['password' => Hash::make($data['password'])]);

        return back()->with('success', 'Password updated.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Administrators create and manage staff and other administrators here. */
class StaffController extends Controller
{
    public function index(Request $request): Response
    {
        $users = User::query()
            ->orderByRaw('role = ? desc', [User::ROLE_ADMIN]) // admins first
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'avatar_url' => $u->avatarUrl(),
                'created_at' => $u->created_at?->toIso8601String(),
                'is_you' => $u->is($request->user()),
            ]);

        return Inertia::render('Admin/Staff/Index', [
            'users' => $users,
            'roles' => User::ROLES,
            'counts' => [
                'admin' => $users->where('role', User::ROLE_ADMIN)->count(),
                'staff' => $users->where('role', User::ROLE_STAFF)->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::create($data);

        Activity::record($request->user()->id, 'staff.created', "Created {$user->role} account for {$user->name}");

        return back()->with('success', ucfirst($user->role)." account created for {$user->name}.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['nullable', 'confirmed', Password::defaults()],
        ]);

        if ($user->isSuperAdmin() && $data['role'] !== User::ROLE_ADMIN) {
            $problem = $this->adminRemovalProblem($request, $user, 'You cannot change your own role.');

            if ($problem) {
                throw ValidationException::withMessages(['role' => $problem]);
            }
        }

        if (blank($data['password'] ?? null)) {
            unset($data['password']); // keep the current password
        }

        $user->update($data);

        Activity::record($request->user()->id, 'staff.updated', "Updated account for {$user->name}");

        return back()->with('success', 'Account updated.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        $problem = $user->isSuperAdmin() ? $this->adminRemovalProblem($request, $user, '') : null;

        if ($problem) {
            return back()->with('error', $problem);
        }

        if ($user->avatar) {
            Storage::disk('avatars')->delete($user->avatar);
        }

        $name = $user->name;
        $user->delete();

        Activity::record($request->user()->id, 'staff.deleted', "Deleted account for {$name}");

        return back()->with('success', "{$name}'s account was deleted.");
    }

    /** Why this admin can't be demoted/deleted (no self-lockout, never zero admins), or null if fine. */
    private function adminRemovalProblem(Request $request, User $user, string $selfMessage): ?string
    {
        if ($user->is($request->user())) {
            return $selfMessage;
        }

        return User::where('role', User::ROLE_ADMIN)->count() <= 1 ? 'There must be at least one administrator.' : null;
    }
}

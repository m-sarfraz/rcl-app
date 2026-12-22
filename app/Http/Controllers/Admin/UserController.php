<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Rules\ValidPhone;
use App\Support\Audit;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Super admin only (the whole /admin area is). Creates accounts with a
 * password the super admin types, assigns roles — including Super Admin —
 * links captains to their club, and can deactivate or reset anyone.
 *
 * Guard rails: the last active super admin can never be demoted, deactivated
 * or deleted, and nobody can demote or deactivate themselves.
 */
class UserController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q'));
        $roleId = $request->integer('role');

        $users = User::with(['role', 'team'])
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s
                ->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $q).'%')))
            ->when($roleId, fn ($w) => $w->where('role_id', $roleId))
            ->orderByDesc('is_active')->orderBy('name')
            ->paginate(25)->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            'roles' => Role::orderBy('display_name')->get(),
            'q'     => $q,
            'roleId'=> $roleId,
        ]);
    }

    public function create(): View
    {
        return view('admin.users.form', [
            'user'  => new User(['locale' => 'en']),
            'roles' => Role::orderBy('display_name')->get(),
            'teams' => Team::orderBy('name')->get(['id', 'name', 'short_code']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);

        $user = DB::transaction(function () use ($data) {
            $user = new User([
                'name'     => $data['name'],
                'email'    => $data['email'],
                'phone'    => $data['phone'],
                'password' => $data['password'],
                'locale'   => 'en',
            ]);
            $user->forceFill([
                'role_id'              => $data['role_id'],
                'team_id'              => $data['team_id'],
                'is_active'            => true,
                'must_change_password' => $data['must_change_password'],
                'password_changed_at'  => now(),
                'email_verified_at'    => $data['email'] ? now() : null,
            ])->save();

            return $user;
        });

        return redirect()->route('admin.users.index')->with('success', "Account created for {$user->name}. They can sign in now.");
    }

    public function edit(User $user): View
    {
        return view('admin.users.form', [
            'user'  => $user->load('role'),
            'roles' => Role::orderBy('display_name')->get(),
            'teams' => Team::orderBy('name')->get(['id', 'name', 'short_code']),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $this->validated($request, $user);
        $newRole = Role::findOrFail($data['role_id']);

        if ($user->isSuperAdmin() && ! $newRole->isSuperAdmin()) {
            if ($user->is($request->user())) {
                return back()->withInput()->with('error', 'You can’t remove your own super admin role.');
            }
            if ($this->activeSuperAdmins() <= 1) {
                return back()->withInput()->with('error', 'This is the last super admin. Make someone else super admin first.');
            }
        }

        DB::transaction(function () use ($user, $data, $newRole) {
            $user->fill([
                'name'  => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
            ]);

            $roleChanged = (int) $user->role_id !== (int) $newRole->id;

            $user->forceFill([
                'role_id'              => $newRole->id,
                'team_id'              => $data['team_id'],
                'must_change_password' => $data['must_change_password'],
            ]);

            if (! empty($data['password'])) {
                $user->forceFill(['password' => $data['password'], 'password_changed_at' => now()]);
            }

            $user->save();

            // A new password always signs the account out everywhere.
            if (! empty($data['password'])) {
                $user->revokeAllTokens();
            }

            if ($roleChanged) {
                Audit::log('role_changed', $user, "Role → {$newRole->display_name}");
            }
        });

        return redirect()->route('admin.users.index')->with('success', 'Account updated.');
    }

    public function toggle(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You can’t deactivate your own account.');
        }

        if ($user->is_active && $user->isSuperAdmin() && $this->activeSuperAdmins() <= 1) {
            return back()->with('error', 'This is the last super admin and can’t be deactivated.');
        }

        $user->forceFill(['is_active' => ! $user->is_active])->save();

        if (! $user->is_active) {
            $user->revokeAllTokens();
        }

        return back()->with('success', $user->is_active ? 'Account activated.' : 'Account deactivated and signed out everywhere.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You can’t delete your own account.');
        }

        if ($user->isSuperAdmin() && $this->activeSuperAdmins() <= 1) {
            return back()->with('error', 'This is the last super admin and can’t be deleted.');
        }

        DB::transaction(function () use ($user) {
            $user->revokeAllTokens();
            $user->forceFill(['is_active' => false, 'phone' => null, 'email' => null, 'google_id' => null])->save();
            $user->delete();
        });

        return redirect()->route('admin.users.index')->with('success', 'Account deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?User $user): array
    {
        $request->merge([
            'phone' => $request->filled('phone') ? (Phone::normalize($request->input('phone')) ?? $request->input('phone')) : null,
            'email' => $request->filled('email') ? mb_strtolower(trim($request->input('email'))) : null,
        ]);

        $data = $request->validate([
            'name'                 => ['required', 'string', 'min:2', 'max:80'],
            'email'                => ['nullable', 'email:rfc', 'max:191', Rule::unique('users', 'email')->ignore($user?->id), 'required_without:phone'],
            'phone'                => ['nullable', 'string', new ValidPhone, Rule::unique('users', 'phone')->ignore($user?->id), 'required_without:email'],
            'password'             => [$user ? 'nullable' : 'required', 'confirmed', Password::min(8)->max(128)->letters()->numbers()],
            'role_id'              => ['required', 'integer', Rule::exists('roles', 'id')],
            'team_id'              => ['nullable', 'integer', Rule::exists('teams', 'id')],
            'must_change_password' => ['nullable', 'boolean'],
        ], [
            'email.required_without' => 'Give an email or a phone number so they can sign in.',
            'phone.required_without' => 'Give an email or a phone number so they can sign in.',
        ]);

        $data += ['email' => null, 'phone' => null, 'password' => null, 'team_id' => null];
        $data['name'] = trim(strip_tags($data['name']));
        $data['must_change_password'] = $request->boolean('must_change_password');

        $role = Role::find($data['role_id']);
        if ($role?->team_scoped && empty($data['team_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'team_id' => "A {$role->display_name} must be linked to their club.",
            ]);
        }

        return $data;
    }

    private function activeSuperAdmins(): int
    {
        return User::where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('name', 'super_admin'))
            ->count();
    }
}

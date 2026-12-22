<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Support\Audit;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Roles and the permission matrix. Permissions themselves are fixed in code
 * (App\Support\Permissions); here the super admin only ticks which role holds
 * which, and creates extra roles such as limited cabinet members.
 */
class RoleController extends Controller
{
    public function index(): View
    {
        $roles = Role::withCount(['users', 'permissions'])->orderByDesc('is_locked')->orderBy('display_name')->get();

        return view('admin.roles.index', [
            'roles' => $roles,
            'total' => count(Permissions::all()),
        ]);
    }

    public function create(): View
    {
        return view('admin.roles.form', ['role' => new Role, 'groups' => $this->groups(), 'assigned' => []]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'display_name'  => ['required', 'string', 'min:2', 'max:60'],
            'description'   => ['nullable', 'string', 'max:255'],
            'team_scoped'   => ['nullable', 'boolean'],
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        $name = Str::snake(Str::ascii($data['display_name']));
        if ($name === '' || Role::where('name', $name)->exists()) {
            return back()->withInput()->with('error', 'A role with that name already exists.');
        }

        DB::transaction(function () use ($data, $name, $request) {
            $role = Role::create([
                'name'         => $name,
                'slug'         => Str::slug($name),
                'display_name' => trim($data['display_name']),
                'description'  => $data['description'] ?? null,
                'is_system'    => false,
                'is_locked'    => false,
                'is_default'   => false,
                'team_scoped'  => $request->boolean('team_scoped'),
            ]);

            $this->syncPermissions($role, $data['permissions'] ?? []);
        });

        return redirect()->route('admin.roles.index')->with('success', 'Role created.');
    }

    public function edit(Role $role): View
    {
        return view('admin.roles.form', [
            'role'     => $role,
            'groups'   => $this->groups(),
            'assigned' => $role->permissions()->pluck('name')->all(),
        ]);
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        if ($role->is_locked) {
            return back()->with('error', "{$role->display_name} can’t be edited.");
        }

        $data = $request->validate([
            'display_name'  => ['required', 'string', 'min:2', 'max:60'],
            'description'   => ['nullable', 'string', 'max:255'],
            'team_scoped'   => ['nullable', 'boolean'],
            'permissions'   => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        DB::transaction(function () use ($role, $data, $request) {
            $role->update([
                'display_name' => trim($data['display_name']),
                'description'  => $data['description'] ?? null,
                'team_scoped'  => $request->boolean('team_scoped'),
            ]);

            $this->syncPermissions($role, $data['permissions'] ?? []);
        });

        return redirect()->route('admin.roles.index')->with('success', "{$role->display_name} saved. Changes apply on the next request — nobody needs to sign out.");
    }

    public function destroy(Role $role): RedirectResponse
    {
        if ($role->is_system) {
            return back()->with('error', 'Built-in roles can’t be deleted.');
        }

        $fan = Role::defaultRole();

        DB::transaction(function () use ($role, $fan) {
            // Nobody is left role-less: holders fall back to Fan.
            $role->users()->update(['role_id' => $fan?->id]);
            $role->permissions()->detach();
            $role->delete();
        });

        return back()->with('success', 'Role deleted. Its members are now Fans.');
    }

    /** @param string[] $names */
    private function syncPermissions(Role $role, array $names): void
    {
        $before = $role->permissions()->pluck('name')->all();
        $ids = Permission::whereIn('name', $names)->pluck('id');
        $role->permissions()->sync($ids);
        $after = Permission::whereIn('id', $ids)->pluck('name')->all();

        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));

        if ($added || $removed) {
            Audit::log('permissions_changed', $role, "Permissions for {$role->display_name}", ['added' => $added, 'removed' => $removed]);
        }
    }

    /** Catalogue groups with the rows from the permissions table. */
    private function groups(): array
    {
        $rows = Permission::all()->keyBy('name');

        return collect(Permissions::GROUPS)->map(fn ($g) => [
            'label' => $g['label'],
            'items' => collect($g['permissions'])->map(fn ($meta, $name) => [
                'name'        => $name,
                'label'       => $rows[$name]->display_name ?? $meta[0],
                'description' => $rows[$name]->description ?? $meta[1],
                'scoped'      => in_array($name, Permissions::TEAM_SCOPED, true),
            ])->values()->all(),
        ])->all();
    }
}

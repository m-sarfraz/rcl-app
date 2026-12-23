<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Phone;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Brings roles and permissions in line with App\Support\Permissions.
 *
 * Idempotent and safe to run on every deploy:
 *  - the permission table always mirrors the catalogue (new ones added,
 *    retired ones removed along with their role links);
 *  - roles that don't exist yet are created with their default permissions;
 *  - the one-off v1.0.1 upgrade applies default permission sets to the
 *    existing roles exactly once (marker in site_settings). After that the
 *    super admin owns every tick and this seeder never overrides them.
 */
class AccessControlSeeder extends Seeder
{
    private const MARKER = 'access_control_version';
    private const VERSION = '3';

    public function run(): void
    {
        DB::transaction(function () {
            $this->syncPermissions();
            $firstUpgrade = SiteSetting::get(self::MARKER) !== self::VERSION;
            $this->syncRoles($firstUpgrade);
            $this->applyGrants();
            $this->normalisePhones();
            SiteSetting::set(self::MARKER, self::VERSION);
        });
    }

    private function syncPermissions(): void
    {
        $order = 0;
        $keep = [];

        foreach (Permissions::GROUPS as $module => $group) {
            foreach ($group['permissions'] as $name => [$label, $description]) {
                Permission::updateOrCreate(['name' => $name], [
                    'display_name' => $label,
                    'label'        => $label,
                    'module'       => $module,
                    'description'  => $description,
                    'sort_order'   => $order++,
                ]);
                $keep[] = $name;
            }
        }

        // Retired names (the pre-1.0.1 `view_matches`, `score_matches`, …).
        Permission::whereNotIn('name', $keep)->get()->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
    }

    private function syncRoles(bool $applyDefaults): void
    {
        $defaults = Permissions::defaults();
        $ids = Permission::pluck('id', 'name');

        foreach (Permissions::ROLES as $name => [$display, $description, $locked, $teamScoped]) {
            $role = Role::firstWhere('name', $name);
            $isNew = $role === null;

            $role ??= new Role(['name' => $name]);
            $role->fill([
                'slug'         => $role->slug ?: Str::slug($name),
                'display_name' => $isNew || $applyDefaults ? $display : $role->display_name,
                'description'  => $isNew || $applyDefaults ? $description : $role->description,
                'is_system'    => true,
                'is_locked'    => $locked,
                'is_default'   => $name === 'fan',
                'team_scoped'  => $isNew || $applyDefaults ? $teamScoped : $role->team_scoped,
            ])->save();

            if (($isNew || $applyDefaults) && $name !== 'super_admin') {
                $role->permissions()->sync(
                    collect($defaults[$name] ?? [])->map(fn ($p) => $ids[$p] ?? null)->filter()->values()
                );
            }
        }

        // Only one default role.
        Role::where('name', '!=', 'fan')->update(['is_default' => false]);

        // Locked roles carry no explicit permissions: super admin bypasses, fan has none.
        Role::whereIn('name', ['super_admin', 'fan'])->get()->each(fn (Role $r) => $r->permissions()->sync([]));
    }

    /** One-off additive grants for permissions added after v1.0.1. */
    private function applyGrants(): void
    {
        $done = json_decode((string) SiteSetting::get('access_control_grants', '[]'), true) ?: [];
        $ids = Permission::pluck('id', 'name');

        foreach (Permissions::GRANTS as $version => $roles) {
            if (in_array($version, $done, true)) {
                continue;
            }
            foreach ($roles as $roleName => $perms) {
                $role = Role::firstWhere('name', $roleName);
                $role?->permissions()->syncWithoutDetaching(
                    collect($perms)->map(fn ($p) => $ids[$p] ?? null)->filter()->values()
                );
            }
            $done[] = $version;
        }

        SiteSetting::set('access_control_grants', json_encode(array_values($done)));
    }

    /** Existing free-text phones → E.164, or cleared if invalid / already taken. */
    private function normalisePhones(): void
    {
        $seen = [];

        User::withTrashed()->whereNotNull('phone')->orderBy('id')->get()->each(function (User $u) use (&$seen) {
            $normal = Phone::normalize($u->phone);

            if ($normal === null || isset($seen[$normal])) {
                $normal = null;
            }

            if ($normal !== null) {
                $seen[$normal] = true;
            }

            if ($normal !== $u->phone) {
                $u->forceFill(['phone' => $normal])->saveQuietly();
            }
        });
    }
}

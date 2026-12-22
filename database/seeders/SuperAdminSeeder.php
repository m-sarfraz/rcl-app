<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The owner's super admin account — the one that can sign in to the web
 * dashboard and create everyone else. Credentials come from .env
 * (SUPER_ADMIN_EMAIL / SUPER_ADMIN_PASSWORD), with config/rcl.php defaults.
 *
 * Idempotent: an existing account keeps the password it has now, so running
 * this on every deploy never resets a password the owner has changed.
 */
class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $role = Role::where('name', 'super_admin')->firstOrFail();
        $cfg  = config('rcl.super_admin');

        $user = User::withTrashed()->firstWhere('email', $cfg['email']);

        if ($user === null && blank($cfg['password'])) {
            $this->command?->warn('Super admin not created: set SUPER_ADMIN_PASSWORD in .env and run the seeder again.');

            return;
        }

        if ($user === null) {
            $user = new User([
                'name'     => $cfg['name'],
                'email'    => $cfg['email'],
                'password' => $cfg['password'],
            ]);
            $user->email_verified_at = now();
            $user->password_changed_at = now();
            $this->command?->info("Super admin created: {$cfg['email']}");
        } else {
            $user->restore();
            $this->command?->info("Super admin confirmed: {$cfg['email']} (password unchanged)");
        }

        $user->forceFill(['role_id' => $role->id, 'is_active' => true])->save();
    }
}

<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Kept so older docs and scripts that call `--class=RoleSeeder` still work.
 * Roles and permissions now live in App\Support\Permissions.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(AccessControlSeeder::class);
    }
}

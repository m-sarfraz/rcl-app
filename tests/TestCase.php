<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    private bool $accessSeeded = false;

    /** Roles and the permission catalogue, as a deploy would leave them. */
    protected function seedAccess(): void
    {
        if (! $this->accessSeeded) {
            $this->seed(AccessControlSeeder::class);
            $this->accessSeeded = true;
        }
    }

    /** A signed-in-able user holding the named role. */
    protected function userWithRole(string $role, array $attributes = []): User
    {
        $this->seedAccess();

        static $n = 0;
        $n++;

        $user = new User(array_merge([
            'name'     => ucfirst($role).' '.$n,
            'email'    => "{$role}{$n}@test.rcl",
            'phone'    => '+92300'.str_pad((string) (1000000 + $n), 7, '0', STR_PAD_LEFT),
            'password' => 'Password123',
        ], array_intersect_key($attributes, array_flip(['name', 'email', 'phone', 'password', 'locale']))));

        $user->forceFill(array_merge([
            'role_id'   => Role::where('name', $role)->value('id'),
            'is_active' => true,
        ], array_diff_key($attributes, array_flip(['name', 'email', 'phone', 'password', 'locale']))))->save();

        return $user->fresh();
    }

    /** Headers the current app build sends on every call. */
    protected function asApp(?User $user = null): static
    {
        // Each call is a new request, as in production. Without this, a guard
        // built between requests (e.g. by the audit log when a test creates a
        // user) keeps the previous request and its user.
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-App-Version', (string) config('rcl.min_app_version'));

        if ($user) {
            $token = $user->createToken('test', ['*'], now()->addDays(30))->plainTextToken;
            $this->withHeader('Authorization', 'Bearer '.$token);
        }

        return $this;
    }
}

<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function only_super_admins_get_into_the_dashboard(): void
    {
        $scorer = $this->userWithRole('senior_cabinet');

        $this->actingAs($scorer)->get('/admin')->assertRedirect('/');
        $this->assertGuest();
    }

    #[Test]
    public function the_super_admin_sees_every_dashboard_page(): void
    {
        $admin = $this->userWithRole('super_admin');

        foreach (['/admin', '/admin/users', '/admin/users/create', '/admin/roles', '/admin/roles/create', '/admin/activity', '/admin/health', '/admin/password'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }

        $role = Role::where('name', 'scorer')->first();
        $this->actingAs($admin)->get("/admin/roles/{$role->id}/edit")->assertOk()->assertSee('scoring.score');
    }

    #[Test]
    public function the_super_admin_can_create_another_super_admin(): void
    {
        $admin = $this->userWithRole('super_admin');
        $roleId = Role::where('name', 'super_admin')->value('id');

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Second Admin', 'email' => 'second@rcl.test', 'phone' => '03015556666',
            'password' => 'Secret2026', 'password_confirmation' => 'Secret2026',
            'role_id' => $roleId, 'must_change_password' => '1',
        ])->assertRedirect('/admin/users');

        $created = User::where('email', 'second@rcl.test')->first();
        $this->assertTrue($created->isSuperAdmin());
        $this->assertTrue($created->must_change_password);
        $this->assertSame('+923015556666', $created->phone);
    }

    #[Test]
    public function a_captain_must_be_linked_to_a_club(): void
    {
        $admin = $this->userWithRole('super_admin');

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Cap', 'phone' => '03015556667', 'password' => 'Secret2026', 'password_confirmation' => 'Secret2026',
            'role_id' => Role::where('name', 'captain')->value('id'),
        ])->assertSessionHasErrors('team_id');
    }

    #[Test]
    public function the_last_super_admin_cannot_be_demoted_or_deactivated(): void
    {
        $only = $this->userWithRole('super_admin');
        $other = $this->userWithRole('super_admin');
        $fanId = Role::where('name', 'fan')->value('id');

        // With two super admins, one may demote the other…
        $this->actingAs($only)->put("/admin/users/{$other->id}", [
            'name' => $other->name, 'email' => $other->email, 'phone' => $other->phone, 'role_id' => $fanId,
        ])->assertRedirect('/admin/users');
        $this->assertFalse($other->fresh()->isSuperAdmin());

        // …but nobody can demote or deactivate themselves.
        $this->actingAs($only)->put("/admin/users/{$only->id}", [
            'name' => $only->name, 'email' => $only->email, 'phone' => $only->phone, 'role_id' => $fanId,
        ]);
        $this->assertTrue($only->fresh()->isSuperAdmin());

        $this->actingAs($only)->patch("/admin/users/{$only->id}/toggle");
        $this->assertTrue($only->fresh()->is_active);
    }

    #[Test]
    public function ticking_a_permission_takes_effect_immediately_in_the_app(): void
    {
        $admin = $this->userWithRole('super_admin');
        $umpire = $this->userWithRole('umpire');
        $role = Role::where('name', 'umpire')->first();

        $this->asApp($umpire)->getJson('/api/v1/auth/me')->assertJsonPath('data.permissions', []);

        $this->actingAs($admin)->put("/admin/roles/{$role->id}", [
            'display_name' => 'Umpire', 'permissions' => ['scoring.score'],
        ])->assertRedirect('/admin/roles');

        $this->app['auth']->forgetGuards(); // a fresh request, as in production
        $this->asApp()->getJson('/api/v1/auth/me')->assertJsonPath('data.permissions', ['scoring.score']);
    }

    #[Test]
    public function locked_roles_cannot_be_edited_and_unknown_permissions_are_refused(): void
    {
        $admin = $this->userWithRole('super_admin');
        $fan = Role::where('name', 'fan')->first();
        $scorer = Role::where('name', 'scorer')->first();

        $this->actingAs($admin)->put("/admin/roles/{$fan->id}", ['display_name' => 'Fan', 'permissions' => ['matches.create']]);
        $this->assertSame(0, $fan->permissions()->count());

        $this->actingAs($admin)->put("/admin/roles/{$scorer->id}", ['display_name' => 'Scorer', 'permissions' => ['users.godmode']])
            ->assertSessionHasErrors('permissions.0');
    }
}

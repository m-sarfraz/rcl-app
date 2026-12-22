<?php

namespace Tests\Feature;

use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    private function register(array $overrides = [])
    {
        return $this->asApp()->postJson('/api/v1/auth/register', array_merge([
            'name'                  => 'Ali Khan',
            'phone'                 => '0300 1234567',
            'password'              => 'Cricket2026',
            'password_confirmation' => 'Cricket2026',
        ], $overrides));
    }

    #[Test]
    public function anyone_can_sign_up_with_name_phone_and_password_and_becomes_a_fan(): void
    {
        $this->register()
            ->assertCreated()
            ->assertJsonPath('data.user.phone', '+923001234567')
            ->assertJsonPath('data.user.role.name', 'fan')
            ->assertJsonPath('data.user.permissions', [])
            ->assertJsonStructure(['data' => ['token', 'expires_at']]);
    }

    #[Test]
    public function the_same_phone_cannot_register_twice_in_any_format(): void
    {
        $this->register()->assertCreated();
        $this->register(['phone' => '+92 300 1234567'])->assertStatus(422)->assertJsonStructure(['errors' => ['phone']]);
    }

    #[Test]
    public function invalid_phones_and_weak_passwords_are_refused(): void
    {
        $this->register(['phone' => '12345'])->assertStatus(422)->assertJsonStructure(['errors' => ['phone']]);
        $this->register(['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
        $this->register(['password_confirmation' => 'Different99'])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
    }

    #[Test]
    public function sign_up_cannot_choose_its_own_role(): void
    {
        $adminRole = \App\Models\Role::where('name', 'super_admin')->value('id');

        $this->register(['role_id' => $adminRole, 'is_active' => true, 'team_id' => 1])
            ->assertCreated()
            ->assertJsonPath('data.user.role.name', 'fan')
            ->assertJsonPath('data.user.is_super_admin', false);
    }

    #[Test]
    public function login_works_with_phone_in_any_format_or_with_email(): void
    {
        $user = $this->userWithRole('scorer', ['phone' => '+923331112222', 'email' => 'scorer@rcl.test']);

        foreach (['03331112222', '+92 333 1112222', 'SCORER@rcl.test'] as $identifier) {
            $this->asApp()->postJson('/api/v1/auth/login', ['identifier' => $identifier, 'password' => 'Password123'])
                ->assertOk()
                ->assertJsonPath('data.user.id', $user->id)
                ->assertJsonPath('data.user.role.name', 'scorer');
        }
    }

    #[Test]
    public function unknown_account_and_wrong_password_get_the_same_answer(): void
    {
        $this->userWithRole('fan', ['phone' => '+923331112222']);

        $wrong = $this->asApp()->postJson('/api/v1/auth/login', ['identifier' => '03331112222', 'password' => 'nope12345']);
        $none  = $this->asApp()->postJson('/api/v1/auth/login', ['identifier' => '03459998888', 'password' => 'nope12345']);

        $wrong->assertStatus(422);
        $none->assertStatus(422);
        $this->assertSame($wrong->json('message'), $none->json('message'));
    }

    #[Test]
    public function repeated_wrong_passwords_are_throttled(): void
    {
        $this->userWithRole('fan', ['phone' => '+923331112222']);

        for ($i = 0; $i < 5; $i++) {
            $this->asApp()->postJson('/api/v1/auth/login', ['identifier' => '03331112222', 'password' => 'wrong'.$i]);
        }

        $this->asApp()->postJson('/api/v1/auth/login', ['identifier' => '03331112222', 'password' => 'Password123'])
            ->assertStatus(429);
    }

    #[Test]
    public function a_deactivated_account_cannot_sign_in_or_use_a_token(): void
    {
        $user = $this->userWithRole('scorer');
        $token = $user->createToken('t')->plainTextToken;
        $user->forceFill(['is_active' => false])->save();

        $this->asApp()->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => 'Password123'])
            ->assertStatus(403);

        $this->withHeader('Authorization', "Bearer {$token}")->asApp()->getJson('/api/v1/auth/me')
            ->assertStatus(403);
        $this->assertSame(0, $user->tokens()->count(), 'Tokens are revoked on the spot.');
    }

    #[Test]
    public function me_lists_exactly_the_role_permissions(): void
    {
        $this->asApp($this->userWithRole('captain'))->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.permissions', fn ($p) => collect($p)->sort()->values()->all() === ['players.create', 'players.edit', 'teams.edit'])
            ->assertJsonPath('data.role.team_scoped', true);
    }

    #[Test]
    public function the_super_admin_holds_every_permission(): void
    {
        $perms = $this->asApp($this->userWithRole('super_admin'))->getJson('/api/v1/auth/me')->json('data.permissions');

        $this->assertEqualsCanonicalizing(\App\Support\Permissions::all(), $perms);
    }

    #[Test]
    public function old_app_builds_are_told_to_update(): void
    {
        $this->postJson('/api/v1/auth/login', ['identifier' => 'x@y.z', 'password' => 'whatever1'])
            ->assertStatus(426)->assertJsonPath('code', 'app_update_required');

        $this->withHeader('X-App-Version', '1.0.5')->postJson('/api/v1/auth/login', ['identifier' => 'x@y.z', 'password' => 'whatever1'])
            ->assertStatus(426);
    }

    #[Test]
    public function password_reset_by_emailed_code(): void
    {
        Mail::fake();
        $user = $this->userWithRole('fan', ['email' => 'fan@rcl.test']);
        $old = $user->createToken('old')->plainTextToken;

        $this->asApp()->postJson('/api/v1/auth/forgot', ['email' => 'fan@rcl.test'])->assertOk();

        // Plant a known code, as the email would have carried.
        PasswordResetCode::where('user_id', $user->id)->update(['code_hash' => Hash::make('123456')]);

        $this->asApp()->postJson('/api/v1/auth/reset', [
            'email' => 'fan@rcl.test', 'code' => '000000', 'password' => 'NewPass2026', 'password_confirmation' => 'NewPass2026',
        ])->assertStatus(422);

        $this->asApp()->postJson('/api/v1/auth/reset', [
            'email' => 'fan@rcl.test', 'code' => '123456', 'password' => 'NewPass2026', 'password_confirmation' => 'NewPass2026',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPass2026', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count(), 'A reset signs out every device.');

        // The code is single-use.
        $this->asApp()->postJson('/api/v1/auth/reset', [
            'email' => 'fan@rcl.test', 'code' => '123456', 'password' => 'Other2026x', 'password_confirmation' => 'Other2026x',
        ])->assertStatus(422);
    }

    #[Test]
    public function forgot_password_does_not_reveal_whether_an_email_exists(): void
    {
        Mail::fake();
        $this->userWithRole('fan', ['email' => 'fan@rcl.test']);

        $a = $this->asApp()->postJson('/api/v1/auth/forgot', ['email' => 'fan@rcl.test']);
        $b = $this->asApp()->postJson('/api/v1/auth/forgot', ['email' => 'nobody@rcl.test']);

        $a->assertOk();
        $b->assertOk();
        $this->assertSame($a->json('message'), $b->json('message'));
    }

    #[Test]
    public function changing_password_needs_the_current_one_and_signs_out_other_devices(): void
    {
        $user = $this->userWithRole('fan');
        $user->createToken('other-phone');

        $this->asApp($user)->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong', 'password' => 'Brand2026new', 'password_confirmation' => 'Brand2026new',
        ])->assertStatus(422);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'Password123', 'password' => 'Brand2026new', 'password_confirmation' => 'Brand2026new',
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count(), 'Only the current device stays signed in.');
    }

    #[Test]
    public function a_phone_can_be_added_after_google_sign_up(): void
    {
        $user = $this->userWithRole('fan');
        $user->forceFill(['phone' => null])->save();

        $this->asApp($user)->getJson('/api/v1/auth/me')->assertJsonPath('data.needs_phone', true);
        $this->putJson('/api/v1/auth/phone', ['phone' => '0321 7654321'])
            ->assertOk()->assertJsonPath('data.phone', '+923217654321')->assertJsonPath('data.needs_phone', false);
    }

    #[Test]
    public function google_sign_in_is_off_until_configured(): void
    {
        config(['rcl.google_client_ids' => []]);

        $this->asApp()->postJson('/api/v1/auth/google', ['id_token' => 'x'])
            ->assertStatus(503)->assertJsonPath('code', 'google_disabled');
    }

    #[Test]
    public function google_tokens_for_another_app_are_rejected(): void
    {
        config(['rcl.google_client_ids' => ['our-client.apps.googleusercontent.com']]);
        \Illuminate\Support\Facades\Http::fake([
            'oauth2.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'aud' => 'someone-else.apps.googleusercontent.com', 'iss' => 'accounts.google.com',
                'exp' => time() + 600, 'email_verified' => 'true', 'sub' => '42', 'email' => 'a@gmail.com',
            ]),
        ]);

        $this->asApp()->postJson('/api/v1/auth/google', ['id_token' => 'x'])->assertStatus(401);
    }

    #[Test]
    public function a_valid_google_token_creates_a_fan_who_must_add_a_phone(): void
    {
        config(['rcl.google_client_ids' => ['our-client.apps.googleusercontent.com']]);
        \Illuminate\Support\Facades\Http::fake([
            'oauth2.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'aud' => 'our-client.apps.googleusercontent.com', 'iss' => 'https://accounts.google.com',
                'exp' => time() + 600, 'email_verified' => 'true', 'sub' => '42', 'email' => 'Fan@Gmail.com', 'name' => 'Gee Fan',
            ]),
        ]);

        $this->asApp()->postJson('/api/v1/auth/google', ['id_token' => 'x'])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'fan@gmail.com')
            ->assertJsonPath('data.user.role.name', 'fan')
            ->assertJsonPath('data.user.needs_phone', true);
    }

    #[Test]
    public function deleting_an_account_removes_personal_details(): void
    {
        $user = $this->userWithRole('fan', ['email' => 'bye@rcl.test']);

        $this->asApp($user)->deleteJson('/api/v1/auth/me', ['password' => 'Password123'])->assertOk();

        $row = User::withTrashed()->find($user->id);
        $this->assertNull($row->email);
        $this->assertNull($row->phone);
        $this->assertNotNull($row->deleted_at);
    }

    #[Test]
    public function poll_votes_need_an_account(): void
    {
        $this->asApp()->postJson('/api/v1/polls/1/vote', ['option_id' => 1])->assertStatus(401);
    }
}

<?php

namespace App\Models;

use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use Concerns\LogsActivity;

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /*
     | Deliberately excludes role_id, team_id, is_active and the password
     | flags: those are set explicitly by the super admin or the auth flow,
     | never by mass assignment from a request.
     */
    protected $fillable = [
        'name', 'email', 'password', 'google_id', 'avatar', 'phone', 'locale',
    ];

    protected $hidden = ['password', 'remember_token', 'admin_hash', 'google_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at'    => 'datetime',
            'password_changed_at'  => 'datetime',
            'last_login_at'        => 'datetime',
            'password'             => 'hashed',
            'is_active'            => 'boolean',
            'must_change_password' => 'boolean',
            'frozen_at'            => 'datetime',
        ];
    }

    /** Per-request memo of the role's permission names. */
    private ?array $permissionCache = null;

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->name === 'super_admin';
    }

    /** Anyone holding a role other than the default fan role. */
    public function isAdmin(): bool
    {
        return $this->role_id !== null && $this->role?->name !== 'fan';
    }

    public function hasPermission(string $permission): bool
    {
        if (! $this->is_active || $this->isFrozen()) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->isTeamFrozen()) {
            return false;
        }

        return in_array($permission, $this->permissionNames(), true);
    }

    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Team-scoped roles (Captain) may only use team permissions on their own
     * club; everyone else holding the permission may use it on any club.
     */
    public function canForTeam(string $permission, ?int $teamId): bool
    {
        if (! $this->hasPermission($permission)) {
            return false;
        }

        if ($this->isSuperAdmin() || ! $this->role?->team_scoped || ! in_array($permission, Permissions::TEAM_SCOPED, true)) {
            return true;
        }

        return $teamId !== null && (int) $this->team_id === (int) $teamId;
    }

    /** Account frozen by the super admin: signed in, view only. */
    public function isFrozen(): bool
    {
        return $this->frozen_at !== null && ! $this->isSuperAdmin();
    }

    private ?bool $teamFrozenMemo = null;

    /**
     * A team-scoped role (Captain) loses every write the moment their club is
     * closed, or banned / withdrawn for the current edition. Checked on each
     * request, so there is nothing to revoke and nothing to wait for.
     */
    public function isTeamFrozen(): bool
    {
        if ($this->teamFrozenMemo !== null) {
            return $this->teamFrozenMemo;
        }

        if (! $this->role?->team_scoped || $this->team_id === null) {
            return $this->teamFrozenMemo = false;
        }

        $team = $this->team;
        if (! $team || ! $team->is_active) {
            return $this->teamFrozenMemo = true;
        }

        $edition = Edition::current()->value('id');
        $status = $edition ? \Illuminate\Support\Facades\DB::table('edition_teams')
            ->where('edition_id', $edition)->where('team_id', $team->id)->value('status') : null;

        return $this->teamFrozenMemo = in_array($status, ['banned', 'withdrawn'], true);
    }

    /** Why this account is view-only, or null. */
    public function freezeReason(): ?string
    {
        if (! $this->is_active) {
            return 'account_inactive';
        }
        if ($this->isFrozen()) {
            return 'account_frozen';
        }

        return $this->isTeamFrozen() ? 'team_frozen' : null;
    }

    /** @return string[] */
    public function permissionNames(): array
    {
        if (! $this->is_active || $this->isFrozen() || $this->isTeamFrozen()) {
            return [];
        }

        if ($this->isSuperAdmin()) {
            return Permissions::all();
        }

        return $this->permissionCache ??= $this->role
            ? $this->role->permissions()->pluck('name')->all()
            : [];
    }

    public function hasRole(string $role): bool
    {
        return $this->role?->name === $role;
    }

    /** Revoke every app token — after a password change, reset or deactivation. */
    public function revokeAllTokens(): void
    {
        $this->tokens()->delete();
    }
}

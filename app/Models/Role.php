<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use Concerns\LogsActivity;

    protected $fillable = ['name', 'slug', 'display_name', 'description', 'is_system', 'is_locked', 'is_default', 'team_scoped'];

    protected $casts = [
        'is_system'   => 'boolean',
        'is_locked'   => 'boolean',
        'is_default'  => 'boolean',
        'team_scoped' => 'boolean',
    ];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->permissions->contains('name', $permission);
    }

    public function isSuperAdmin(): bool
    {
        return $this->name === 'super_admin';
    }

    /** The role every new sign-up gets. */
    public static function defaultRole(): ?self
    {
        return static::where('is_default', true)->first() ?? static::where('name', 'fan')->first();
    }
}

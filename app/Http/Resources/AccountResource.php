<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user as the app sees them. `permissions` is the flat list the
 * app uses to show and hide every button; the server checks the same list
 * again on every write, so hiding is a convenience, never the protection.
 */
class AccountResource extends JsonResource
{
    use Concerns\HasMediaUrl;

    public function toArray(Request $request): array
    {
        $role = $this->role;

        return [
            'id'                   => $this->id,
            'name'                 => $this->name,
            'email'                => $this->email,
            'phone'                => $this->phone,
            'avatar'               => $this->mediaUrl($this->avatar),
            'locale'               => $this->locale ?? 'en',
            'role'                 => $role ? [
                'name'         => $role->name,
                'display_name' => $role->display_name,
                'team_scoped'  => (bool) $role->team_scoped,
            ] : null,
            'team'                 => $this->team ? [
                'id'         => $this->team->id,
                'name'       => $this->team->name,
                'short_code' => $this->team->short_code,
            ] : null,
            'permissions'          => $this->permissionNames(),
            'is_super_admin'       => $this->isSuperAdmin(),
            'is_staff'             => $this->isAdmin(),
            'needs_phone'          => $this->phone === null,
            'must_change_password' => (bool) $this->must_change_password,
            'has_password'         => $this->password !== null,
            // Why the account is view-only right now (null = full access).
            'read_only'            => $this->freezeReason(),
            'read_only_message'    => match ($this->freezeReason()) {
                'account_frozen' => __('auth.frozen'),
                'team_frozen'    => __('auth.team_frozen'),
                default          => null,
            },
        ];
    }
}

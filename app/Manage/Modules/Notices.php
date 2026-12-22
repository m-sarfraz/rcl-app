<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class Notices extends Module
{
    public function key(): string { return 'notices'; }
    public function model(): string { return Notification::class; }
    public function permissions(): array { return ['create' => 'notifications.manage', 'edit' => 'notifications.manage', 'delete' => 'notifications.manage']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'message'    => ['required', 'string', 'max:500'],
            'type'       => ['required', Rule::in(['info', 'live_update', 'suspension', 'fine', 'announcement'])],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'is_ticker'  => ['sometimes', 'boolean'],
            'is_active'  => ['sometimes', 'boolean'],
        ];
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        if (isset($data['message'])) {
            $data['message'] = trim(strip_tags($data['message']));
        }

        return $model ? $data : $data + ['is_active' => true, 'is_ticker' => true, 'created_by' => $user->id];
    }
}

<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\User;
use App\Models\VccCabinet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Cabinet extends Module
{
    public function key(): string { return 'cabinet'; }
    public function model(): string { return VccCabinet::class; }
    public function permissions(): array { return ['create' => 'vcc.manage', 'edit' => 'vcc.manage', 'delete' => 'vcc.manage']; }
    public function images(): array { return ['photo' => ['vcc/photos', 800]]; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'name'          => ['required', 'string', 'max:191'],
            'role_title'    => ['required', 'string', 'max:191'],
            'bio'           => ['nullable', 'string', 'max:2000'],
            'phone'         => ['nullable', 'string', 'max:20'],
            'village'       => ['nullable', 'string', 'max:191'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active'     => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->orderBy('display_order')->orderBy('name');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        return $model ? $data : $data + ['display_order' => 0, 'is_active' => true];
    }
}

<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\Sponsor;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Sponsors extends Module
{
    public function key(): string { return 'sponsors'; }
    public function model(): string { return Sponsor::class; }
    public function permissions(): array { return ['create' => 'sponsors.manage', 'edit' => 'sponsors.manage', 'delete' => 'sponsors.manage']; }
    public function images(): array { return ['logo' => ['sponsors', 800]]; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'name'          => ['required', 'string', 'max:191'],
            'website'       => ['nullable', 'url:http,https', 'max:191'],
            'tier'          => ['required', Rule::in(['title', 'gold', 'silver', 'general'])],
            'description'   => ['nullable', 'string', 'max:2000'],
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

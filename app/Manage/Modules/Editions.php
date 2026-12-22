<?php

namespace App\Manage\Modules;

use App\Manage\ManageConflict;
use App\Manage\Module;
use App\Models\Edition;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Editions extends Module
{
    public function key(): string { return 'editions'; }
    public function model(): string { return Edition::class; }
    public function permissions(): array { return ['create' => 'editions.create', 'edit' => 'editions.edit', 'delete' => 'editions.delete']; }
    public function images(): array { return ['thumbnail' => ['editions/thumbnails', 800], 'banner' => ['editions/banners', 1920]]; }
    public function with(): array { return ['teams:id,name,short_code,logo']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'name'           => ['required', 'string', 'max:191'],
            'edition_number' => ['required', 'integer', 'min:1', 'max:999', Rule::unique('editions', 'edition_number')->ignore($model?->id)],
            'host_village'   => ['required', 'string', 'max:191'],
            'start_date'     => ['nullable', 'date'],
            'end_date'       => ['nullable', 'date', 'after_or_equal:start_date'],
            'status'         => ['required', Rule::in(['upcoming', 'active', 'completed', 'archived'])],
            'description'    => ['nullable', 'string', 'max:5000'],
            'team_ids'       => ['sometimes', 'array', 'max:64'],
            'team_ids.*'     => ['integer', 'distinct', 'exists:teams,id'],
            'set_as_current' => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->orderByDesc('edition_number');
    }

    public function saved(Model $model, array $data, User $user, bool $created): void
    {
        if (array_key_exists('team_ids', $data)) {
            $model->teams()->sync($data['team_ids']);
        }

        if (! empty($data['set_as_current'])) {
            Edition::whereKeyNot($model->id)->where('is_current', true)->update(['is_current' => false]);
            $model->forceFill(['is_current' => true])->save();
        }
    }

    public function deleting(Model $model): void
    {
        if ($model->matches()->exists()) {
            throw new ManageConflict(__('api.in_use').' (fixtures)', 'in_use');
        }
    }
}

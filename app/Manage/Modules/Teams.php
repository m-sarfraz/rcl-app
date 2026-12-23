<?php

namespace App\Manage\Modules;

use App\Manage\ManageConflict;
use App\Manage\Module;
use App\Models\CricketMatch;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Teams extends Module
{
    public function key(): string { return 'teams'; }
    public function model(): string { return Team::class; }
    public function permissions(): array { return ['create' => 'teams.create', 'edit' => 'teams.edit', 'delete' => 'teams.delete']; }
    public function images(): array { return ['logo' => ['teams/logos', 512], 'cover_photo' => ['teams/covers', 1600]]; }

    public function rules(?Model $model, User $user): array
    {
        $hex = ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];

        return [
            'name'            => ['required', 'string', 'max:191'],
            'village_name'    => ['required', 'string', 'max:191'],
            'short_code'      => ['required', 'string', 'max:5', 'alpha_dash', Rule::unique('teams', 'short_code')->ignore($model?->id)],
            'primary_color'   => $hex,
            'secondary_color' => $hex,
            'description'     => ['nullable', 'string', 'max:5000'],
            'is_active'       => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->where('is_placeholder', false)->when($request->string('q')->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('short_code', 'like', "%{$s}%")))
            ->orderBy('name');
    }

    public function teamIds(?Model $model, array $data): ?array
    {
        return $model ? [(int) $model->id] : null;
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        // A captain edits their club's look and details, not its identity.
        if ($model && $user->role?->team_scoped) {
            unset($data['short_code'], $data['is_active']);
        }

        return $data;
    }

    public function deleting(Model $model): void
    {
        if (CricketMatch::where('home_team_id', $model->id)->orWhere('away_team_id', $model->id)->exists()) {
            throw new ManageConflict(__('api.in_use').' (fixtures) — deactivate the club instead.', 'in_use');
        }
    }
}

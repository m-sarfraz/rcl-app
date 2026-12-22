<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\DemeritPoint;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Demerits extends Module
{
    public function key(): string { return 'demerits'; }
    public function model(): string { return DemeritPoint::class; }
    public function permissions(): array { return ['create' => 'demerits.manage', 'edit' => 'demerits.manage', 'delete' => 'demerits.manage']; }
    public function with(): array { return ['team:id,name,short_code', 'player:id,name']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            // "player", "team" or a custom tab name such as "umpire".
            'target_type'   => ['required', 'string', 'max:30', 'regex:/^[a-z0-9_-]+$/'],
            'team_id'       => ['nullable', 'required_if:target_type,player,team', 'integer', 'exists:teams,id'],
            'player_id'     => ['nullable', 'required_if:target_type,player', 'integer', 'exists:players,id'],
            'target_name'   => ['nullable', 'string', 'max:191'],
            'edition_id'    => ['nullable', 'integer', 'exists:editions,id'],
            'match_id'      => ['nullable', 'integer', 'exists:cricket_matches,id'],
            'points'        => ['required', 'integer', 'min:1', 'max:10'],
            'reason'        => ['required', 'string', 'max:1000'],
            'incident_date' => ['required', 'date'],
            'notes'         => ['nullable', 'string', 'max:2000'],
            'is_active'     => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->string('target_type')->toString(), fn ($q, $t) => $q->where('target_type', $t))
            ->when($request->integer('edition_id'), fn ($q, $id) => $q->where('edition_id', $id))
            ->latest('incident_date');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        if (isset($data['target_type'])) {
            $data['target_type'] = strtolower($data['target_type']);
            if (! in_array($data['target_type'], ['player', 'team'], true) && empty($data['target_name']) && ! $model?->target_name) {
                throw \Illuminate\Validation\ValidationException::withMessages(['target_name' => 'Name who the points are for.']);
            }
        }

        if (! $model) {
            $data += ['is_active' => true, 'issued_by' => $user->id];
        }

        return $data;
    }
}

<?php

namespace App\Manage\Modules;

use App\Manage\ManageConflict;
use App\Manage\Module;
use App\Manage\Roster;
use App\Models\Player;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class Players extends Module
{
    public function key(): string { return 'players'; }
    public function model(): string { return Player::class; }
    public function permissions(): array { return ['create' => 'players.create', 'edit' => 'players.edit', 'delete' => 'players.delete']; }
    public function images(): array { return ['photo' => ['players/photos', 800]]; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'name'                  => ['required', 'string', 'max:191'],
            'father_name'           => ['nullable', 'string', 'max:191'],
            'jersey_number'         => ['nullable', 'string', 'max:10'],
            'date_of_birth'         => ['nullable', 'date', 'before:today'],
            'role'                  => ['required', Rule::in(['batsman', 'bowler', 'all_rounder', 'wicket_keeper'])],
            'batting_style'         => ['required', Rule::in(['right_hand', 'left_hand'])],
            'bowling_style'         => ['required', Rule::in(['right_arm_fast', 'right_arm_medium', 'right_arm_spin', 'left_arm_fast', 'left_arm_medium', 'left_arm_spin', 'none'])],
            'bowling_action_status' => ['sometimes', Rule::in(['legal', 'flagged', 'banned'])],
            'phone'                 => ['nullable', 'string', 'max:20'],
            'bio'                   => ['nullable', 'string', 'max:2000'],
            'is_active'             => ['sometimes', 'boolean'],
            // Joining a club squad — only when creating.
            'team_id'               => [$model ? 'prohibited' : 'nullable', 'integer', 'exists:teams,id'],
            'edition_id'            => [$model ? 'prohibited' : 'nullable', 'integer', 'exists:editions,id'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->string('q')->toString(), fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->when($request->integer('team_id'), function ($q, $teamId) use ($request) {
                $edition = $request->integer('edition_id') ?: Roster::currentEditionId();
                $q->whereIn('id', DB::table('player_team_editions')->where('team_id', $teamId)->where('edition_id', $edition)->select('player_id'));
            })
            ->orderBy('name');
    }

    public function teamIds(?Model $model, array $data): ?array
    {
        return $model ? Roster::teamsOf((int) $model->id) : [isset($data['team_id']) ? (int) $data['team_id'] : null];
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        // Bowling action is decided by the bans committee, not the club.
        if (! $user->hasPermission('bans.manage')) {
            unset($data['bowling_action_status']);
        }

        if (! $model) {
            $data['bowling_action_status'] ??= 'legal';
            $data['is_active'] ??= true;
        }

        return $data;
    }

    public function saved(Model $model, array $data, User $user, bool $created): void
    {
        if ($created && ! empty($data['team_id'])) {
            $edition = $data['edition_id'] ?? Roster::currentEditionId();
            if ($edition) {
                Roster::add((int) $model->id, (int) $data['team_id'], (int) $edition);
            }
        }
    }

    public function deleting(Model $model): void
    {
        if ($model->battingScorecards()->exists() || $model->bowlingScorecards()->exists()) {
            throw new ManageConflict(__('api.in_use').' (scorecards) — deactivate the player instead.', 'in_use');
        }
    }
}

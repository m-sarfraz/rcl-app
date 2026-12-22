<?php

namespace App\Manage\Modules;

use App\Manage\ManageConflict;
use App\Manage\Module;
use App\Models\CricketMatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Matches extends Module
{
    public function key(): string { return 'matches'; }
    public function model(): string { return CricketMatch::class; }
    public function permissions(): array { return ['create' => 'matches.create', 'edit' => 'matches.edit', 'delete' => 'matches.delete']; }
    public function with(): array { return ['homeTeam:id,name,short_code,logo', 'awayTeam:id,name,short_code,logo', 'edition:id,name']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'edition_id'     => ['required', 'integer', 'exists:editions,id'],
            'home_team_id'   => ['required', 'integer', 'exists:teams,id', 'different:away_team_id'],
            'away_team_id'   => ['required', 'integer', 'exists:teams,id'],
            'match_number'   => ['required', 'string', 'max:20'],
            'match_type'     => ['required', Rule::in(['group', 'quarter_final', 'semi_final', 'final'])],
            'venue'          => ['required', 'string', 'max:191'],
            'scheduled_at'   => ['required', 'date'],
            'overs_per_side' => ['required', 'integer', 'min:1', 'max:50'],
            'status'         => ['sometimes', Rule::in(['upcoming', 'postponed'])],
            'umpire1_id'     => ['nullable', 'integer', 'exists:users,id'],
            'umpire2_id'     => ['nullable', 'integer', 'exists:users,id'],
            'scorer_id'      => ['nullable', 'integer', 'exists:users,id'],
            'notes'          => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->integer('edition_id'), fn ($q, $id) => $q->where('edition_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->integer('team_id'), fn ($q, $id) => $q->where(fn ($w) => $w->where('home_team_id', $id)->orWhere('away_team_id', $id)))
            ->orderBy('scheduled_at');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        if ($model && $model->innings()->exists()) {
            // Once balls exist, the teams, overs and status belong to the scoring console.
            foreach (['home_team_id', 'away_team_id', 'overs_per_side', 'status', 'edition_id'] as $locked) {
                if (array_key_exists($locked, $data) && (string) $data[$locked] !== (string) $model->getAttribute($locked)) {
                    throw new ManageConflict('Scoring has started — change teams, overs or status from the scoring console.', 'has_scoring');
                }
            }
        }

        if (! $model) {
            $data['status'] = $data['status'] ?? 'upcoming';
        }

        return $data;
    }

    public function saved(Model $model, array $data, User $user, bool $created): void
    {
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($model) {
            \Illuminate\Support\Facades\Cache::forget("points_table_{$model->edition_id}");
            \Illuminate\Support\Facades\Cache::forget("live_match_{$model->id}");
        });
    }

    public function deleting(Model $model): void
    {
        if ($model->innings()->exists()) {
            throw new ManageConflict('This match has scoring. Abandon it from the scoring console instead.', 'has_scoring');
        }
    }
}

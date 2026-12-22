<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\Fine;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Fines extends Module
{
    public function key(): string { return 'fines'; }
    public function model(): string { return Fine::class; }
    public function permissions(): array { return ['create' => 'fines.manage', 'edit' => 'fines.manage', 'delete' => 'fines.manage']; }
    public function viewPermission(): string { return 'fines.manage|fines.status'; }
    public function with(): array { return ['team:id,name,short_code', 'player:id,name', 'edition:id,name']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'team_id'        => ['required', 'integer', 'exists:teams,id'],
            'player_id'      => ['nullable', 'integer', 'exists:players,id'],
            'edition_id'     => ['required', 'integer', 'exists:editions,id'],
            'match_id'       => ['nullable', 'integer', 'exists:cricket_matches,id'],
            'amount'         => ['required', 'numeric', 'min:1', 'max:10000000'],
            'description'    => ['required', 'string', 'max:500'],
            'violation_type' => ['required', Rule::in(['code_of_conduct', 'chucking', 'disciplinary_card', 'misconduct', 'other'])],
            'card_type'      => ['sometimes', Rule::in(['yellow', 'red', 'none'])],
            'due_date'       => ['nullable', 'date'],
            'admin_notes'    => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->integer('edition_id'), fn ($q, $id) => $q->where('edition_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->integer('team_id'), fn ($q, $id) => $q->where('team_id', $id))
            ->latest('id');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        if (! $model) {
            $data += ['status' => 'unpaid', 'card_type' => 'none', 'issued_by' => $user->id];
        }

        return $data;
    }
}

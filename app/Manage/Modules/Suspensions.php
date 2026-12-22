<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\PlayerSuspension;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Suspensions extends Module
{
    public function key(): string { return 'suspensions'; }
    public function model(): string { return PlayerSuspension::class; }
    public function permissions(): array { return ['create' => 'suspensions.manage', 'edit' => 'suspensions.manage', 'delete' => 'suspensions.manage']; }
    public function with(): array { return ['player:id,name,photo']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'player_id'         => ['required', 'integer', 'exists:players,id'],
            'fine_id'           => ['nullable', 'integer', 'exists:fines,id'],
            'type'              => ['required', Rule::in(['suspension', 'ban'])],
            'reason'            => ['required', 'string', 'max:191'],
            'start_date'        => ['required', 'date'],
            'end_date'          => ['nullable', 'date', 'after_or_equal:start_date'],
            'matches_suspended' => ['nullable', 'integer', 'min:0', 'max:100'],
            'is_active'         => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))->latest('start_date');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        return $model ? $data : $data + ['is_active' => true, 'issued_by' => $user->id];
    }
}

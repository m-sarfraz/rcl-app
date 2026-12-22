<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\FinanceTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Finance extends Module
{
    public function key(): string { return 'finance'; }
    public function model(): string { return FinanceTransaction::class; }
    public function permissions(): array { return ['create' => 'finance.manage', 'edit' => 'finance.manage', 'delete' => 'finance.manage']; }
    public function viewPermission(): string { return 'finance.view|finance.manage'; }
    public function with(): array { return ['team:id,name,short_code']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'edition_id'       => ['required', 'integer', 'exists:editions,id'],
            'type'             => ['required', Rule::in(['income', 'expense'])],
            'category'         => ['required', Rule::in(['entry_fee', 'sponsorship', 'umpire_fee', 'scorer_fee', 'groundsman_fee', 'equipment', 'prize_money', 'fine_collection', 'other'])],
            'amount'           => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            'description'      => ['required', 'string', 'max:191'],
            'transaction_date' => ['required', 'date'],
            'reference_number' => ['nullable', 'string', 'max:191'],
            'team_id'          => ['nullable', 'integer', 'exists:teams,id'],
            'match_id'         => ['nullable', 'integer', 'exists:cricket_matches,id'],
            'notes'            => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->integer('edition_id'), fn ($q, $id) => $q->where('edition_id', $id))
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->latest('transaction_date')->latest('id');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        return $model ? $data : $data + ['recorded_by' => $user->id];
    }
}

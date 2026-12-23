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
    public const CATEGORIES = [
        'entry_fee', 'sponsorship', 'donation', 'fine_collection', 'umpire_fee', 'scorer_fee', 'groundsman_fee', 'ground',
        'balls', 'equipment', 'refreshments', 'transport', 'printing', 'prize_money', 'other',
    ];

    public function key(): string { return 'finance'; }
    public function model(): string { return FinanceTransaction::class; }
    public function permissions(): array { return ['create' => 'finance.manage|finance.expense', 'edit' => 'finance.manage|finance.expense', 'delete' => 'finance.manage']; }
    public function viewPermission(): string { return 'finance.view|finance.manage|finance.expense'; }
    public function images(): array { return ['receipt_path' => ['receipts', 1600]]; }
    public function with(): array { return ['team:id,name,short_code']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'edition_id'       => ['required', 'integer', 'exists:editions,id'],
            'type'             => ['required', Rule::in(['income', 'expense'])],
            'category'         => ['required', Rule::in(self::CATEGORIES)],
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
        // Expense recorders (finance.expense without finance.manage) may only
        // change entries they recorded themselves.
        if ($model && ! $user->hasPermission('finance.manage') && (int) $model->recorded_by !== (int) $user->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException(__('api.own_entries_only'));
        }

        return $model ? $data : $data + ['recorded_by' => $user->id];
    }
}

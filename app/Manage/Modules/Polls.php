<?php

namespace App\Manage\Modules;

use App\Manage\ManageConflict;
use App\Manage\Module;
use App\Models\Poll;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class Polls extends Module
{
    public function key(): string { return 'polls'; }
    public function model(): string { return Poll::class; }
    public function permissions(): array { return ['create' => 'polls.manage', 'edit' => 'polls.manage', 'delete' => 'polls.manage']; }
    public function with(): array { return ['options']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'question'    => ['required', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:1000'],
            'edition_id'  => ['required', 'integer', 'exists:editions,id'],
            'match_id'    => ['nullable', 'integer', 'exists:cricket_matches,id'],
            'starts_at'   => ['nullable', 'date'],
            'ends_at'     => ['nullable', 'date', 'after:now'],
            'is_active'   => ['sometimes', 'boolean'],
            'options'     => [$model ? 'sometimes' : 'required', 'array', 'min:2', 'max:6'],
            'options.*'   => ['required', 'string', 'max:191', 'distinct'],
        ];
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        if ($model && isset($data['options']) && $model->votes()->exists()) {
            throw new ManageConflict('People have already voted — the choices can no longer change.', 'has_votes');
        }

        if (! $model) {
            $data['starts_at'] ??= now();
            $data['ends_at'] ??= now()->addDays(7); // column is NOT NULL
        }

        return $model ? $data : $data + ['is_active' => true, 'allow_anonymous' => false];
    }

    public function saved(Model $model, array $data, User $user, bool $created): void
    {
        if (isset($data['options'])) {
            $model->options()->delete();
            foreach (array_values($data['options']) as $i => $text) {
                $model->options()->create(['option_text' => $text, 'display_order' => $i]);
            }
        }
    }

    public function present(Model $model): array
    {
        $out = parent::present($model->loadCount('votes'));
        $out['votes_count'] = $model->votes_count;

        return $out;
    }
}

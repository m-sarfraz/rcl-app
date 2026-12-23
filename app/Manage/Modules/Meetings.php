<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\Meeting;
use App\Models\User;
use App\Support\RichText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class Meetings extends Module
{
    public function key(): string { return 'meetings'; }
    public function model(): string { return Meeting::class; }
    public function permissions(): array { return ['create' => 'meetings.manage', 'edit' => 'meetings.manage', 'delete' => 'meetings.manage']; }
    public function with(): array { return ['edition:id,name']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'title'        => ['required', 'string', 'max:191'],
            'meeting_at'   => ['required', 'date'],
            'host'         => ['nullable', 'string', 'max:191'],
            'venue'        => ['nullable', 'string', 'max:191'],
            'chaired_by'   => ['nullable', 'string', 'max:191'],
            'attendees'    => ['nullable', 'string', 'max:5000'],
            'edition_id'   => ['nullable', 'integer', 'exists:editions,id'],
            'status'       => ['required', Rule::in(['scheduled', 'held', 'cancelled'])],
            'agenda_html'  => ['nullable', 'string', 'max:'.RichText::MAX_LENGTH],
            'is_published' => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->string('q')->toString(), fn ($q, $s) => $q->where('title', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->orderByDesc('meeting_at');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        return $model ? $data : $data + ['created_by' => $user->id, 'is_published' => true];
    }
}

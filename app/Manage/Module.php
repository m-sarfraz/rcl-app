<?php

namespace App\Manage;

use App\Http\Resources\Concerns\HasMediaUrl;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * One manageable thing (fixtures, clubs, fines…). A module only describes
 * itself — rules, pictures, permissions, hooks; ManageService does the
 * saving, so the app and any admin page get identical behaviour, auditing,
 * stale-edit protection and picture handling.
 */
abstract class Module
{
    use HasMediaUrl;

    /** URL segment under /api/v1/manage. */
    abstract public function key(): string;

    /** @return class-string<Model> */
    abstract public function model(): string;

    /** @return array{create:string, edit:string, delete:string} permission names */
    abstract public function permissions(): array;

    /** Validation for create ($model null) and update. */
    abstract public function rules(?Model $model, User $user): array;

    /** @return array<string, array{0:string, 1:int}> picture field → [folder, longest side] */
    public function images(): array
    {
        return [];
    }

    /** Relations loaded for lists and replies. */
    public function with(): array
    {
        return [];
    }

    /** Permission(s) that may read the manage list: any of the module's. */
    public function viewPermission(): string
    {
        return implode('|', array_unique(array_values($this->permissions())));
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->latest('id');
    }

    /**
     * Club ids the record belongs to, for team-scoped roles (Captain). null
     * means the module isn't club-scoped at all.
     *
     * @return int[]|null
     */
    public function teamIds(?Model $model, array $data): ?array
    {
        return null;
    }

    /** Last chance to adjust validated data before it is written. */
    public function prepare(array $data, ?Model $model, User $user): array
    {
        return $data;
    }

    /** After the row is written, inside the same transaction. */
    public function saved(Model $model, array $data, User $user, bool $created): void
    {
    }

    /** Throw ManageConflict to refuse a delete (e.g. records still use it). */
    public function deleting(Model $model): void
    {
    }

    public function present(Model $model): array
    {
        $out = $model->attributesToArray();

        foreach (array_keys($this->images()) as $field) {
            $out[$field.'_url'] = $this->mediaUrl($model->getAttribute($field));
        }

        foreach ($this->with() as $relation) {
            $relation = explode(':', $relation)[0];
            if ($model->relationLoaded($relation)) {
                $out[$relation] = $model->getRelation($relation)?->toArray();
            }
        }

        return $out;
    }
}

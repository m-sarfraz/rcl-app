<?php

namespace App\Manage;

use App\Models\User;
use App\Support\ImageUpload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Creates, updates and deletes any Module's records.
 *
 * - Validation comes from the module; on update every rule becomes
 *   "sometimes", so the app may send only the fields it changed.
 * - Team-scoped roles may only touch records of their own club.
 * - If the client sends the `updated_at` it loaded and the row has changed
 *   since, the save is refused with 409 instead of silently overwriting.
 * - Pictures are re-encoded (ImageUpload) and old files removed after commit.
 * - Model events write the activity log (LogsActivity).
 */
class ManageService
{
    public function create(Module $module, array $input, User $user): Model
    {
        $data = $this->validate($module, null, $input, $user);
        $this->authorizeTeam($module, $module->permissions()['create'], null, $data, $user);

        $stored = $this->storeImages($module, $data);

        try {
            return DB::transaction(function () use ($module, $data, $user) {
                $data = $module->prepare($data, null, $user);
                $class = $module->model();
                /** @var Model $model */
                $model = new $class;
                $model->fill($this->fillable($model, $data))->save();
                $module->saved($model, $data, $user, true);

                return $model->fresh($module->with()) ?? $model;
            });
        } catch (\Throwable $e) {
            array_map([ImageUpload::class, 'delete'], $stored);
            throw $e;
        }
    }

    public function update(Module $module, Model $model, array $input, User $user): Model
    {
        $data = $this->validate($module, $model, $input, $user);
        $this->authorizeTeam($module, $module->permissions()['edit'], $model, $data, $user);

        $stored = $this->storeImages($module, $data);
        $replaced = [];

        try {
            $result = DB::transaction(function () use ($module, $model, $data, $input, $user, &$replaced) {
                $locked = $model->newQuery()->lockForUpdate()->findOrFail($model->getKey());
                $this->guardStale($module, $locked, $input['updated_at'] ?? null);

                $data = $module->prepare($data, $locked, $user);

                foreach (array_keys($module->images()) as $field) {
                    if (array_key_exists($field, $data) && $locked->getAttribute($field) !== $data[$field]) {
                        $replaced[] = $locked->getAttribute($field);
                    }
                }

                $locked->fill($this->fillable($locked, $data))->save();
                $module->saved($locked, $data, $user, false);

                return $locked->fresh($module->with()) ?? $locked;
            });
        } catch (\Throwable $e) {
            array_map([ImageUpload::class, 'delete'], $stored);
            throw $e;
        }

        array_map([ImageUpload::class, 'delete'], $replaced);

        return $result;
    }

    public function delete(Module $module, Model $model, User $user): void
    {
        $this->authorizeTeam($module, $module->permissions()['delete'], $model, [], $user);

        DB::transaction(function () use ($module, $model) {
            $locked = $model->newQuery()->lockForUpdate()->findOrFail($model->getKey());
            $module->deleting($locked);
            $locked->delete();
        });
    }

    /** Throws ManageConflict(stale) when the row changed after the client loaded it. */
    public function guardStale(Module $module, Model $model, mixed $clientVersion): void
    {
        if ($clientVersion === null || $clientVersion === '' || ! $model->usesTimestamps() || ! $model->updated_at) {
            return;
        }

        try {
            $client = Carbon::parse((string) $clientVersion)->getTimestamp();
        } catch (\Throwable) {
            return;
        }

        if ($client !== $model->updated_at->getTimestamp()) {
            throw new ManageConflict(__('api.stale'), 'stale', $module->present($model->loadMissing($module->with())));
        }
    }

    private function validate(Module $module, ?Model $model, array $input, User $user): array
    {
        $rules = $module->rules($model, $user);

        foreach (array_keys($module->images()) as $field) {
            $rules[$field] ??= ImageUpload::rules();
            $rules['remove_'.$field] = ['sometimes', 'boolean'];
        }

        if ($model) {
            foreach ($rules as $field => $rule) {
                $rule = is_array($rule) ? $rule : explode('|', $rule);
                $rules[$field] = array_values(array_merge(['sometimes'], array_diff($rule, ['sometimes'])));
            }
        }

        $data = Validator::make($input, $rules)->validate();

        foreach (array_keys($module->images()) as $field) {
            if (! empty($data['remove_'.$field])) {
                $data[$field] = null;
            }
            unset($data['remove_'.$field]);
        }

        return $data;
    }

    private function authorizeTeam(Module $module, string $permission, ?Model $model, array $data, User $user): void
    {
        $teams = $module->teamIds($model, $data);

        if ($teams === null) {
            return;
        }

        foreach ($teams ?: [null] as $teamId) {
            if ($user->canForTeam($permission, $teamId)) {
                return;
            }
        }

        throw new AuthorizationException(__('api.forbidden_team'));
    }

    /** @return string[] paths written, for clean-up if the save fails */
    private function storeImages(Module $module, array &$data): array
    {
        $stored = [];

        foreach ($module->images() as $field => [$dir, $side]) {
            if (($data[$field] ?? null) instanceof UploadedFile) {
                $data[$field] = $stored[] = ImageUpload::store($data[$field], $dir, $side, $field);
            }
        }

        return $stored;
    }

    private function fillable(Model $model, array $data): array
    {
        return array_intersect_key($data, array_flip($model->getFillable()));
    }
}

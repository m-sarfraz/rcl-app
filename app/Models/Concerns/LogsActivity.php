<?php

namespace App\Models\Concerns;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Model;

/**
 * Records create / update / delete of the model in the activity log, with a
 * before → after diff for updates. Works the same whether the change came
 * from the app, the web dashboard or a console command.
 */
trait LogsActivity
{
    public static function bootLogsActivity(): void
    {
        static::created(function (Model $model) {
            Audit::log('created', $model, static::activityLabel($model));
        });

        static::updated(function (Model $model) {
            $changes = [];
            foreach ($model->getChanges() as $field => $after) {
                if (in_array($field, ['updated_at', 'last_login_at', 'remember_token'], true)) {
                    continue;
                }
                $changes[$field] = ['from' => $model->getOriginal($field), 'to' => $after];
            }

            if ($changes) {
                Audit::log('updated', $model, static::activityLabel($model), $changes);
            }
        });

        static::deleted(function (Model $model) {
            Audit::log('deleted', $model, static::activityLabel($model));
        });
    }

    protected static function activityLabel(Model $model): string
    {
        $name = $model->getAttribute('name') ?? $model->getAttribute('title') ?? $model->getAttribute('match_number');

        return class_basename($model).' #'.$model->getKey().($name ? " · {$name}" : '');
    }
}

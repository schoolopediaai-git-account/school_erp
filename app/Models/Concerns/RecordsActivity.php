<?php

namespace App\Models\Concerns;

use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * A model that writes itself into the activity log (M01-21).
 *
 * Add the trait and every create, change and delete is recorded, with the
 * fields that moved and the screen it happened on. Nothing to remember at the
 * call site, which is the point: an audit trail that depends on somebody
 * remembering to call it has holes exactly where the interesting things happen.
 *
 * **The diff is taken while the model is still dirty.** `getDirty()` is empty
 * once `updated` fires, so the change is captured on `updating` and written on
 * `updated` - which also means a save that throws logs nothing, instead of
 * leaving a log row claiming a change that never landed.
 *
 * A model can name itself in the log by defining `activityLabel()`, and can
 * describe its own events by defining `activitySummary(string $event)`.
 */
trait RecordsActivity
{
    /** Captured on `updating`, written on `updated`. */
    public array $activityDiff = [];

    public static function bootRecordsActivity(): void
    {
        static::created(function (Model $model) {
            app(ActivityLogger::class)->created($model, $model->activitySummaryFor('created'));
        });

        static::updating(function (Model $model) {
            $model->activityDiff = app(ActivityLogger::class)->diff($model);
        });

        static::updated(function (Model $model) {
            if ($model->activityDiff === []) {
                return;
            }

            app(ActivityLogger::class)->updated(
                $model,
                $model->activityDiff,
                $model->activitySummaryFor('updated'),
            );

            $model->activityDiff = [];
        });

        static::deleted(function (Model $model) {
            // A model may say what it was as it goes (Guardian: a hard
            // delete leaves nothing else to read it from).
            $fields = method_exists($model, 'activityDeletedFields') ? $model->activityDeletedFields() : [];

            app(ActivityLogger::class)->deleted($model, $model->activitySummaryFor('deleted'), $fields);
        });

        // A soft-deleted record brought back. Its save moves only deleted_at,
        // which the diff ignores, so without this a restore left no trace.
        if (method_exists(static::class, 'restored')) {
            static::restored(function (Model $model) {
                app(ActivityLogger::class)->restored($model, $model->activitySummaryFor('restored'));
            });
        }
    }

    /** A model may write its own sentence; most do not need to. */
    public function activitySummaryFor(string $event): ?string
    {
        return method_exists($this, 'activitySummary')
            ? $this->activitySummary($event)
            : null;
    }
}

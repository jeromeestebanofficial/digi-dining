<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Adds optimistic-concurrency support to a model. The `version` column is
 * server-incremented on every meaningful update; clients echo it as
 * `expected_version` (or `If-Match`) on mutations and receive a 409 +
 * canonical entity from the controller layer on mismatch.
 *
 * Usage: model must have an `unsignedBigInteger version` column with a
 * default of 0. This trait does NOT cast `version`; callers should treat it
 * as an integer (the migration default makes it always present in attributes).
 */
trait HasVersion
{
    /**
     * Columns that should NOT cause a version bump when they are the only
     * dirty attribute. `version` itself and `updated_at` are always excluded.
     * Subclasses may override by defining a static `versionIgnoredColumns()`.
     *
     * @return array<int, string>
     */
    protected function versionIgnoredColumns(): array
    {
        return [];
    }

    public static function bootHasVersion(): void
    {
        static::saving(function (Model $model): void {
            // New rows: ensure a baseline version of 0 (server-side write).
            if (! $model->exists) {
                if ($model->version === null) {
                    $model->version = 0;
                }

                return;
            }

            // Existing rows: bump only when "real" attributes are dirty.
            $dirty = array_keys($model->getDirty());
            $ignored = array_merge(['version', 'updated_at'], method_exists($model, 'versionIgnoredColumns')
                ? $model->versionIgnoredColumns()
                : []);
            $meaningful = array_diff($dirty, $ignored);

            if (count($meaningful) > 0) {
                $model->version = (int) ($model->version ?? 0) + 1;
            }
        });
    }
}

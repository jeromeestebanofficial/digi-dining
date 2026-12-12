<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Sets `sync_seq` to a monotonically increasing microsecond integer on every
 * create or update, giving the offline pull cursor a reliable ordering signal
 * that is immune to client clock skew.
 *
 * The value is `(int)(microtime(true) * 1_000_000)` — microseconds since epoch.
 * It is NOT globally unique across rows, but it is always increasing within
 * a given server process, which is all the hybrid cursor needs.
 *
 * Usage: add `use HasSyncSeq;` to any model that has a `sync_seq BIGINT` column.
 */
trait HasSyncSeq
{
    public static function bootHasSyncSeq(): void
    {
        $handler = function (Model $model): void {
            // Guard: skip if the column hasn't been added yet (running migrations).
            if (! Schema::hasColumn($model->getTable(), 'sync_seq')) {
                return;
            }
            $model->sync_seq = (int) (microtime(true) * 1_000_000);
        };

        static::creating($handler);
        static::updating($handler);
    }
}

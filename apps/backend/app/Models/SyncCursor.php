<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-(tenant, branch, device, entity) cursor used by /v1/sync/pull. Stored
 * server-side so devices can recover their delta position after cache wipe.
 */
class SyncCursor extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'sync_cursors';

    protected $fillable = [
        'id',
        'tenant_id',
        'branch_id',
        'device_id',
        'entity',
        'last_pulled_at',
        'last_version',
    ];

    protected function casts(): array
    {
        return [
            'last_pulled_at' => 'datetime',
            'last_version' => 'int',
        ];
    }
}

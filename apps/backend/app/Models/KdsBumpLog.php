<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasSyncSeq;
use App\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class KdsBumpLog extends Model
{
    use BelongsToTenant, HasSyncSeq, HasVersion;

    // We keep timestamps disabled because rows are immutable bumps.
    // The migration adds an `updated_at` column for sync cursor uniformity, but
    // we manage it manually in the saving lifecycle if ever a row mutates.
    public $timestamps = false;

    protected $table = 'kds_bump_log';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'order_id',
        'bumped_by',
        'bumped_at',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'bumped_at' => 'datetime',
            'updated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (KdsBumpLog $row): void {
            if ($row->id === null) {
                $row->id = (string) Str::uuid();
            }
            if ($row->bumped_at === null) {
                $row->bumped_at = now();
            }
            // Stamp updated_at to match created lifetime so /v1/sync/pull cursor sees it.
            if ($row->updated_at === null) {
                $row->updated_at = now();
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}

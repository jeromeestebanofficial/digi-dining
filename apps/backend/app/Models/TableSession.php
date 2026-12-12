<?php

namespace App\Models;

use App\Models\Concerns\HasSyncSeq;
use App\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TableSession extends Model
{
    use HasSyncSeq, HasUuids, HasVersion;

    protected $table = 'table_sessions';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'table_id',
        'qr_code_id',
        'menu_version_id',
        'token',
        'status',
        'opened_at',
        'closed_at',
        'expires_at',
        'seat_timer_started_at',
        'seat_timer_deadline_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'status' => 'string',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'expires_at' => 'datetime',
            'seat_timer_started_at' => 'datetime',
            'seat_timer_deadline_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id');
    }

    public function qrCode(): BelongsTo
    {
        return $this->belongsTo(QrCode::class, 'qr_code_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'session_id');
    }
}

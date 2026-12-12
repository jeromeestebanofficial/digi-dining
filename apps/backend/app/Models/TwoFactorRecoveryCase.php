<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TwoFactorRecoveryCase extends Model
{
    use HasUuids;

    protected $fillable = [
        'recoverable_type',
        'recoverable_id',
        'opened_by_admin_id',
        'decided_by_admin_id',
        'status',
        'reason',
        'verification_notes',
        'cooldown_ends_at',
        'decided_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'cooldown_ends_at' => 'datetime',
            'decided_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function openedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'opened_by_admin_id');
    }

    public function decidedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'decided_by_admin_id');
    }
}

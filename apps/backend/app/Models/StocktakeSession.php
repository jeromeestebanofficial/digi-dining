<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class StocktakeSession extends Model
{
    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const MODE_BLIND = 'blind';

    public const MODE_GUIDED = 'guided';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'user_id',
        'status',
        'mode',
        'location_key',
        'title',
        'group_id',
        'submitted_at',
        'approved_by',
        'approved_at',
        'financial_impact_total',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at'          => 'datetime',
            'approved_at'           => 'datetime',
            'financial_impact_total' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->id = $m->id ?: (string) Str::uuid();
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StocktakeLine::class, 'stocktake_session_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}

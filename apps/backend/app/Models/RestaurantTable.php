<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class RestaurantTable extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'tables';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'capacity',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'capacity'  => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class, 'table_id');
    }

    public function activeQrCode(): HasOne
    {
        return $this->hasOne(QrCode::class, 'table_id')
            ->where('is_active', 1)
            ->latest('created_at');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class, 'table_id');
    }

    public function activeSessions(): HasMany
    {
        return $this->hasMany(TableSession::class, 'table_id')
            ->where('status', 'active');
    }
}

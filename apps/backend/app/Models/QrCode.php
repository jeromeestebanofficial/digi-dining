<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QrCode extends Model
{
    use HasUuids;

    protected $table = 'qr_codes';

    // Only created_at exists — no updated_at column in the schema.
    const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'table_id',
        'token',
        'is_active',
        'generated_by',
        'expires_at',
        'invalidated_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active'      => 'boolean',
            'expires_at'     => 'datetime',
            'invalidated_at' => 'datetime',
            'created_at'     => 'datetime',
        ];
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class, 'qr_code_id');
    }
}

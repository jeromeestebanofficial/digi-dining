<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class InventoryLot extends Model
{
    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'inventory_item_id',
        'batch_number',
        'quantity',
        'received_at',
        'prep_date',
        'best_before_date',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'quantity'         => 'decimal:3',
            'received_at'      => 'date',
            'prep_date'        => 'date',
            'best_before_date' => 'date',
            'is_active'        => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id = $m->id ?: (string) Str::uuid());
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    /**
     * Check if this lot is expired.
     */
    public function getIsExpiredAttribute(): bool
    {
        if (!$this->best_before_date) {
            return false;
        }
        return $this->best_before_date->isPast();
    }
}

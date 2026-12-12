<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class StocktakeLine extends Model
{
    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'stocktake_session_id',
        'inventory_item_id',
        'inventory_lot_id',
        'counted',
        'system_qty_snapshot',
        'unit_cost_snapshot',
        'value_variance',
        'high_variance',
        'batch_label',
    ];

    protected function casts(): array
    {
        return [
            'counted'             => 'decimal:3',
            'system_qty_snapshot' => 'decimal:3',
            'unit_cost_snapshot'  => 'decimal:4',
            'value_variance'      => 'decimal:2',
            'high_variance'       => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->id = $m->id ?: (string) Str::uuid();
        });
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(StocktakeSession::class, 'stocktake_session_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class, 'inventory_lot_id');
    }
}

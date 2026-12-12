<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class StockAlert extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'id';
    public    $keyType    = 'string';
    public    $incrementing = false;
    public    $timestamps   = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'inventory_item_id',
        'type',
        'notified_at',
        'resolved_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
            'resolved_at' => 'datetime',
            'created_at'  => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function ($m) {
            $m->id = $m->id ?: (string) Str::uuid();
            $m->created_at = $m->created_at ?: now();
        });
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}

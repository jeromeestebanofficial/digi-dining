<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class OrderItemModifier extends Model
{
    use BelongsToTenant;
    public $timestamps = false;

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'tenant_id',
        'order_item_id',
        'modifier_id',
        'name',
        'price_adjustment',
    ];

    protected function casts(): array
    {
        return [
            'price_adjustment' => 'decimal:2',
            'created_at'       => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (OrderItemModifier $row): void {
            if ($row->id === null) {
                $row->id = (string) Str::uuid();
            }
            if ($row->created_at === null) {
                $row->created_at = now();
            }
        });
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}

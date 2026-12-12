<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class OrderDiscount extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'order_id', 'discount_code_id',
        'type', 'value', 'amount_deducted', 'applied_by', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'value'           => 'decimal:2',
            'amount_deducted' => 'decimal:2',
            'created_at'      => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->id = $m->id ?: (string) Str::uuid();
            $m->created_at = $m->created_at ?: now();
        });
    }

    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function discountCode(): BelongsTo { return $this->belongsTo(DiscountCode::class); }
}

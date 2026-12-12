<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class OrderTax extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'order_id', 'tax_rate_id',
        'name', 'rate', 'amount', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'rate'       => 'decimal:4',
            'amount'     => 'decimal:2',
            'created_at' => 'datetime',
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
    public function taxRate(): BelongsTo { return $this->belongsTo(TaxRate::class); }
}

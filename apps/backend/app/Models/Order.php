<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasSyncSeq;
use App\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Order extends Model
{
    use BelongsToTenant, HasSyncSeq, HasVersion, SoftDeletes;

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'table_id',
        'session_id',
        'created_by',
        'order_number',
        'type',
        'status',
        'source',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'total_amount',
        'branch_currency',
        'exchange_rate_to_base',
        'base_currency',
        'amount_base',
        'fx_rate_stale',
        'note',
        'idempotency_key',
        'recalculated_at',
        'kitchen_accepted_at',
        'awaiting_counter_payment',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'exchange_rate_to_base' => 'float',
            'amount_base' => 'float',
            'fx_rate_stale' => 'boolean',
            'recalculated_at' => 'datetime',
            'kitchen_accepted_at' => 'datetime',
            'awaiting_counter_payment' => 'boolean',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if ($order->id === null) {
                $order->id = (string) Str::uuid();
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'session_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id');
    }

    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class, 'order_id')->latestOfMany();
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class, 'order_id')->orderBy('created_at');
    }

    public function discount(): HasOne
    {
        return $this->hasOne(OrderDiscount::class, 'order_id');
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(OrderTax::class, 'order_id');
    }

    public function feedback(): HasOne
    {
        return $this->hasOne(OrderFeedback::class, 'order_id');
    }
}

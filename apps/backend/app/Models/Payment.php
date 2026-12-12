<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasSyncSeq;
use App\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    use BelongsToTenant, HasSyncSeq, HasUuids, HasVersion;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'order_id',
        'customer_profile_id',
        'method',
        'status',
        'amount',
        'currency',
        'stripe_payment_intent_id',
        'stripe_charge_id',
        'idempotency_key',
        'receipt_sent',
        'receipt_email',
        'paid_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'receipt_sent' => 'boolean',
            'paid_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(PaymentReceipt::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}

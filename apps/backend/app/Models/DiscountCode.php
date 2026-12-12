<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class DiscountCode extends Model
{
    use SoftDeletes, BelongsToTenant;

    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id', 'branch_id', 'code', 'type', 'value',
        'min_order_amount', 'max_uses', 'uses_count', 'version',
        'is_active', 'valid_from', 'valid_until',
    ];

    protected function casts(): array
    {
        return [
            'value'            => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'is_active'        => 'boolean',
            'valid_from'       => 'datetime',
            'valid_until'      => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->id = $m->id ?: (string) Str::uuid());
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }

    public function isUsable(?string $branchId = null, float $subtotal = 0): bool
    {
        if (! $this->is_active) return false;
        if ($this->valid_from && now()->lt($this->valid_from)) return false;
        if ($this->valid_until && now()->gt($this->valid_until)) return false;
        if ($this->max_uses !== null && $this->uses_count >= $this->max_uses) return false;
        if ($this->min_order_amount && $subtotal < (float) $this->min_order_amount) return false;
        if ($this->branch_id && $branchId && $this->branch_id !== $branchId) return false;
        return true;
    }

    public function calculateDeduction(float $subtotal): float
    {
        if ($this->type === 'percentage') {
            return round($subtotal * (float) $this->value / 100, 2);
        }
        return min((float) $this->value, $subtotal);
    }
}

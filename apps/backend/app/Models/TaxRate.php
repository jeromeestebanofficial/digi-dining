<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TaxRate extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id', 'branch_id', 'name', 'rate',
        'type', 'category', 'application', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'rate'       => 'decimal:4',
            'is_active'  => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** Whether this rate fires for the given order type. */
    public function appliesTo(string $orderType): bool
    {
        $app = $this->application ?? 'all';
        if ($app === 'all') return true;
        if ($app === 'dine_in'  && $orderType === 'dine_in')  return true;
        if ($app === 'takeaway' && in_array($orderType, ['takeout', 'takeaway'], true)) return true;
        if ($app === 'delivery' && $orderType === 'delivery') return true;
        return false;
    }

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->id = $m->id ?: (string) Str::uuid());
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class UnitConversion extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'catalog_item_id',
        'from_unit',
        'to_unit',
        'factor',
        'is_global',
    ];

    protected function casts(): array
    {
        return [
            'factor' => 'decimal:6',
            'is_global' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id = $m->id ?: (string) Str::uuid());
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }

    /**
     * Convert a value from this conversion's from_unit to to_unit.
     */
    public function convert(float $value): float
    {
        return round($value * (float) $this->factor, 6);
    }
}

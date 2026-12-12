<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class CatalogItem extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'inventory_catalog';
    protected $primaryKey = 'id';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'name',
        'sku',
        'image_path',
        'item_type',
        'category',
        'description',
        'storage_location',
        'purchase_unit',
        'usage_unit',
        'cost_per_purchase_unit',
        'is_global',
    ];

    protected function casts(): array
    {
        return [
            'cost_per_purchase_unit' => 'decimal:4',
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

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class, 'catalog_item_id');
    }

    public function recipe(): HasOne
    {
        return $this->hasOne(Recipe::class, 'catalog_item_id');
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeLine::class, 'catalog_item_id');
    }

    public function unitConversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'catalog_item_id');
    }
}

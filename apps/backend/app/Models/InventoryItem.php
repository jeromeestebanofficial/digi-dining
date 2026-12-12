<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class InventoryItem extends Model
{
    use BelongsToTenant;

    protected $primaryKey = 'id';
    public    $keyType    = 'string';
    public    $incrementing = false;

    /**
     * Include resolved label in API JSON (par reorder, inventory lists, etc.).
     *
     * @var list<string>
     */
    protected $appends = ['display_name'];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'menu_item_id',
        'catalog_item_id',
        'quantity',
        'unit',
        'low_stock_threshold',
        'reorder_point',
        'last_restocked_at',
        'best_before_date',
        'prep_date',
        'batch_number',
        'yield_percentage',
        'portion_size',
        'portion_unit',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'quantity'             => 'decimal:3',
            'low_stock_threshold'  => 'decimal:3',
            'reorder_point'        => 'decimal:3',
            'yield_percentage'     => 'decimal:2',
            'portion_size'         => 'decimal:3',
            'last_restocked_at'    => 'datetime',
            'best_before_date'     => 'date',
            'prep_date'            => 'date',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id = $m->id ?: (string) Str::uuid());
    }

    /**
     * Usable portions remaining based on yield and portion size.
     */
    public function getPortionsAvailableAttribute(): ?float
    {
        if (!$this->portion_size || $this->portion_size <= 0) {
            return null;
        }
        $yieldFraction = ($this->yield_percentage ?? 100) / 100;
        return floor(($this->quantity * $yieldFraction) / $this->portion_size);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(InventoryLot::class, 'inventory_item_id')->orderBy('best_before_date');
    }

    /**
     * Resolved display name: catalog item name, menu item name, or fallback.
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->catalogItem?->name
            ?? $this->menuItem?->name
            ?? 'Unknown Item';
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'inventory_item_id')->orderByDesc('created_at');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(StockAlert::class, 'inventory_item_id')->orderByDesc('created_at');
    }
}

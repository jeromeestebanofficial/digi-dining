<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasSyncSeq;
use App\Models\Concerns\HasVersion;
use App\Support\MenuImageUrl;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MenuItem extends Model
{
    use BelongsToTenant, HasFactory, HasSyncSeq, HasVersion, SoftDeletes;

    protected $primaryKey = 'id';

    public $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'category_id',
        'name',
        'description',
        'base_price',
        'image_path',
        'sku',
        'is_active',
        'is_out_of_stock',
        'available_from',
        'available_until',
        'available_days',
        'sort_order',
        'tax_rate_id',
        'tax_group_id',
        'prep_station',
    ];

    protected function casts(): array
    {
        return [
            'base_price' => 'decimal:2',
            'is_active' => 'boolean',
            'is_out_of_stock' => 'boolean',
            'available_days' => 'array',
            'sort_order' => 'integer',
        ];
    }

    protected function imagePath(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => MenuImageUrl::resolve($value),
        );
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id = (string) Str::uuid());

        $bumpMenuVersion = function ($m) {
            Branch::where('id', $m->branch_id)->increment('menu_version');
        };
        static::created($bumpMenuVersion);
        static::updated($bumpMenuVersion);
        static::deleted($bumpMenuVersion);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'category_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(MenuItemVariant::class, 'menu_item_id')->orderBy('sort_order');
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(
            ModifierGroup::class,
            'menu_item_modifier_groups',
            'menu_item_id',
            'modifier_group_id'
        )->withPivot('sort_order')->orderByPivot('sort_order');
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    public function taxGroup(): BelongsTo
    {
        return $this->belongsTo(TaxGroup::class, 'tax_group_id');
    }

    /**
     * BOM recipes for this menu item (base + per-variant when set).
     */
    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class, 'menu_item_id');
    }

    public function inventoryItem(): HasOne
    {
        return $this->hasOne(InventoryItem::class, 'menu_item_id');
    }
}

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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MenuCategory extends Model
{
    use BelongsToTenant, HasFactory, HasSyncSeq, HasVersion, SoftDeletes;

    protected $primaryKey = 'id';

    public $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'description',
        'image_path',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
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

    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class, 'category_id')->orderBy('sort_order');
    }
}

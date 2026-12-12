<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ModifierGroup extends Model
{
    use SoftDeletes, BelongsToTenant;

    protected $primaryKey = 'id';
    public    $keyType    = 'string';
    public    $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'is_required',
        'min_selections',
        'max_selections',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_required'    => 'boolean',
            'min_selections' => 'integer',
            'max_selections' => 'integer',
            'sort_order'     => 'integer',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id = (string) Str::uuid());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(Modifier::class, 'modifier_group_id')->orderBy('sort_order');
    }
}

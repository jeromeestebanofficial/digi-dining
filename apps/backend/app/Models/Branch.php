<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\StorefrontSlugService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use HasUuids, SoftDeletes, BelongsToTenant;

    protected static function booted(): void
    {
        static::creating(function (Branch $branch): void {
            if (filled($branch->storefront_slug)) {
                $branch->storefront_slug = strtolower(trim((string) $branch->storefront_slug));

                return;
            }

            if ($branch->name !== null && $branch->name !== '') {
                $base = StorefrontSlugService::proposeFromName((string) $branch->name);
                $branch->storefront_slug = StorefrontSlugService::allocate($base, null);
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'name',
        'storefront_slug',
        'address',
        'city',
        'country',
        'latitude',
        'longitude',
        'location_notes',
        'timezone',
        'currency',
        'exchange_rate_strategy',
        'currency_locked_at',
        'phone',
        'email',
        'is_active',
        'operating_hours',
    ];

    protected function casts(): array
    {
        return [
            'is_active'            => 'boolean',
            'operating_hours'      => 'array',
            'currency_locked_at'   => 'datetime',
            'latitude'             => 'float',
            'longitude'            => 'float',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}

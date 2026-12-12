<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Plan extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'price_monthly',
        'price_yearly',
        'stripe_price_id_monthly',
        'stripe_price_id_yearly',
        'currency',
        'trial_days',
        'features',
        'max_branches',
        'max_users',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'features'       => 'array',
            'is_active'      => 'boolean',
            'price_monthly'  => 'decimal:2',
            'price_yearly'   => 'decimal:2',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}

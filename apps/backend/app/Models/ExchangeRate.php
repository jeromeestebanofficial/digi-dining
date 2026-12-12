<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    protected $fillable = [
        'base_currency',
        'target_currency',
        'rate',
        'rate_date',
        'source',
        'is_stale',
    ];

    protected $casts = [
        'rate'      => 'float',
        'rate_date' => 'date',
        'is_stale'  => 'boolean',
    ];
}

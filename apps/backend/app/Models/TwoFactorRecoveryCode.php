<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TwoFactorRecoveryCode extends Model
{
    use HasUuids;

    protected $fillable = [
        'recoverable_type',
        'recoverable_id',
        'code_hash',
        'used_at',
    ];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TwoFactorRecoveryToken extends Model
{
    use HasUuids;

    protected $fillable = [
        'recoverable_type',
        'recoverable_id',
        'purpose',
        'token_hash',
        'expires_at',
        'used_at',
        'requested_ip',
        'requested_user_agent',
        'verified_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }
}

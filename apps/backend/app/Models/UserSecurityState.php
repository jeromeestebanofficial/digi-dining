<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSecurityState extends Model
{
    protected $table = 'user_security_state';

    protected $fillable = [
        'user_id',
        'failed_login_attempts',
        'locked_until',
        'last_failed_at',
        'active_token_id',
        'session_timeout_enabled',
        'session_timeout_minutes',
        'pin_hash',
        'pin_must_change',
        'pin_failed_attempts',
        'pin_locked_until',
        'totp_secret',
        'totp_enabled',
        'totp_enabled_at',
    ];

    protected $hidden = ['pin_hash', 'totp_secret'];

    protected function casts(): array
    {
        return [
            'locked_until'            => 'datetime',
            'last_failed_at'          => 'datetime',
            'active_token_id'         => 'integer',
            'session_timeout_enabled' => 'boolean',
            'session_timeout_minutes' => 'integer',
            'pin_must_change'         => 'boolean',
            'pin_failed_attempts'     => 'integer',
            'pin_locked_until'        => 'datetime',
            'totp_enabled'            => 'boolean',
            'totp_enabled_at'         => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_until && $this->locked_until->isFuture();
    }

    public function isPinLocked(): bool
    {
        return $this->pin_locked_until && $this->pin_locked_until->isFuture();
    }
}

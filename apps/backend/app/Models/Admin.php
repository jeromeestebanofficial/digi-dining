<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Admin extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuids, Notifiable, SoftDeletes;

    protected $table = 'admins';

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_active',
        'last_login_at',
        'failed_login_attempts',
        'locked_until',
        'totp_secret',
        'totp_enabled',
        'totp_enabled_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'totp_secret',
    ];

    protected function casts(): array
    {
        return [
            'password'               => 'hashed',
            'is_active'              => 'boolean',
            'last_login_at'          => 'datetime',
            'locked_until'           => 'datetime',
            'totp_enabled'           => 'boolean',
            'totp_enabled_at'        => 'datetime',
            'failed_login_attempts'  => 'integer',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(AdminRole::class, 'admin_role_assignments', 'admin_id', 'admin_role_id');
    }

    public function hasPermission(string $key): bool
    {
        foreach ($this->roles as $role) {
            if ($role->permissions()->where('key', $key)->exists()) {
                return true;
            }
        }
        return false;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}

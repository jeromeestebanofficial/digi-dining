<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes, HasApiTokens;

    protected $fillable = [
        'name',
        'job_title',
        'bio',
        'location',
        'email',
        'password',
        'google_id',
        'phone',
        'tenant_id',
        'branch_id',
        'role_id',
        'email_verified_at',
        'must_change_password',
        'is_active',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at'    => 'datetime',
            'last_login_at'        => 'datetime',
            'password'             => 'hashed',
            'is_active'            => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function securityState(): HasOne
    {
        return $this->hasOne(UserSecurityState::class);
    }

    public function emailVerificationTokens(): HasMany
    {
        return $this->hasMany(EmailVerificationToken::class);
    }

    public function isEmailVerified(): bool
    {
        return $this->email_verified_at !== null;
    }

    // ── Permission system ──────────────────────────────────────────────

    /**
     * Resolve the effective permission set for this user.
     *
     * 1. Start with role_permissions for the user's role + tenant.
     * 2. Apply user_permissions overrides (granted=1 adds, granted=0 removes).
     * 3. Cache the result in Redis for 30 min.
     *
     * Returns an array of permission name strings, e.g. ['orders.create', 'kds.view'].
     *
     * @return string[]
     */
    public function resolvedPermissions(): array
    {
        if (!$this->role_id || !$this->tenant_id) {
            return [];
        }

        return Cache::remember("user_permissions:{$this->id}", 1800, function () {
            // Base permissions from role.
            $rolePerms = DB::table('role_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_permissions.role_id', $this->role_id)
                ->where('role_permissions.tenant_id', $this->tenant_id)
                ->pluck('permissions.name')
                ->toArray();

            $permSet = array_flip($rolePerms);

            // User-level overrides.
            $overrides = DB::table('user_permissions')
                ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
                ->where('user_permissions.user_id', $this->id)
                ->where('user_permissions.tenant_id', $this->tenant_id)
                ->select('permissions.name', 'user_permissions.granted')
                ->get();

            foreach ($overrides as $override) {
                if ((int) $override->granted === 1) {
                    $permSet[$override->name] = true;
                } else {
                    unset($permSet[$override->name]);
                }
            }

            return array_keys($permSet);
        });
    }

    /**
     * Check if the user has a specific permission.
     */
    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->resolvedPermissions(), true);
    }

    /**
     * Check if the user has any of the given permissions.
     */
    public function hasAnyPermission(array $permissions): bool
    {
        $resolved = $this->resolvedPermissions();
        foreach ($permissions as $perm) {
            if (in_array($perm, $resolved, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Forget the cached permission set (call when role or permissions change).
     */
    public function clearPermissionCache(): void
    {
        Cache::forget("user_permissions:{$this->id}");
    }
}

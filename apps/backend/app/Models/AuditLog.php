<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'actor_type',
        'actor_id',
        'action',
        'resource_type',
        'resource_id',
        'before',
        'after',
        'payload_size',
        'ip_address',
        'user_agent',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'before'     => 'array',
            'after'      => 'array',
            'metadata'   => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Record an audit log entry.
     */
    public static function record(
        string $action,
        string $resourceType,
        ?string $resourceId = null,
        ?array $before = null,
        ?array $after = null,
        ?array $metadata = null,
    ): self {
        $actor = auth()->user();

        // Admin tokens resolve through auth:admin guard — pick them up even when the
        // default guard has no user.
        if (! $actor) {
            $actor = auth('admin')->user();
        }

        $isAdmin   = $actor instanceof Admin;
        $actorType = $actor ? ($isAdmin ? 'admin' : 'user') : 'system';
        // Super Admin actions are platform-wide — tenant_id is null unless the caller
        // overrides via metadata context in a future enhancement.
        $tenantId  = $isAdmin ? null : ($actor?->tenant_id ?? null);

        $beforeJson = $before ? json_encode($before) : null;
        $afterJson = $after ? json_encode($after) : null;
        $payloadSize = ($beforeJson ? strlen($beforeJson) : 0) + ($afterJson ? strlen($afterJson) : 0);

        return self::create([
            'tenant_id'     => $tenantId,
            'actor_type'    => $actorType,
            'actor_id'      => $actor?->id,
            'action'        => $action,
            'resource_type' => $resourceType,
            'resource_id'   => $resourceId,
            'before'        => $before,
            'after'         => $after,
            'payload_size'  => $payloadSize ?: null,
            'ip_address'    => request()->ip(),
            'user_agent'    => request()->userAgent(),
            'metadata'      => $metadata,
            'created_at'    => now(),
        ]);
    }
}

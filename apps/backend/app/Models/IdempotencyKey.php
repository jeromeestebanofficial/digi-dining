<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Server-side idempotency cache row. Inserted by IdempotencyMiddleware after a
 * mutating request completes, then replayed on retries with the same
 * `Idempotency-Key` (scoped per tenant + route).
 */
class IdempotencyKey extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'idempotency_keys';

    protected $fillable = [
        'id',
        'key',
        'tenant_id',
        'branch_id',
        'user_id',
        'route',
        'request_hash',
        'response_status',
        'response_body',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
            'response_status' => 'int',
            'expires_at' => 'datetime',
        ];
    }
}

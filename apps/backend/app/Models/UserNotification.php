<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * In-app notification row (table: notifications).
 * Not Laravel's database notification morph — dedicated PRD schema.
 */
class UserNotification extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'notifications';

    protected $fillable = [
        'id',
        'tenant_id',
        'user_id',
        'type',
        'title',
        'body',
        'data',
        'read_at',
        'pinned_at',
        'created_at',
    ];

    public $timestamps = false;

    protected $casts = [
        'data'       => 'array',
        'read_at'    => 'datetime',
        'pinned_at'  => 'datetime',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}

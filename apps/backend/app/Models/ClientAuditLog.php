<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClientAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'device_id',
        'user_id',
        'client_at',
        'action',
        'entity',
        'entity_uuid',
        'detail',
        'received_at',
    ];

    protected $casts = [
        'detail' => 'array',
        'client_at' => 'integer',
        'received_at' => 'datetime',
    ];
}

<?php

namespace App\Models;

use App\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PinResetRequest extends Model
{
    use HasVersion;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'pin_reset_requests';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'tenant_id',
        'branch_id',
        'requestor_user_id',
        'status',
        'reviewer_user_id',
        'resolved_at',
        'created_at',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function requestor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requestor_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}

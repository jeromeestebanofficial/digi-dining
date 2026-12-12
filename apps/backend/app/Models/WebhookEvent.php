<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    use HasUuids;

    protected $table = 'webhook_events';

    public const STATUS_RECEIVED  = 'received';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_SKIPPED   = 'skipped';

    protected $fillable = [
        'stripe_event_id',
        'type',
        'payload',
        'status',
        'attempts',
        'last_error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload'      => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function markProcessed(): void
    {
        $this->update([
            'status'       => self::STATUS_PROCESSED,
            'processed_at' => now(),
            'attempts'     => $this->attempts + 1,
        ]);
    }

    public function markSkipped(): void
    {
        $this->update([
            'status'   => self::STATUS_SKIPPED,
            'attempts' => $this->attempts + 1,
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'     => self::STATUS_FAILED,
            'last_error' => $error,
            'attempts'   => $this->attempts + 1,
        ]);
    }
}

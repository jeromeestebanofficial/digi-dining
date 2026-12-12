<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

/**
 * Removes expired idempotency cache rows. Scheduled daily.
 */
class PruneIdempotencyKeysCommand extends Command
{
    protected $signature = 'idempotency:prune';

    protected $description = 'Delete expired idempotency_keys rows (past expires_at)';

    public function handle(): int
    {
        $cutoff = now();
        $deleted = IdempotencyKey::query()->where('expires_at', '<', $cutoff)->delete();
        $this->info("Pruned {$deleted} expired idempotency keys.");

        return self::SUCCESS;
    }
}

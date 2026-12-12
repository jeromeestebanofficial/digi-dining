<?php

namespace App\Console\Commands;

use App\Services\InventoryService;
use Illuminate\Console\Command;

class SnapshotInventoryCommand extends Command
{
    protected $signature = 'inventory:snapshot {--date= : Snapshot date (defaults to today)}';
    protected $description = 'Take a daily snapshot of all inventory levels for fast historical lookups';

    public function handle(InventoryService $service): int
    {
        $date = $this->option('date') ?? now()->toDateString();

        $this->info("Taking inventory snapshot for {$date}...");

        $count = $service->takeSnapshot($date);

        $this->info("Snapshot complete: {$count} items recorded.");

        return self::SUCCESS;
    }
}

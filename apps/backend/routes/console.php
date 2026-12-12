<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('inventory:snapshot')->dailyAt('23:55');
// Runs at 03:00 server time (UTC); aggregates yesterday's completed orders/payments into daily_summaries.
Schedule::command('summaries:generate')->dailyAt('03:00');
// Fetch and cache latest exchange rates every hour. Offline-safe: fails gracefully with stale fallback.
Schedule::command('fx:fetch')->hourly();
// Prune expired offline-sync idempotency cache rows (48h TTL).
Schedule::command('idempotency:prune')->dailyAt('02:30');

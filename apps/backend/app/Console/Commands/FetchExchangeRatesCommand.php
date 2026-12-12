<?php

namespace App\Console\Commands;

use App\Services\ExchangeRateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FetchExchangeRatesCommand extends Command
{
    protected $signature = 'fx:fetch {--tenant= : Specific tenant ID to process}';
    protected $description = 'Fetch and cache latest exchange rates for all active tenants';

    public function handle(ExchangeRateService $fxService): int
    {
        $tenantId = $this->option('tenant');

        $query = DB::table('tenants')
            ->where('is_active', true)
            ->select('id', 'currency', 'base_currency');

        if ($tenantId) {
            $query->where('id', $tenantId);
        }

        $tenants = $query->get();

        if ($tenants->isEmpty()) {
            $this->info('No active tenants found.');
            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            $baseCurrency = strtoupper((string) ($tenant->base_currency ?? $tenant->currency ?? 'SGD'));

            // Collect all unique branch currencies for this tenant
            $branchCurrencies = DB::table('branches')
                ->where('tenant_id', $tenant->id)
                ->whereNull('deleted_at')
                ->pluck('currency')
                ->map(fn ($c) => strtoupper((string) $c))
                ->unique()
                ->values()
                ->all();

            if (empty($branchCurrencies)) {
                continue;
            }

            $this->line("Tenant {$tenant->id} | base={$baseCurrency} | targets=" . implode(',', $branchCurrencies));

            $results = $fxService->fetchAndCacheRates($baseCurrency, $branchCurrencies);

            foreach ($results as $currency => $result) {
                if ($result === null) {
                    $this->warn("  {$baseCurrency}/{$currency}: no rate available");
                } elseif ($result['stale']) {
                    $this->warn("  {$baseCurrency}/{$currency}: {$result['rate']} (STALE fallback)");
                } else {
                    $this->line("  {$baseCurrency}/{$currency}: {$result['rate']}");
                }
            }
        }

        $this->info('Exchange rate fetch complete.');
        return self::SUCCESS;
    }
}

<?php

namespace App\Services;

use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExchangeRateService
{
    private const API_URL   = 'https://fxapi.app/api';
    private const TIMEOUT_S = 10;

    // ── Public API ─────────────────────────────────────────────────────────

    /**
     * Return the best available cached rate for a pair on the given date
     * (or today if omitted). Falls back to the most-recent stored rate.
     *
     * Returns ['rate' => float, 'is_stale' => bool, 'rate_date' => string].
     * Returns null only if no rate has ever been stored for this pair.
     */
    public function getRate(string $from, string $to, ?string $date = null): ?array
    {
        $from = strtoupper($from);
        $to   = strtoupper($to);

        if ($from === $to) {
            return ['rate' => 1.0, 'is_stale' => false, 'rate_date' => $date ?? now()->toDateString()];
        }

        $date ??= now()->toDateString();

        // Exact day match first
        $row = ExchangeRate::query()
            ->where('base_currency', $from)
            ->where('target_currency', $to)
            ->where('rate_date', $date)
            ->first();

        if ($row) {
            return ['rate' => (float) $row->rate, 'is_stale' => $row->is_stale, 'rate_date' => $date];
        }

        // Fallback: most-recent stored rate (stale)
        $fallback = ExchangeRate::query()
            ->where('base_currency', $from)
            ->where('target_currency', $to)
            ->orderByDesc('rate_date')
            ->first();

        if ($fallback) {
            return [
                'rate'      => (float) $fallback->rate,
                'is_stale'  => true,
                'rate_date' => $fallback->rate_date->toDateString(),
            ];
        }

        return null;
    }

    /**
     * Return the rate appropriate for the given exchange_rate_strategy.
     *
     * per_transaction → always today's rate (real-time / cached)
     * daily_snapshot  → today's pre-stored snapshot (may be slightly older)
     */
    public function getRateForStrategy(
        string $from,
        string $to,
        string $strategy = 'per_transaction',
    ): ?array {
        return $this->getRate($from, $to, now()->toDateString());
    }

    /**
     * Fetch latest rates from external API for all currency pairs used by this
     * tenant's branches and cache them. Called by the cron job.
     *
     * @param  string  $baseCurrency  Tenant base currency
     * @param  array<int, string>  $targetCurrencies  Branch currencies
     */
    public function fetchAndCacheRates(string $baseCurrency, array $targetCurrencies): array
    {
        $baseCurrency = strtoupper($baseCurrency);
        $today        = now()->toDateString();
        $results      = [];

        foreach (array_unique($targetCurrencies) as $target) {
            $target = strtoupper($target);

            if ($target === $baseCurrency) {
                $this->upsertRate($baseCurrency, $target, 1.0, $today, 'identity', false);
                $results[$target] = ['rate' => 1.0, 'stale' => false];
                continue;
            }

            $fetched = $this->fetchFromApi($baseCurrency, $target);

            if ($fetched !== null) {
                $this->upsertRate($baseCurrency, $target, $fetched, $today, 'fxapi', false);
                // Also store the inverse
                $this->upsertRate($target, $baseCurrency, round(1 / $fetched, 8), $today, 'fxapi', false);
                $results[$target] = ['rate' => $fetched, 'stale' => false];
            } else {
                // API failed — carry forward last known rate marked as stale
                $last = ExchangeRate::query()
                    ->where('base_currency', $baseCurrency)
                    ->where('target_currency', $target)
                    ->orderByDesc('rate_date')
                    ->first();

                if ($last) {
                    $carriedRate = (float) $last->rate;
                    $this->upsertRate($baseCurrency, $target, $carriedRate, $today, 'fallback', true);
                    $results[$target] = ['rate' => $carriedRate, 'stale' => true];
                    Log::warning("FX: Using stale rate for {$baseCurrency}/{$target}: {$carriedRate}");
                } else {
                    $results[$target] = null;
                    Log::error("FX: No rate available for {$baseCurrency}/{$target}");
                }
            }
        }

        return $results;
    }

    /**
     * Return all most-recent rates for a given base currency as a map:
     *   ['USD' => ['rate' => 0.74, 'is_stale' => false, 'updated_at' => '...'], ...]
     */
    public function getLatestRatesForBase(string $baseCurrency): array
    {
        $baseCurrency = strtoupper($baseCurrency);

        $rows = DB::table('exchange_rates as r1')
            ->join(
                DB::raw('(SELECT base_currency, target_currency, MAX(rate_date) AS max_date
                          FROM exchange_rates
                          WHERE base_currency = ?
                          GROUP BY base_currency, target_currency) as latest'),
                function ($join) {
                    $join->on('r1.base_currency', '=', 'latest.base_currency')
                         ->on('r1.target_currency', '=', 'latest.target_currency')
                         ->on('r1.rate_date', '=', 'latest.max_date');
                }
            )
            ->addBinding($baseCurrency, 'join')
            ->where('r1.base_currency', $baseCurrency)
            ->select('r1.target_currency', 'r1.rate', 'r1.is_stale', 'r1.rate_date', 'r1.updated_at')
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $map[$r->target_currency] = [
                'rate'       => (float) $r->rate,
                'is_stale'   => (bool)  $r->is_stale,
                'rate_date'  => $r->rate_date,
                'updated_at' => $r->updated_at,
            ];
        }

        // Self-reference
        $map[$baseCurrency] = [
            'rate'      => 1.0,
            'is_stale'  => false,
            'rate_date' => now()->toDateString(),
            'updated_at'=> now()->toDateTimeString(),
        ];

        return $map;
    }

    // ── Private helpers ────────────────────────────────────────────────────

    private function fetchFromApi(string $from, string $to): ?float
    {
        try {
            $response = Http::timeout(self::TIMEOUT_S)
                ->get(self::API_URL . "/{$from}/{$to}.json");

            if (! $response->ok()) {
                return null;
            }

            $data = $response->json();
            $rate = $data['rate'] ?? null;

            return is_numeric($rate) && $rate > 0 ? (float) $rate : null;
        } catch (\Throwable $e) {
            Log::error("FX API error for {$from}/{$to}: " . $e->getMessage());

            return null;
        }
    }

    private function upsertRate(
        string $base,
        string $target,
        float  $rate,
        string $date,
        string $source,
        bool   $isStale,
    ): void {
        $now = now()->toDateTimeString();

        DB::table('exchange_rates')->upsert(
            [[
                'base_currency'    => $base,
                'target_currency'  => $target,
                'rate'             => $rate,
                'rate_date'        => $date,
                'source'           => $source,
                'is_stale'         => $isStale ? 1 : 0,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]],
            ['base_currency', 'target_currency', 'rate_date'],
            ['rate', 'source', 'is_stale', 'updated_at']
        );
    }
}

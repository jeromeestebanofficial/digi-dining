<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ExchangeRateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function __construct(private readonly ExchangeRateService $fxService) {}

    /**
     * GET /v1/finance/fx/rates
     *
     * Returns all latest cached rates from the tenant's base currency.
     * Frontend uses these for display-only currency conversion (not financial calcs).
     */
    public function latestRates(Request $request): JsonResponse
    {
        $user         = $request->user();
        $baseCurrency = strtoupper((string) (
            \DB::table('tenants')
                ->where('id', $user->tenant_id)
                ->value('base_currency')
            ?? 'SGD'
        ));

        $rates = $this->fxService->getLatestRatesForBase($baseCurrency);

        return response()->json([
            'base'  => $baseCurrency,
            'rates' => $rates,
        ]);
    }

    /**
     * GET /v1/finance/fx/rate?from=SGD&to=PHP&date=2026-04-26
     *
     * Returns one specific cached rate for a pair/date.
     * Falls back to most recent if exact date not cached.
     */
    public function getRate(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['required', 'string', 'size:3'],
            'to'   => ['required', 'string', 'size:3'],
            'date' => ['nullable', 'date'],
        ]);

        $from = strtoupper((string) $request->query('from'));
        $to   = strtoupper((string) $request->query('to'));
        $date = $request->query('date');

        $result = $this->fxService->getRate($from, $to, $date);

        if ($result === null) {
            return response()->json([
                'error' => "No cached rate available for {$from}/{$to}",
            ], 404);
        }

        return response()->json([
            'from'       => $from,
            'to'         => $to,
            'rate'       => $result['rate'],
            'is_stale'   => $result['is_stale'],
            'rate_date'  => $result['rate_date'],
        ]);
    }

    /**
     * GET /v1/finance/fx/eagle-view
     *
     * Multi-currency breakdown + base-normalised total for owner eagle view.
     * Scoped to the authenticated tenant.
     */
    public function eagleView(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to'   => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $user     = $request->user();
        $tenantId = $user->tenant_id;
        $from     = (string) ($request->query('from') ?? now()->toDateString());
        $to       = (string) ($request->query('to')   ?? now()->toDateString());
        $toTs     = $to . ' 23:59:59';

        $tenant = \DB::table('tenants')->where('id', $tenantId)->first(['base_currency', 'currency']);
        $base   = strtoupper((string) ($tenant->base_currency ?? $tenant->currency ?? 'SGD'));

        // Revenue grouped by branch currency (always accurate, no conversion)
        $byCurrency = \DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $toTs])
            ->whereNotNull('branch_currency')
            ->selectRaw('branch_currency AS currency, SUM(total_amount) AS revenue, COUNT(*) AS orders')
            ->groupBy('branch_currency')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'currency' => $r->currency,
                'revenue'  => round((float) $r->revenue, 2),
                'orders'   => (int) $r->orders,
            ])
            ->toArray();

        // For orders that pre-date this feature (no branch_currency), fall back to branch join
        $legacyByCurrency = \DB::table('orders')
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->where('orders.tenant_id', $tenantId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $toTs])
            ->whereNull('orders.branch_currency')
            ->selectRaw('branches.currency AS currency, SUM(orders.total_amount) AS revenue, COUNT(*) AS orders')
            ->groupBy('branches.currency')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'currency' => $r->currency,
                'revenue'  => round((float) $r->revenue, 2),
                'orders'   => (int) $r->orders,
            ])
            ->toArray();

        // Merge legacy into byCurrency
        $mergedMap = [];
        foreach (array_merge($byCurrency, $legacyByCurrency) as $row) {
            $c = $row['currency'];
            if (isset($mergedMap[$c])) {
                $mergedMap[$c]['revenue'] += $row['revenue'];
                $mergedMap[$c]['orders']  += $row['orders'];
            } else {
                $mergedMap[$c] = $row;
            }
        }
        $currencyBreakdown = array_values($mergedMap);

        // Combined revenue in base currency — use stored amount_base (most accurate)
        $normalizedBase = \DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $toTs])
            ->whereNotNull('amount_base')
            ->where('base_currency', $base)
            ->selectRaw('SUM(amount_base) AS total_base, MAX(fx_rate_stale) AS any_stale')
            ->first();

        // For legacy orders without amount_base: best-effort using today's cached rate
        $legacyOrders = \DB::table('orders')
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->where('orders.tenant_id', $tenantId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $toTs])
            ->whereNull('orders.amount_base')
            ->selectRaw('branches.currency AS currency, SUM(orders.total_amount) AS revenue')
            ->groupBy('branches.currency')
            ->get();

        $legacyBase  = 0.0;
        $legacyStale = false;

        foreach ($legacyOrders as $row) {
            $rateResult = $this->fxService->getRate($row->currency, $base);
            if ($rateResult) {
                $legacyBase  += (float) $row->revenue * $rateResult['rate'];
                $legacyStale = $legacyStale || $rateResult['is_stale'];
            }
        }

        $totalBase     = round(((float) ($normalizedBase?->total_base ?? 0)) + $legacyBase, 2);
        $anyStale      = (bool) ($normalizedBase?->any_stale ?? false) || $legacyStale;

        return response()->json([
            'base_currency'      => $base,
            'currency_breakdown' => $currencyBreakdown,
            'combined_base'      => [
                'currency'    => $base,
                'amount'      => $totalBase,
                'is_stale'    => $anyStale,
            ],
            'period'             => ['from' => $from, 'to' => $to],
        ]);
    }
}

<?php

namespace App\Services;

use App\Models\DailyInventorySnapshot;
use App\Models\InventoryItem;
use App\Models\InventoryLot;
use App\Models\RecipeLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\BranchAccess;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryAnalyticsService
{
    /**
     * Full analytics response: summary KPIs + chart-ready series.
     *
     * COGS = PO received cost + stocktake value adjustments (additive).
     * The stocktake adjustment uses persisted value_variance on approved session lines;
     * positive value_variance = more stock than books (gain reduces effective COGS),
     * negative = shrinkage (adds to effective COGS).
     *
     * category_key is the raw catalog.category string. inventory_catalog has no
     * category_id column — clients must not assume a UUID here.
     */
    public function analytics(
        User $actor,
        string $branchId,
        string $from,
        string $to,
        string $granularity = 'day',
    ): array {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $cogs     = $this->computeCogs($branchId, $from, $to);
        $avgInv   = $this->computeAverageInventoryValue($branchId, $from, $to);
        $turnover = ($avgInv !== null && $avgInv > 0)
            ? round($cogs['total'] / $avgInv, 4)
            : null;
        $varianceDollars = $this->computeVarianceDollars($branchId, $from, $to);

        return [
            'summary' => [
                'cogs'             => $cogs['total'],
                'cogs_po'          => $cogs['po_received'],
                'cogs_stocktake'   => $cogs['stocktake_adj'],
                'turnover'         => $turnover,
                'variance_dollars' => $varianceDollars,
                'period'           => ['from' => $from, 'to' => $to],
            ],
            'byCategoryDate' => $this->buildChartSeries($branchId, $from, $to, $granularity),
        ];
    }

    /**
     * COGS for the period.
     *
     * Base: sum of (received_qty × unit_cost) for PO lines whose purchase_order has
     * status in [received, partial] and received_date within the window (calendar days;
     * whereDate avoids SQLite treating midnight timestamps as outside an upper bound of Y-m-d).
     *
     * Adjustment: sum of stocktake_lines.value_variance from sessions with status=approved
     * and approved_at within the window. value_variance is persisted at submit time as
     * (counted - system_qty_snapshot) × unit_cost_snapshot, so it reflects the dollar
     * impact of physical discrepancies versus the books.
     */
    private function computeCogs(string $branchId, string $from, string $to): array
    {
        $poCost = (float) DB::table('purchase_orders as po')
            ->join('purchase_order_lines as pol', 'pol.purchase_order_id', '=', 'po.id')
            ->where('po.branch_id', $branchId)
            ->whereIn('po.status', ['received', 'partial'])
            ->whereDate('po.received_date', '>=', $from)
            ->whereDate('po.received_date', '<=', $to)
            ->sum(DB::raw('pol.received_qty * pol.unit_cost'));

        $stocktakeAdj = (float) DB::table('stocktake_sessions as ss')
            ->join('stocktake_lines as sl', 'sl.stocktake_session_id', '=', 'ss.id')
            ->where('ss.branch_id', $branchId)
            ->where('ss.status', 'approved')
            ->whereBetween('ss.approved_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->whereNotNull('sl.value_variance')
            ->sum('sl.value_variance');

        return [
            'total'         => round($poCost + $stocktakeAdj, 2),
            'po_received'   => round($poCost, 2),
            'stocktake_adj' => round($stocktakeAdj, 2),
        ];
    }

    /**
     * Average inventory value for the period using daily snapshots.
     * Opening = snapshot at ($from - 1 day); closing = snapshot at $to.
     * Average = (opening + closing) / 2.
     *
     * Falls back to live inventory_items × catalog cost when no snapshots exist
     * for either boundary date (e.g. before nightly job ran).
     */
    private function computeAverageInventoryValue(string $branchId, string $from, string $to): ?float
    {
        $openingDate = Carbon::parse($from)->subDay()->toDateString();

        $opening = (float) DailyInventorySnapshot::where('branch_id', $branchId)
            ->where('snapshot_date', $openingDate)
            ->sum('closing_value');

        $closing = (float) DailyInventorySnapshot::where('branch_id', $branchId)
            ->where('snapshot_date', $to)
            ->sum('closing_value');

        if ($opening === 0.0 && $closing === 0.0) {
            $live = (float) DB::table('inventory_items as ii')
                ->join('inventory_catalog as ic', 'ic.id', '=', 'ii.catalog_item_id')
                ->where('ii.branch_id', $branchId)
                ->sum(DB::raw('ii.quantity * ic.cost_per_purchase_unit'));

            return $live > 0 ? round($live, 2) : null;
        }

        $avg = ($opening + $closing) / 2;

        return $avg > 0 ? round($avg, 2) : null;
    }

    /**
     * Variance in dollars for the period.
     * Per item: (theoretical_usage - actual_usage) × unit_cost.
     * Theoretical is recipe-based: aggregates total sold movements for recipe outputs,
     * then computes expected ingredient consumption from recipe BOMs.
     * Actual = sum of |sale| + |waste| movements for the period.
     */
    private function computeVarianceDollars(string $branchId, string $from, string $to): float
    {
        $fromTs = $from.' 00:00:00';
        $toTs   = $to.' 23:59:59';

        // Actual usage per inventory_item_id
        $actualByItem = StockMovement::with('inventoryItem.catalogItem')
            ->where('branch_id', $branchId)
            ->whereIn('type', ['sale', 'waste'])
            ->whereBetween('created_at', [$fromTs, $toTs])
            ->get()
            ->groupBy('inventory_item_id')
            ->map(fn ($g) => [
                'qty'      => $g->sum(fn ($m) => abs((float) $m->quantity_change)),
                'item'     => $g->first()->inventoryItem,
            ]);

        if ($actualByItem->isEmpty()) {
            return 0.0;
        }

        // Total units sold per recipe-output catalog_item_id in the period
        $salesByOutputCatalog = StockMovement::with('inventoryItem:id,catalog_item_id')
            ->where('branch_id', $branchId)
            ->where('type', 'sale')
            ->whereBetween('created_at', [$fromTs, $toTs])
            ->get()
            ->groupBy(fn ($m) => $m->inventoryItem?->catalog_item_id)
            ->filter(fn ($g, $k) => $k !== null)
            ->map(fn ($g) => $g->sum(fn ($m) => abs((float) $m->quantity_change)));

        // Theoretical usage per ingredient catalog_item_id from recipe BOMs
        $theoreticalByCatalog = [];

        if ($salesByOutputCatalog->isNotEmpty()) {
            RecipeLine::with('recipe:id,catalog_item_id,yield_qty')
                ->whereHas('recipe', fn ($q) => $q->whereNotNull('catalog_item_id'))
                ->each(function (RecipeLine $line) use ($salesByOutputCatalog, &$theoreticalByCatalog) {
                    $recipe = $line->recipe;
                    if (!$recipe || !$recipe->catalog_item_id) {
                        return;
                    }

                    $soldQty = $salesByOutputCatalog[$recipe->catalog_item_id] ?? 0;
                    if ($soldQty <= 0) {
                        return;
                    }

                    $yieldQty = (float) $recipe->yield_qty ?: 1;
                    $usage    = ($soldQty / $yieldQty) * (float) $line->quantity;
                    $key      = $line->catalog_item_id;

                    $theoreticalByCatalog[$key] = ($theoreticalByCatalog[$key] ?? 0) + $usage;
                });
        }

        $total = 0.0;

        foreach ($actualByItem as ['qty' => $actualQty, 'item' => $item]) {
            if (!$item || !$item->catalog_item_id) {
                continue;
            }

            $unitCost    = (float) ($item->catalogItem?->cost_per_purchase_unit ?? 0);
            $theoretical = $theoreticalByCatalog[$item->catalog_item_id] ?? null;

            if ($theoretical === null || $unitCost <= 0) {
                continue;
            }

            $total += ($theoretical - $actualQty) * $unitCost;
        }

        return round($total, 2);
    }

    /**
     * Build chart-ready series for COGS and usage cost, bucketed by category + granularity.
     *
     * cogs series: PO received cost grouped by catalog.category and received_date bucket.
     * variance_dollars series: waste + manual_adjustment movement cost by category+date
     *   (represents realized loss/shrinkage by category per period — practical proxy for
     *    the per-bucket impact portion of the summary variance_dollars metric).
     */
    private function buildChartSeries(string $branchId, string $from, string $to, string $granularity): array
    {
        $poRows = DB::table('purchase_orders as po')
            ->join('purchase_order_lines as pol', 'pol.purchase_order_id', '=', 'po.id')
            ->join('inventory_catalog as ic', 'ic.id', '=', 'pol.catalog_item_id')
            ->where('po.branch_id', $branchId)
            ->whereIn('po.status', ['received', 'partial'])
            ->whereDate('po.received_date', '>=', $from)
            ->whereDate('po.received_date', '<=', $to)
            ->select('po.received_date', 'ic.category', DB::raw('SUM(pol.received_qty * pol.unit_cost) as cost'))
            ->groupBy('po.received_date', 'ic.category')
            ->get();

        $lossRows = DB::table('stock_movements as sm')
            ->join('inventory_items as ii', 'ii.id', '=', 'sm.inventory_item_id')
            ->join('inventory_catalog as ic', 'ic.id', '=', 'ii.catalog_item_id')
            ->where('sm.branch_id', $branchId)
            ->whereIn('sm.type', ['waste', 'manual_adjustment'])
            ->where('sm.quantity_change', '<', 0)
            ->whereBetween('sm.created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->select(
                DB::raw('DATE(sm.created_at) as movement_date'),
                'ic.category',
                DB::raw('SUM(ABS(sm.quantity_change) * COALESCE(ic.cost_per_purchase_unit, 0)) as cost'),
            )
            ->groupBy('movement_date', 'ic.category')
            ->get();

        return [
            'cogs'             => $this->formatSeries($poRows, 'received_date', $from, $to, $granularity),
            'variance_dollars' => $this->formatSeries($lossRows, 'movement_date', $from, $to, $granularity),
        ];
    }

    private function formatSeries(Collection $rows, string $dateCol, string $from, string $to, string $granularity): array
    {
        $labels     = $this->generateBuckets($from, $to, $granularity);
        $categories = $rows->pluck('category')->filter()->unique()->values();

        if ($categories->isEmpty()) {
            return ['labels' => $labels, 'datasets' => []];
        }

        $map = [];
        foreach ($rows as $row) {
            $bucket = $this->dateToBucket((string) $row->{$dateCol}, $granularity);
            $cat    = $row->category ?? 'Uncategorized';
            $map[$bucket][$cat] = ($map[$bucket][$cat] ?? 0.0) + (float) $row->cost;
        }

        $datasets = $categories->map(fn ($cat) => [
            'label'        => (string) $cat,
            'category_key' => (string) $cat,
            'data'         => array_map(fn ($lbl) => round($map[$lbl][$cat] ?? 0, 2), $labels),
        ])->values()->all();

        return ['labels' => $labels, 'datasets' => $datasets];
    }

    private function generateBuckets(string $from, string $to, string $granularity): array
    {
        $labels  = [];
        $current = Carbon::parse($from);
        $end     = Carbon::parse($to);

        while ($current->lte($end)) {
            $labels[] = $this->dateToBucket($current->toDateString(), $granularity);
            match ($granularity) {
                'week'  => $current->addWeek(),
                'month' => $current->addMonth(),
                default => $current->addDay(),
            };
        }

        return array_values(array_unique($labels));
    }

    private function dateToBucket(string $date, string $granularity): string
    {
        $c = Carbon::parse($date);

        return match ($granularity) {
            'week'  => $c->startOfWeek()->toDateString(),
            'month' => $c->startOfMonth()->toDateString(),
            default => $c->toDateString(),
        };
    }

    /**
     * Lot-based waste forecast with PO reduction heuristic.
     *
     * Returns lots whose quantity is unlikely to be fully consumed before best_before_date,
     * based on average daily sale rate over the lookback window.
     * Items with no sales history in the lookback window are skipped (no actionable rate).
     *
     * suggested_po_reduction_percent: min(15, round(at_risk / 30d_consumed × 100, 1)).
     * Capped at 15% to avoid over-correcting on short-run anomalies.
     */
    public function wasteForecast(User $actor, string $branchId, int $lookbackDays = 14): array
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $epsilon      = 0.001;
        $today        = now()->toDateString();
        $lookbackFrom = now()->subDays($lookbackDays)->toDateString();
        $thirtyDaysAgo = now()->subDays(30)->toDateString();

        $lots = InventoryLot::with('inventoryItem.catalogItem')
            ->whereHas('inventoryItem', fn ($q) => $q->where('branch_id', $branchId))
            ->where('is_active', true)
            ->where('quantity', '>', 0)
            ->whereNotNull('best_before_date')
            ->where('best_before_date', '>=', $today)
            ->orderBy('best_before_date')
            ->get();

        if ($lots->isEmpty()) {
            return [];
        }

        $itemIds = $lots->pluck('inventoryItem.id')->filter()->unique()->values()->all();

        // Avg daily sale rate per item over lookback window
        $salesByItem = StockMovement::whereIn('inventory_item_id', $itemIds)
            ->where('branch_id', $branchId)
            ->where('type', 'sale')
            ->where('created_at', '>=', $lookbackFrom.' 00:00:00')
            ->get()
            ->groupBy('inventory_item_id')
            ->map(fn ($g) => $g->sum(fn ($m) => abs((float) $m->quantity_change)));

        // 30-day consumed (sale + waste) per item for the reduction denominator
        $consumed30 = StockMovement::whereIn('inventory_item_id', $itemIds)
            ->where('branch_id', $branchId)
            ->whereIn('type', ['sale', 'waste'])
            ->where('created_at', '>=', $thirtyDaysAgo.' 00:00:00')
            ->get()
            ->groupBy('inventory_item_id')
            ->map(fn ($g) => $g->sum(fn ($m) => abs((float) $m->quantity_change)));

        $results = [];

        foreach ($lots as $lot) {
            $item = $lot->inventoryItem;
            if (!$item) {
                continue;
            }

            $daysToExpiry = (int) now()->diffInDays(Carbon::parse($lot->best_before_date), false);
            if ($daysToExpiry < 0) {
                continue;
            }

            $totalSold   = $salesByItem[$item->id] ?? 0;
            $dailyRate   = $lookbackDays > 0 ? $totalSold / $lookbackDays : 0;

            // Skip items with no measurable sales history — no rate to forecast from
            if ($dailyRate < $epsilon) {
                continue;
            }

            $expectedUse = $dailyRate * $daysToExpiry;
            $atRisk      = max(0.0, (float) $lot->quantity - $expectedUse);

            if ($atRisk < $epsilon) {
                continue;
            }

            $consumed30d = max((float) ($consumed30[$item->id] ?? 0), $epsilon);
            $suggestedReduction = min(15.0, round(($atRisk / $consumed30d) * 100, 1));

            $catalog     = $item->catalogItem;
            $categoryRaw = $catalog?->category ?? 'Uncategorized';
            $itemName    = $catalog?->name ?? $item->display_name ?? 'Item';

            $results[] = [
                'inventory_catalog_id'           => $catalog?->id,
                'name'                           => $itemName,
                'category_key'                   => $categoryRaw,
                'lot_id'                         => $lot->id,
                'quantity_uom'                   => $item->unit,
                'best_before_date'               => $lot->best_before_date->toDateString(),
                'at_risk_quantity'               => round($atRisk, 3),
                'suggested_po_reduction_percent' => $suggestedReduction,
                'message'                        => sprintf(
                    'Reduce next PO for "%s" by %.1f%% — %.2f %s at risk of expiring in %d day%s.',
                    $itemName,
                    $suggestedReduction,
                    $atRisk,
                    $item->unit,
                    $daysToExpiry,
                    $daysToExpiry === 1 ? '' : 's',
                ),
            ];
        }

        return $results;
    }
}

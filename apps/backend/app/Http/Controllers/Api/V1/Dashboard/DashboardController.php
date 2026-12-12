<?php

namespace App\Http\Controllers\Api\V1\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Recipe;
use App\Services\RecipeService;
use App\Support\BranchAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    // ── JSON endpoints ─────────────────────────────────────────────────────

    public function business(Request $request): JsonResponse
    {
        [$tenantId, $from, $to, $scopeBranchId] = $this->validateBusiness($request);
        return response()->json($this->buildBusinessData($tenantId, $from, $to, $scopeBranchId));
    }

    public function branchOps(Request $request): JsonResponse
    {
        [$tenantId, $branchId, $from, $to] = $this->validateBranchOps($request);
        return response()->json($this->buildBranchOpsData($tenantId, $branchId, $from, $to));
    }

    /**
     * Top menu items by revenue for the branch/date range, with optional recipe-based margin %
     * and a simple Stars / Dogs style quadrant (volume vs margin).
     */
    public function branchTopItems(Request $request, RecipeService $recipeService): JsonResponse
    {
        [$tenantId, $branchId, $from, $to] = $this->validateBranchOps($request);
        $toTs = $to . ' 23:59:59';

        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $toTs])
            ->selectRaw('
                order_items.menu_item_id AS menu_item_id,
                MAX(order_items.name) AS name,
                SUM(order_items.quantity) AS quantity,
                SUM(order_items.line_total) AS revenue
            ')
            ->groupBy('order_items.menu_item_id')
            ->orderByDesc('revenue')
            ->limit(12)
            ->get();

        $items = [];
        $marginsForMedian = [];
        $qtysForMedian = [];

        foreach ($rows as $r) {
            $revenue = round((float) $r->revenue, 2);
            $qty = (int) $r->quantity;
            $marginPct = null;
            $cogsEstimate = null;

            $recipe = Recipe::query()
                ->where('tenant_id', $tenantId)
                ->where('menu_item_id', $r->menu_item_id)
                ->whereNull('menu_item_variant_id')
                ->first();

            if ($recipe) {
                try {
                    $cost = $recipeService->calculateCost($recipe->id);
                    $cpu = (float) ($cost['cost_per_yield'] ?? 0);
                    if ($cpu > 0 && $qty > 0) {
                        $cogsEstimate = round($cpu * $qty, 2);
                        if ($revenue > 0) {
                            $marginPct = round((1 - min($cogsEstimate / $revenue, 2)) * 100, 1);
                        }
                    }
                } catch (\Throwable) {
                    // leave margin null
                }
            }

            if ($marginPct !== null) {
                $marginsForMedian[] = $marginPct;
            }
            $qtysForMedian[] = $qty;

            $items[] = [
                'menu_item_id' => $r->menu_item_id,
                'name'         => $r->name,
                'quantity'     => $qty,
                'revenue'      => $revenue,
                'margin_pct'   => $marginPct,
                'cogs_estimate'=> $cogsEstimate,
            ];
        }

        $medQ = $this->medianFloat($qtysForMedian);
        $medM = $this->medianFloat($marginsForMedian);

        foreach ($items as &$it) {
            $it['matrix'] = $this->classifyMatrix($it['quantity'], $it['margin_pct'], $medQ, $medM);
        }
        unset($it);

        return response()->json(['items' => $items, 'medians' => ['quantity' => $medQ, 'margin_pct' => $medM]]);
    }

    /**
     * Menu engineering matrix: X = total quantity sold, Y = average contribution margin per unit ($),
     * from base recipe cost × sold qty when a recipe exists. Global medians/averages are over all
     * sold items in the branch/date range (for quadrant splits).
     */
    public function menuEngineeringMatrix(Request $request, RecipeService $recipeService): JsonResponse
    {
        [$tenantId, $branchId, $from, $to] = $this->validateBranchOps($request);
        $toTs = $to . ' 23:59:59';

        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('menu_items as mi', 'mi.id', '=', 'order_items.menu_item_id')
            ->leftJoin('menu_categories as mc', 'mc.id', '=', 'mi.category_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->where('mi.tenant_id', $tenantId)
            ->where('mi.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $toTs])
            ->selectRaw('
                order_items.menu_item_id AS menu_item_id,
                MAX(mi.name) AS name,
                MAX(mi.category_id) AS category_id,
                MAX(mc.name) AS category_name,
                SUM(order_items.quantity) AS quantity,
                SUM(order_items.line_total) AS revenue
            ')
            ->groupBy('order_items.menu_item_id')
            ->orderByDesc('revenue')
            ->get();

        $categories = DB::table('menu_categories')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn ($c) => ['id' => $c->id, 'name' => $c->name])
            ->values()
            ->all();

        $items = [];
        $qtysForMedian = [];
        $cmPerUnitForMedian = [];

        foreach ($rows as $r) {
            $revenue = round((float) $r->revenue, 2);
            $qty = (int) $r->quantity;
            $cmPerUnit = null;
            $cogsEstimate = null;

            $recipe = Recipe::query()
                ->where('tenant_id', $tenantId)
                ->where('menu_item_id', $r->menu_item_id)
                ->whereNull('menu_item_variant_id')
                ->first();

            if ($recipe && $qty > 0) {
                try {
                    $cost = $recipeService->calculateCost($recipe->id);
                    $cpu = (float) ($cost['cost_per_yield'] ?? 0);
                    if ($cpu > 0) {
                        $cogsEstimate = round($cpu * $qty, 2);
                        $pricePerUnit = $revenue / $qty;
                        $cmPerUnit = round($pricePerUnit - $cpu, 4);
                    }
                } catch (\Throwable) {
                    // leave cm null
                }
            }

            $qtysForMedian[] = $qty;
            if ($cmPerUnit !== null) {
                $cmPerUnitForMedian[] = $cmPerUnit;
            }

            $items[] = [
                'menu_item_id' => $r->menu_item_id,
                'name' => $r->name,
                'category_id' => $r->category_id,
                'category_name' => $r->category_name,
                'total_quantity_sold' => $qty,
                'total_revenue' => $revenue,
                'contribution_margin_per_unit' => $cmPerUnit,
                'cogs_estimate' => $cogsEstimate,
            ];
        }

        $medQ = $this->medianFloat($qtysForMedian);
        $medCm = $this->medianFloat($cmPerUnitForMedian);
        $avgQ = $this->averageFloat($qtysForMedian);
        $avgCm = $this->averageFloat($cmPerUnitForMedian);

        foreach ($items as &$it) {
            $it['matrix'] = $this->classifyMatrixUnits(
                $it['total_quantity_sold'],
                $it['contribution_margin_per_unit'],
                $medQ,
                $medCm
            );
        }
        unset($it);

        return response()->json([
            'items' => $items,
            'medians' => [
                'total_quantity_sold' => $medQ,
                'contribution_margin_per_unit' => $medCm,
            ],
            'averages' => [
                'total_quantity_sold' => $avgQ,
                'contribution_margin_per_unit' => $avgCm,
            ],
            'categories' => $categories,
        ]);
    }

    // ── Export endpoints ───────────────────────────────────────────────────

    public function businessExport(Request $request): Response|\Symfony\Component\HttpFoundation\Response
    {
        [$tenantId, $from, $to, $scopeBranchId] = $this->validateBusiness($request);
        $request->validate(['format' => ['required', Rule::in(['csv', 'pdf'])]]);

        $data     = $this->buildBusinessData($tenantId, $from, $to, $scopeBranchId);
        $label    = $request->query('label', "{$from} to {$to}");
        $tenant   = DB::table('tenants')->where('id', $tenantId)->value('name') ?? 'Business';
        $base     = 'business-summary-' . $from . '-' . $to;

        if ($request->query('format') === 'csv') {
            return $this->streamBusinessCsv($data, $tenant, $label, $base);
        }

        $pdf = Pdf::loadView('exports.business-summary', compact('data', 'tenant', 'label', 'from', 'to'))
            ->setPaper('a4', 'portrait');
        return $pdf->download($base . '.pdf');
    }

    public function branchOpsExport(Request $request): Response|\Symfony\Component\HttpFoundation\Response
    {
        [$tenantId, $branchId, $from, $to] = $this->validateBranchOps($request);
        $request->validate(['format' => ['required', Rule::in(['csv', 'pdf'])]]);

        $data       = $this->buildBranchOpsData($tenantId, $branchId, $from, $to);
        $label      = $request->query('label', "{$from} to {$to}");
        $branchName = DB::table('branches')->where('id', $branchId)->value('name') ?? 'Branch';
        $base       = 'branch-ops-' . preg_replace('/[^a-z0-9]+/i', '-', $branchName) . '-' . $from . '-' . $to;

        if ($request->query('format') === 'csv') {
            return $this->streamBranchOpsCsv($data, $branchName, $label, $base);
        }

        $pdf = Pdf::loadView('exports.branch-ops', compact('data', 'branchName', 'label', 'from', 'to'))
            ->setPaper('a4', 'portrait');
        return $pdf->download($base . '.pdf');
    }

    // ── Validation helpers ─────────────────────────────────────────────────

    private function validateBusiness(Request $request): array
    {
        $user     = $request->user();
        $tenantId = $user->tenant_id;
        $request->validate([
            'from'      => ['nullable', 'date'],
            'to'        => ['nullable', 'date', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
        ]);
        $from = $request->query('from', now()->toDateString());
        $to   = $request->query('to',   now()->toDateString());

        $scopeBranchId = BranchAccess::resolveListBranchId($user, $request->query('branch_id'));

        return [$tenantId, $from, $to, $scopeBranchId];
    }

    private function validateBranchOps(Request $request): array
    {
        $user     = $request->user();
        $tenantId = $user->tenant_id;
        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'      => ['nullable', 'date'],
            'to'        => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $branchId = (string) BranchAccess::resolveListBranchId($user, $request->query('branch_id'));
        $from     = $request->query('from', now()->toDateString());
        $to       = $request->query('to',   now()->toDateString());
        return [$tenantId, $branchId, $from, $to];
    }

    // ── Data builders ──────────────────────────────────────────────────────

    private function buildBusinessData(string $tenantId, string $from, string $to, ?string $scopeBranchId = null): array
    {
        $toTs = $to . ' 23:59:59';
        if ($scopeBranchId !== null && $scopeBranchId !== '') {
            $branchIds = collect([$scopeBranchId]);
        } else {
            $branchIds = DB::table('branches')->where('tenant_id', $tenantId)->pluck('id');
        }

        $summary = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('created_at', [$from, $toTs])
            ->selectRaw("
                SUM(CASE WHEN status NOT IN ('canceled','voided') THEN total_amount  ELSE 0 END) AS total_revenue,
                SUM(CASE WHEN status NOT IN ('canceled','voided') THEN tax_amount    ELSE 0 END) AS total_tax,
                SUM(CASE WHEN status NOT IN ('canceled','voided') THEN discount_amount ELSE 0 END) AS total_discounts,
                COUNT(CASE WHEN status NOT IN ('canceled','voided') THEN 1 END)                  AS total_orders,
                COUNT(CASE WHEN status = 'voided'   THEN 1 END)                                  AS total_voids,
                COUNT(CASE WHEN status = 'canceled' THEN 1 END)                                  AS total_cancels
            ")
            ->first();

        $refunds = DB::table('refunds')
            ->where('tenant_id', $tenantId)
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'succeeded')
            ->whereBetween('created_at', [$from, $toTs])
            ->selectRaw('COALESCE(SUM(amount),0) AS total_refunds')
            ->first();

        $today     = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $todayRow = DB::table('orders')
            ->where('tenant_id', $tenantId)->whereIn('branch_id', $branchIds)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$today, $today . ' 23:59:59'])
            ->selectRaw('COALESCE(SUM(total_amount),0) AS revenue, COUNT(*) AS orders')
            ->first();

        $yesterdayRow = DB::table('orders')
            ->where('tenant_id', $tenantId)->whereIn('branch_id', $branchIds)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$yesterday, $yesterday . ' 23:59:59'])
            ->selectRaw('COALESCE(SUM(total_amount),0) AS revenue, COUNT(*) AS orders')
            ->first();

        $topBranchesQuery = DB::table('branches')
            ->leftJoin('orders', function ($join) use ($tenantId, $from, $toTs) {
                $join->on('orders.branch_id', '=', 'branches.id')
                    ->where('orders.tenant_id', '=', $tenantId)
                    ->whereBetween('orders.created_at', [$from, $toTs]);
            })
            ->where('branches.tenant_id', $tenantId)
            ->whereNull('branches.deleted_at');

        if ($scopeBranchId !== null && $scopeBranchId !== '') {
            $topBranchesQuery->where('branches.id', $scopeBranchId);
        }

        $topBranches = $topBranchesQuery
            ->selectRaw("
                branches.id,
                branches.name,
                COALESCE(SUM(CASE WHEN orders.status NOT IN ('canceled','voided') THEN orders.total_amount ELSE 0 END),0) AS revenue,
                COALESCE(SUM(CASE WHEN orders.status NOT IN ('canceled','voided') THEN 1 ELSE 0 END),0) AS orders
            ")
            ->groupBy('branches.id', 'branches.name')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'id'      => $r->id,
                'name'    => $r->name,
                'revenue' => round((float) $r->revenue, 2),
                'orders'  => (int) $r->orders,
            ])
            ->toArray();

        return [
            'summary' => [
                'total_revenue'   => round((float) ($summary?->total_revenue ?? 0), 2),
                'total_tax'       => round((float) ($summary?->total_tax ?? 0), 2),
                'total_discounts' => round((float) ($summary?->total_discounts ?? 0), 2),
                'total_refunds'   => round((float) ($refunds?->total_refunds ?? 0), 2),
                'total_orders'    => (int) ($summary?->total_orders ?? 0),
                'total_voids'     => (int) ($summary?->total_voids ?? 0),
                'total_cancels'   => (int) ($summary?->total_cancels ?? 0),
            ],
            'today'        => ['revenue' => round((float) ($todayRow?->revenue ?? 0), 2),    'orders' => (int) ($todayRow?->orders ?? 0)],
            'yesterday'    => ['revenue' => round((float) ($yesterdayRow?->revenue ?? 0), 2), 'orders' => (int) ($yesterdayRow?->orders ?? 0)],
            'top_branches' => $topBranches,
            'branch_count' => count($branchIds),
        ];
    }

    private function buildBranchOpsData(string $tenantId, string $branchId, string $from, string $to): array
    {
        $toTs = $to . ' 23:59:59';

        $totalTables    = DB::table('tables')->where('branch_id', $branchId)->count();
        $activeSessions = DB::table('table_sessions')->where('branch_id', $branchId)->where('status', 'active')->count();

        $stockAlerts = DB::table('inventory_items')
            ->where('branch_id', $branchId)
            ->where(function ($q) {
                $q->whereColumn('quantity', '<=', 'low_stock_threshold')->orWhere('quantity', '<=', 0);
            })
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN quantity <= 0 THEN 1 ELSE 0 END) AS oos, SUM(CASE WHEN quantity > 0 AND quantity <= low_stock_threshold THEN 1 ELSE 0 END) AS low_stock')
            ->first();

        $avgTime = DB::table('order_status_history AS h_recv')
            ->join('order_status_history AS h_srv', 'h_recv.order_id', '=', 'h_srv.order_id')
            ->join('orders', 'orders.id', '=', 'h_recv.order_id')
            ->where('orders.branch_id', $branchId)->where('orders.tenant_id', $tenantId)
            ->where('h_recv.to_status', 'received')->where('h_srv.to_status', 'served')
            ->whereBetween('orders.created_at', [$from, $toTs])
            ->selectRaw('AVG(TIMESTAMPDIFF(SECOND, h_recv.created_at, h_srv.created_at)) AS avg_seconds')
            ->first();

        $recentVoids = DB::table('orders')
            ->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->whereIn('status', ['voided', 'canceled'])
            ->whereBetween('created_at', [$from, $toTs])
            ->selectRaw('id, order_number, status, total_amount, created_at')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'id'           => $r->id,
                'order_number' => $r->order_number,
                'status'       => $r->status,
                'total_amount' => round((float) $r->total_amount, 2),
                'created_at'   => $r->created_at,
            ])
            ->toArray();

        $avgSeconds = $avgTime?->avg_seconds ? round((float) $avgTime->avg_seconds) : null;

        $totals = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $toTs])
            ->selectRaw('COUNT(*) AS total_orders, COALESCE(SUM(total_amount),0) AS total_sales')
            ->first();

        $salesByCategory = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->join('menu_categories', 'menu_categories.id', '=', 'menu_items.category_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $toTs])
            ->selectRaw('menu_categories.name AS category, COALESCE(SUM(order_items.line_total),0) AS sales')
            ->groupBy('menu_categories.id', 'menu_categories.name')
            ->orderByDesc('sales')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'name' => $r->category,
                'sales' => round((float) $r->sales, 2),
            ])
            ->toArray();

        $salesByHourRaw = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $toTs])
            ->selectRaw('HOUR(created_at) AS hour, COUNT(*) AS orders, COALESCE(SUM(total_amount),0) AS sales')
            ->groupByRaw('HOUR(created_at)')
            ->orderBy('hour')
            ->get()
            ->keyBy(fn ($r) => (int) $r->hour);

        $salesByHour = collect(range(0, 23))
            ->map(function (int $h) use ($salesByHourRaw) {
                $row = $salesByHourRaw->get($h);
                return [
                    'hour' => $h,
                    'orders' => (int) ($row->orders ?? 0),
                    'sales' => round((float) ($row->sales ?? 0), 2),
                ];
            })
            ->values()
            ->toArray();

        $salesTrend = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $toTs])
            ->selectRaw('DATE(created_at) AS date, COUNT(*) AS orders, COALESCE(SUM(total_amount),0) AS sales')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->map(function ($r) {
                $orders = (int) $r->orders;
                $sales = (float) $r->sales;
                return [
                    'date' => $r->date,
                    'orders' => $orders,
                    'sales' => round($sales, 2),
                    'aov' => $orders > 0 ? round($sales / $orders, 2) : 0,
                ];
            })
            ->toArray();

        return [
            'occupancy'                => ['active' => $activeSessions, 'total' => $totalTables, 'rate' => $totalTables > 0 ? round(($activeSessions / $totalTables) * 100, 1) : 0],
            'stock_alerts'             => ['total' => (int) ($stockAlerts?->total ?? 0), 'oos' => (int) ($stockAlerts?->oos ?? 0), 'low_stock' => (int) ($stockAlerts?->low_stock ?? 0)],
            'avg_fulfillment_seconds'  => $avgSeconds,
            'recent_voids'             => $recentVoids,
            'total_orders'             => (int) ($totals?->total_orders ?? 0),
            'total_sales'              => round((float) ($totals?->total_sales ?? 0), 2),
            'sales_by_category'        => $salesByCategory,
            'sales_by_hour'            => $salesByHour,
            'sales_trend'              => $salesTrend,
        ];
    }

    // ── CSV streamers ──────────────────────────────────────────────────────

    private function streamBusinessCsv(array $data, string $tenant, string $label, string $base): \Symfony\Component\HttpFoundation\Response
    {
        return response()->streamDownload(function () use ($data, $tenant, $label): void {
            $out = fopen('php://output', 'w');
            if ($out === false) return;
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Business Summary Export — ' . $tenant]);
            fputcsv($out, ['Period: ' . $label]);
            fputcsv($out, []);

            // Period summary
            fputcsv($out, ['PERIOD SUMMARY']);
            fputcsv($out, ['Metric', 'Value']);
            fputcsv($out, ['Gross Revenue',   number_format($data['summary']['total_revenue'],   2, '.', '')]);
            fputcsv($out, ['Tax Collected',   number_format($data['summary']['total_tax'],       2, '.', '')]);
            fputcsv($out, ['Discounts Given', number_format($data['summary']['total_discounts'], 2, '.', '')]);
            fputcsv($out, ['Refunds Issued',  number_format($data['summary']['total_refunds'],  2, '.', '')]);
            fputcsv($out, ['Net Revenue',     number_format($data['summary']['total_revenue'] - $data['summary']['total_refunds'], 2, '.', '')]);
            fputcsv($out, ['Total Orders',    $data['summary']['total_orders']]);
            fputcsv($out, ['Voids',           $data['summary']['total_voids']]);
            fputcsv($out, ['Cancellations',   $data['summary']['total_cancels']]);
            fputcsv($out, []);

            // Top branches
            fputcsv($out, ['TOP BRANCHES']);
            fputcsv($out, ['Rank', 'Branch', 'Revenue', 'Orders']);
            foreach ($data['top_branches'] as $i => $b) {
                fputcsv($out, [$i + 1, $b['name'], number_format($b['revenue'], 2, '.', ''), $b['orders']]);
            }
            fclose($out);
        }, $base . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function streamBranchOpsCsv(array $data, string $branchName, string $label, string $base): \Symfony\Component\HttpFoundation\Response
    {
        return response()->streamDownload(function () use ($data, $branchName, $label): void {
            $out = fopen('php://output', 'w');
            if ($out === false) return;
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Branch Operations Export — ' . $branchName]);
            fputcsv($out, ['Period: ' . $label]);
            fputcsv($out, []);

            // Ops snapshot
            fputcsv($out, ['OPERATIONS SNAPSHOT']);
            fputcsv($out, ['Metric', 'Value']);
            fputcsv($out, ['Active Tables',      $data['occupancy']['active'] . ' / ' . $data['occupancy']['total']]);
            fputcsv($out, ['Occupancy Rate',     $data['occupancy']['rate'] . '%']);
            fputcsv($out, ['OOS Items',          $data['stock_alerts']['oos']]);
            fputcsv($out, ['Low Stock Items',    $data['stock_alerts']['low_stock']]);
            $avg = $data['avg_fulfillment_seconds'];
            fputcsv($out, ['Avg Fulfillment',    $avg !== null ? floor($avg / 60) . 'm ' . ($avg % 60) . 's' : 'N/A']);
            fputcsv($out, []);

            // Voids/cancels
            fputcsv($out, ['VOIDS & CANCELLATIONS']);
            fputcsv($out, ['Order #', 'Status', 'Amount', 'Date', 'Time']);
            foreach ($data['recent_voids'] as $v) {
                $dt = new \DateTime($v['created_at']);
                fputcsv($out, [
                    $v['order_number'],
                    ucfirst($v['status']),
                    number_format($v['total_amount'], 2, '.', ''),
                    $dt->format('Y-m-d'),
                    $dt->format('H:i'),
                ]);
            }
            if (empty($data['recent_voids'])) {
                fputcsv($out, ['No voids or cancellations in this period.']);
            }
            fclose($out);
        }, $base . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array<int, float|int>  $values
     */
    private function medianFloat(array $values): float
    {
        if ($values === []) {
            return 0;
        }
        $nums = array_map(static fn ($v) => (float) $v, $values);
        sort($nums);
        $c = count($nums);
        $mid = (int) floor(($c - 1) / 2);
        if ($c % 2 === 1) {
            return $nums[$mid];
        }

        return ($nums[$mid] + $nums[$mid + 1]) / 2;
    }

    /**
     * @param  array<int, float|int>  $values
     */
    private function averageFloat(array $values): float
    {
        if ($values === []) {
            return 0;
        }

        return array_sum($values) / count($values);
    }

    /**
     * @return array{kind: string, label: string}
     */
    private function classifyMatrix(int $qty, ?float $marginPct, float $medQ, float $medM): array
    {
        if ($marginPct === null) {
            return ['kind' => 'unknown', 'label' => 'No recipe cost'];
        }

        $highQ = $qty >= $medQ;
        $highM = $marginPct >= $medM;

        if ($highQ && $highM) {
            return ['kind' => 'star', 'label' => 'Star'];
        }
        if (! $highQ && ! $highM) {
            return ['kind' => 'dog', 'label' => 'Dog'];
        }
        if ($highQ && ! $highM) {
            return ['kind' => 'plowhorse', 'label' => 'Plowhorse'];
        }

        return ['kind' => 'question', 'label' => 'Question mark'];
    }

    /**
     * Same quadrant logic as {@see classifyMatrix}, but Y is contribution margin per unit ($) vs median $/unit.
     *
     * @return array{kind: string, label: string}
     */
    private function classifyMatrixUnits(int $qty, ?float $cmPerUnit, float $medQ, float $medCm): array
    {
        if ($cmPerUnit === null) {
            return ['kind' => 'unknown', 'label' => 'No recipe cost'];
        }

        $highQ = $qty >= $medQ;
        $highM = $cmPerUnit >= $medCm;

        if ($highQ && $highM) {
            return ['kind' => 'star', 'label' => 'Star'];
        }
        if (! $highQ && ! $highM) {
            return ['kind' => 'dog', 'label' => 'Dog'];
        }
        if ($highQ && ! $highM) {
            return ['kind' => 'plowhorse', 'label' => 'Plowhorse'];
        }

        return ['kind' => 'question', 'label' => 'Question mark'];
    }
}

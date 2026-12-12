<?php

namespace App\Http\Controllers\Api\V1\Report;

use App\Http\Controllers\Controller;
use App\Models\DailyInventorySnapshot;
use App\Support\BranchAccess;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function sales(Request $request): JsonResponse
    {
        $user     = $request->user();
        $tenantId = $user->tenant_id;

        $request->validate([
            'branch_id'    => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'         => ['required', 'date'],
            'to'           => ['required', 'date', 'after_or_equal:from'],
            'compare_from' => ['nullable', 'date'],
            'compare_to'   => ['nullable', 'date', 'after_or_equal:compare_from'],
        ]);

        $branchId = (string) BranchAccess::resolveListBranchId($user, $request->query('branch_id'));
        $from     = $request->query('from');
        $to       = $request->query('to') . ' 23:59:59';

        $payload = [
            'summary'           => $this->buildSummary($tenantId, $branchId, $from, $to),
            'by_day'            => $this->buildByDay($tenantId, $branchId, $from, $to),
            'top_items'         => $this->buildTopItems($tenantId, $branchId, $from, $to),
            'top_categories'    => $this->buildTopCategories($tenantId, $branchId, $from, $to),
            'by_payment_method' => $this->buildByPaymentMethod($tenantId, $branchId, $from, $to),
            'by_source'         => $this->buildBySource($tenantId, $branchId, $from, $to),
            'tax_breakdown'     => $this->buildTaxBreakdown($tenantId, $branchId, $from, $to),
            'void_cancel'       => $this->buildVoidCancel($tenantId, $branchId, $from, $to),
            'modifier_revenue'  => $this->buildModifierRevenue($tenantId, $branchId, $from, $to),
        ];

        $compareFrom = $request->query('compare_from');
        $compareTo   = $request->query('compare_to');
        if ($compareFrom && $compareTo) {
            $payload['compare_summary'] = $this->buildSummary($tenantId, $branchId, $compareFrom, $compareTo . ' 23:59:59');
            $payload['compare_by_day']  = $this->buildByDay($tenantId, $branchId, $compareFrom, $compareTo . ' 23:59:59');
        }

        return response()->json($payload);
    }

    public function salesExport(Request $request): Response|\Symfony\Component\HttpFoundation\Response
    {
        $user     = $request->user();
        $tenantId = $user->tenant_id;

        $request->validate([
            'branch_id'    => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'         => ['required', 'date'],
            'to'           => ['required', 'date', 'after_or_equal:from'],
            'compare_from' => ['nullable', 'date'],
            'compare_to'   => ['nullable', 'date', 'after_or_equal:compare_from'],
            'format'       => ['required', Rule::in(['csv', 'pdf'])],
        ]);

        $branchId = (string) BranchAccess::resolveListBranchId($user, $request->query('branch_id'));
        $from     = $request->query('from');
        $toDate   = $request->query('to');
        $to       = $toDate . ' 23:59:59';

        $data = [
            'summary'           => $this->buildSummary($tenantId, $branchId, $from, $to),
            'by_day'            => $this->buildByDay($tenantId, $branchId, $from, $to),
            'top_items'         => $this->buildTopItems($tenantId, $branchId, $from, $to),
            'top_categories'    => $this->buildTopCategories($tenantId, $branchId, $from, $to),
            'by_payment_method' => $this->buildByPaymentMethod($tenantId, $branchId, $from, $to),
            'by_source'         => $this->buildBySource($tenantId, $branchId, $from, $to),
        ];

        $compareFrom = $request->query('compare_from');
        $compareTo   = $request->query('compare_to');
        if ($compareFrom && $compareTo) {
            $data['compare_summary'] = $this->buildSummary($tenantId, $branchId, $compareFrom, $compareTo . ' 23:59:59');
            $data['compare_by_day']  = $this->buildByDay($tenantId, $branchId, $compareFrom, $compareTo . ' 23:59:59');
        }

        $branchName = DB::table('branches')->where('id', $branchId)->value('name') ?? 'Branch';
        $base = 'sales-report-' . preg_replace('/[^a-z0-9]+/i', '-', $branchName) . '-' . $from . '-' . $toDate;

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($data, $branchName, $from, $toDate) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Sales Report']);
                fputcsv($out, ['Branch', $branchName]);
                fputcsv($out, ['Period', "{$from} to {$toDate}"]);
                fputcsv($out, []);

                fputcsv($out, ['Summary']);
                fputcsv($out, ['Metric', 'Value']);
                fputcsv($out, ['Gross Sales', $data['summary']['gross_sales']]);
                fputcsv($out, ['Net Sales', $data['summary']['net_sales']]);
                fputcsv($out, ['Orders', $data['summary']['order_count']]);
                fputcsv($out, ['Average Order Value', $data['summary']['aov']]);
                fputcsv($out, ['Discounts', $data['summary']['total_discounts']]);
                fputcsv($out, ['Tax Collected', $data['summary']['total_tax']]);
                fputcsv($out, ['Refunds', $data['summary']['total_refunds']]);
                fputcsv($out, ['Refund Rate (%)', $data['summary']['refund_rate']]);
                fputcsv($out, []);

                fputcsv($out, ['Daily Revenue']);
                fputcsv($out, ['Date', 'Orders', 'Revenue']);
                foreach ($data['by_day'] as $row) {
                    fputcsv($out, [$row['date'], $row['orders'], $row['revenue']]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Top Items']);
                fputcsv($out, ['Item', 'Quantity', 'Revenue']);
                foreach ($data['top_items'] as $row) {
                    fputcsv($out, [$row['name'], $row['quantity'], $row['revenue']]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Top Categories']);
                fputcsv($out, ['Category', 'Quantity', 'Revenue']);
                foreach ($data['top_categories'] as $row) {
                    fputcsv($out, [$row['name'], $row['quantity'], $row['revenue']]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Payment Methods']);
                fputcsv($out, ['Method', 'Transactions', 'Amount']);
                foreach ($data['by_payment_method'] as $row) {
                    fputcsv($out, [$row['method'], $row['count'], $row['amount']]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Order Source']);
                fputcsv($out, ['Source', 'Orders', 'Revenue']);
                foreach ($data['by_source'] as $row) {
                    fputcsv($out, [$row['source'], $row['count'], $row['revenue']]);
                }
                fclose($out);
            }, $base . '.csv', ['Content-Type' => 'text/csv']);
        }

        $pdf = Pdf::loadView('exports.sales-report', [
            'data' => $data,
            'branchName' => $branchName,
            'from' => $from,
            'to' => $toDate,
        ])->setPaper('a4', 'portrait');

        return $pdf->download($base . '.pdf');
    }

    // ── Private helpers ────────────────────────────────────────────────────

    private function buildSummary(string $tenantId, string $branchId, string $from, string $to): array
    {
        $row = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('
                SUM(subtotal)         AS gross_sales,
                SUM(total_amount)     AS net_sales,
                SUM(tax_amount)       AS total_tax,
                SUM(discount_amount)  AS total_discounts,
                COUNT(*)              AS order_count
            ')
            ->first();

        $orderCount = (int) ($row?->order_count ?? 0);
        $netSales   = (float) ($row?->net_sales ?? 0);

        $refundRow = DB::table('refunds')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('status', 'succeeded')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('SUM(amount) AS total_refunds, COUNT(*) AS refund_count')
            ->first();

        $totalRefunds = (float) ($refundRow?->total_refunds ?? 0);
        $refundCount  = (int) ($refundRow?->refund_count ?? 0);

        return [
            'gross_sales'     => round((float) ($row?->gross_sales ?? 0), 2),
            'net_sales'       => round($netSales, 2),
            'total_tax'       => round((float) ($row?->total_tax ?? 0), 2),
            'total_discounts' => round((float) ($row?->total_discounts ?? 0), 2),
            'total_refunds'   => round($totalRefunds, 2),
            'refund_count'    => $refundCount,
            'order_count'     => $orderCount,
            'aov'             => $orderCount > 0 ? round($netSales / $orderCount, 2) : 0,
            'refund_rate'     => $orderCount > 0 ? round(($refundCount / $orderCount) * 100, 1) : 0,
        ];
    }

    private function buildByDay(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) AS date, SUM(total_amount) AS revenue, COUNT(*) AS orders')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get()
            ->map(fn ($r) => [
                'date'    => $r->date,
                'revenue' => round((float) $r->revenue, 2),
                'orders'  => (int) $r->orders,
            ])
            ->toArray();
    }

    private function buildTopItems(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('order_items.name, SUM(order_items.quantity) AS quantity, SUM(order_items.line_total) AS revenue')
            ->groupBy('order_items.name')
            ->orderByDesc('revenue')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'name'     => $r->name,
                'quantity' => (int) $r->quantity,
                'revenue'  => round((float) $r->revenue, 2),
            ])
            ->toArray();
    }

    private function buildTopCategories(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->join('menu_categories', 'menu_categories.id', '=', 'menu_items.category_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('menu_categories.name AS category, SUM(order_items.quantity) AS quantity, SUM(order_items.line_total) AS revenue')
            ->groupBy('menu_categories.id', 'menu_categories.name')
            ->orderByDesc('revenue')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'name'     => $r->category,
                'quantity' => (int) $r->quantity,
                'revenue'  => round((float) $r->revenue, 2),
            ])
            ->toArray();
    }

    private function buildByPaymentMethod(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['paid', 'refunded', 'partially_refunded'])
            ->whereBetween('paid_at', [$from, $to])
            ->selectRaw('method, SUM(amount) AS amount, COUNT(*) AS count')
            ->groupBy('method')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($r) => [
                'method' => $r->method,
                'amount' => round((float) $r->amount, 2),
                'count'  => (int) $r->count,
            ])
            ->toArray();
    }

    private function buildBySource(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("
                source,
                SUM(CASE WHEN status NOT IN ('canceled','voided') THEN 1 ELSE 0 END) AS count,
                SUM(CASE WHEN status NOT IN ('canceled','voided') THEN total_amount ELSE 0 END) AS revenue
            ")
            ->groupBy('source')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => [
                'source'  => $r->source,
                'count'   => (int) $r->count,
                'revenue' => round((float) $r->revenue, 2),
            ])
            ->toArray();
    }

    private function buildTaxBreakdown(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('order_taxes')
            ->join('orders', 'orders.id', '=', 'order_taxes.order_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('order_taxes.name, order_taxes.rate, SUM(order_taxes.amount) AS amount')
            ->groupBy('order_taxes.name', 'order_taxes.rate')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($r) => [
                'name'   => $r->name,
                'rate'   => (float) $r->rate,
                'amount' => round((float) $r->amount, 2),
            ])
            ->toArray();
    }

    private function buildVoidCancel(string $tenantId, string $branchId, string $from, string $to): array
    {
        return DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['canceled', 'voided'])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, COUNT(*) AS count, SUM(total_amount) AS lost_revenue')
            ->groupBy('status')
            ->get()
            ->map(fn ($r) => [
                'status'       => $r->status,
                'count'        => (int) $r->count,
                'lost_revenue' => round((float) $r->lost_revenue, 2),
            ])
            ->toArray();
    }

    private function buildModifierRevenue(string $tenantId, string $branchId, string $from, string $to): array
    {
        $base = DB::table('order_item_modifiers')
            ->join('order_items', 'order_items.id', '=', 'order_item_modifiers.order_item_id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('orders.branch_id', $branchId)
            ->whereNotIn('orders.status', ['canceled', 'voided'])
            ->whereBetween('orders.created_at', [$from, $to])
            ->where('order_item_modifiers.price_adjustment', '>', 0);

        $totalRow = (clone $base)
            ->selectRaw('SUM(order_item_modifiers.price_adjustment * order_items.quantity) AS total')
            ->first();

        $topModifiers = (clone $base)
            ->selectRaw('order_item_modifiers.name, SUM(order_items.quantity) AS quantity, SUM(order_item_modifiers.price_adjustment * order_items.quantity) AS revenue')
            ->groupBy('order_item_modifiers.name')
            ->orderByDesc('revenue')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'name'     => $r->name,
                'quantity' => (int) $r->quantity,
                'revenue'  => round((float) $r->revenue, 2),
            ])
            ->toArray();

        return [
            'total_revenue' => round((float) ($totalRow?->total ?? 0), 2),
            'top_modifiers' => $topModifiers,
        ];
    }

    // ── Inventory report ───────────────────────────────────────────────────

    public function inventory(Request $request): JsonResponse
    {
        $user     = $request->user();
        $tenantId = $user->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'      => 'nullable|date',
            'to'        => 'nullable|date',
        ]);

        $branchId = (string) BranchAccess::resolveListBranchId($user, $request->query('branch_id'));

        $lowStockItems = InventoryItem::with(['menuItem', 'catalogItem'])
            ->where('branch_id', $branchId)
            ->where(function ($q) {
                $q->whereColumn('quantity', '<=', 'low_stock_threshold')
                  ->orWhere('quantity', '<=', 0);
            })
            ->orderBy('quantity')
            ->get();

        $from = $request->query('from', now()->subDays(7)->toDateString());
        $to   = ($request->query('to') ?? now()->toDateString()) . ' 23:59:59';

        $usageByItem = StockMovement::with('inventoryItem.catalogItem', 'inventoryItem.menuItem')
            ->where('branch_id', $branchId)
            ->where('type', 'sale')
            ->whereBetween('created_at', [$from, $to])
            ->get()
            ->groupBy('inventory_item_id')
            ->map(function ($movements) {
                $item = $movements->first()->inventoryItem;
                $name = $item?->catalogItem?->name ?? $item?->menuItem?->name ?? 'Unknown';
                return [
                    'name' => $name,
                    'used' => round(abs((float) $movements->sum('quantity_change')), 3),
                    'unit' => $item?->unit ?? 'pc',
                ];
            })
            ->sortByDesc('used')
            ->values();

        return response()->json([
            'low_stock_items' => $lowStockItems,
            'usage_by_item'   => $usageByItem,
        ]);
    }

    public function inventoryExport(Request $request): Response|\Symfony\Component\HttpFoundation\Response
    {
        $user     = $request->user();
        $tenantId = $user->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'      => ['required', 'date'],
            'to'        => ['required', 'date', 'after_or_equal:from'],
            'format'    => ['required', Rule::in(['csv', 'pdf'])],
        ]);

        $branchId = (string) BranchAccess::resolveListBranchId($user, $request->query('branch_id'));
        $fromDate = $request->query('from');
        $toDate   = $request->query('to');
        $to       = $toDate . ' 23:59:59';

        $lowStockItems = InventoryItem::with(['menuItem', 'catalogItem'])
            ->where('branch_id', $branchId)
            ->where(function ($q) {
                $q->whereColumn('quantity', '<=', 'low_stock_threshold')
                    ->orWhere('quantity', '<=', 0);
            })
            ->orderBy('quantity')
            ->get();

        $usageByItem = StockMovement::with('inventoryItem.catalogItem', 'inventoryItem.menuItem')
            ->where('branch_id', $branchId)
            ->where('type', 'sale')
            ->whereBetween('created_at', [$fromDate, $to])
            ->get()
            ->groupBy('inventory_item_id')
            ->map(function ($movements) {
                $item = $movements->first()->inventoryItem;
                $name = $item?->catalogItem?->name ?? $item?->menuItem?->name ?? 'Unknown';
                return [
                    'name' => $name,
                    'used' => round(abs((float) $movements->sum('quantity_change')), 3),
                    'unit' => $item?->unit ?? 'pc',
                ];
            })
            ->sortByDesc('used')
            ->values()
            ->toArray();

        $openingRows = DailyInventorySnapshot::with('inventoryItem.catalogItem', 'inventoryItem.menuItem')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereDate('snapshot_date', $fromDate)
            ->get();

        $closingRows = DailyInventorySnapshot::with('inventoryItem.catalogItem', 'inventoryItem.menuItem')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereDate('snapshot_date', $toDate)
            ->get();

        $openingMap = $openingRows->keyBy('inventory_item_id');
        $closingMap = $closingRows->keyBy('inventory_item_id');
        $allIds = $openingMap->keys()->merge($closingMap->keys())->unique()->values();

        $openingClosing = $allIds->map(function ($itemId) use ($openingMap, $closingMap) {
            $opening = $openingMap->get($itemId);
            $closing = $closingMap->get($itemId);
            $item = $closing?->inventoryItem ?? $opening?->inventoryItem;
            $name = $item?->catalogItem?->name ?? $item?->menuItem?->name ?? 'Unknown';
            $unit = $item?->unit ?? 'pc';
            $openingQty = round((float) ($opening?->closing_quantity ?? 0), 3);
            $closingQty = round((float) ($closing?->closing_quantity ?? 0), 3);
            $drop = round(max(0, $openingQty - $closingQty), 3);

            return [
                'name' => $name,
                'opening' => $openingQty,
                'closing' => $closingQty,
                'drop' => $drop,
                'unit' => $unit,
            ];
        })->sortByDesc('drop')->values()->toArray();

        $currentStock = $closingRows->map(function ($row) {
            $item = $row->inventoryItem;
            return [
                'name' => $item?->catalogItem?->name ?? $item?->menuItem?->name ?? 'Unknown',
                'quantity' => round((float) $row->closing_quantity, 3),
                'unit' => $item?->unit ?? 'pc',
            ];
        })->sortByDesc('quantity')->values()->toArray();

        $branchName = DB::table('branches')->where('id', $branchId)->value('name') ?? 'Branch';
        $base = 'inventory-report-' . preg_replace('/[^a-z0-9]+/i', '-', $branchName) . '-' . $fromDate . '-' . $toDate;

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($branchName, $fromDate, $toDate, $lowStockItems, $usageByItem, $openingClosing, $currentStock) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Inventory Report']);
                fputcsv($out, ['Branch', $branchName]);
                fputcsv($out, ['Period', "{$fromDate} to {$toDate}"]);
                fputcsv($out, []);

                fputcsv($out, ['Opening vs Closing Stock']);
                fputcsv($out, ['Item', 'Opening Stock', 'Closing Stock', 'Drop / Usage', 'Unit']);
                foreach ($openingClosing as $row) {
                    fputcsv($out, [$row['name'], $row['opening'], $row['closing'], $row['drop'], $row['unit']]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Current Stock Levels']);
                fputcsv($out, ['Item', 'Quantity On Hand', 'Unit']);
                foreach ($currentStock as $row) {
                    fputcsv($out, [$row['name'], $row['quantity'], $row['unit']]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Low Stock & Out of Stock']);
                fputcsv($out, ['Item', 'Current Qty', 'Threshold', 'Unit', 'Status']);
                foreach ($lowStockItems as $item) {
                    $name = $item->catalogItem?->name ?? $item->menuItem?->name ?? 'Item';
                    $status = $item->quantity <= 0 ? 'Out of Stock' : 'Low Stock';
                    fputcsv($out, [$name, $item->quantity, $item->low_stock_threshold, $item->unit, $status]);
                }
                fputcsv($out, []);

                fputcsv($out, ['Stock Usage']);
                fputcsv($out, ['Item', 'Used', 'Unit']);
                foreach ($usageByItem as $row) {
                    fputcsv($out, [$row['name'], $row['used'], $row['unit']]);
                }
                fclose($out);
            }, $base . '.csv', ['Content-Type' => 'text/csv']);
        }

        $pdf = Pdf::loadView('exports.inventory-report', [
            'branchName' => $branchName,
            'from' => $fromDate,
            'to' => $toDate,
            'openingClosing' => $openingClosing,
            'currentStock' => $currentStock,
            'lowStockItems' => $lowStockItems,
            'usageByItem' => $usageByItem,
        ])->setPaper('a4', 'portrait');

        return $pdf->download($base . '.pdf');
    }
}

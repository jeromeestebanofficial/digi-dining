<?php

namespace App\Http\Controllers\Api\V1\Order;

use App\Http\Controllers\Api\V1\Auth\PinController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\CancelOrderRequest;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Requests\Order\UpdateOrderStatusRequest;
use App\Http\Requests\Order\VoidOrderRequest;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\ActiveBranch;
use App\Support\OrderSerializer;
use App\Support\PaidOrderGuard;
use App\Support\SyncConcurrency;
use App\Support\Validation\TenantBranchRules;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));
        $today = now()->toDateString();

        // Single aggregate query — no rows loaded into PHP memory.
        $stats = Order::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->whereDate('created_at', $today)
            ->selectRaw("
                COUNT(*) as total_count,
                SUM(CASE WHEN status NOT IN ('canceled','voided') THEN total_amount ELSE 0 END) as revenue_sum,
                COUNT(CASE WHEN status NOT IN ('canceled','voided') THEN 1 END) as revenue_count,
                COUNT(CASE WHEN status NOT IN ('served','canceled','voided') THEN 1 END) as active_count
            ")
            ->first();

        $orderCount = (int) ($stats->total_count ?? 0);
        $revenueCount = (int) ($stats->revenue_count ?? 0);
        $revenue = round((float) ($stats->revenue_sum ?? 0), 2);
        $activeOrders = (int) ($stats->active_count ?? 0);
        $avgOrderValue = $revenueCount > 0 ? round($revenue / $revenueCount, 2) : 0;

        return response()->json([
            'data' => [
                'today_orders' => $orderCount,
                'today_revenue' => $revenue,
                'active_orders' => $activeOrders,
                'avg_order_value' => $avgOrderValue,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $rules = [
            'branch_id' => TenantBranchRules::branchId($user),
        ];
        if ($request->filled('from') || $request->filled('to')) {
            $rules['from'] = ['required', 'date'];
            $rules['to'] = ['required', 'date', 'after_or_equal:from'];
        }
        $request->validate($rules);

        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $q = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->with(['items.modifiers', 'items.variants'])
            ->orderByDesc('created_at');

        $this->applyOrderListFilters($request, $q);

        $hasDate = $request->filled('from') && $request->filled('to');
        $limit = $hasDate ? 2000 : 200;

        return response()->json([
            'data' => $q->limit($limit)->get()->map(fn (Order $o) => OrderSerializer::toArray($o)),
        ]);
    }

    /**
     * Export orders in the given range (and optional filters) as CSV (Excel-compatible) or PDF.
     */
    public function export(Request $request): Response
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', 'size:36', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'format' => ['required', Rule::in(['csv', 'pdf'])],
            'status' => ['nullable', 'string'],
            'type' => ['nullable', Rule::in(['dine_in', 'takeout'])],
            'q' => ['nullable', 'string', 'max:64'],
            'active' => ['nullable', Rule::in(['0', '1'])],
            'table_id' => ['nullable', 'string', 'max:36'],
        ]);

        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $q = Order::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->with(['items', 'payments'])
            ->orderByDesc('created_at');

        $this->applyOrderListFilters($request, $q);

        $count = (clone $q)->count();
        if ($count > 10000) {
            abort(422, 'Too many orders for one export. Narrow the date range or filters.');
        }

        $orders = $q->get();
        $rows = $this->orderExportRows($orders);
        $grandTotal = round((float) $orders->sum(fn (Order $o) => (float) $o->total_amount), 2);

        $branch = Branch::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $branchId)
            ->first(['name']);
        $branchName = $branch?->name ?? 'Branch';

        $from = (string) $request->query('from');
        $to = (string) $request->query('to');
        $filterNote = $this->exportFilterNote($request);

        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $branchName) ?? 'branch';
        $base = "orders-{$slug}-{$from}-{$to}";

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($rows, $grandTotal): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['Order #', 'Placed', 'Type', 'Status', 'Source', 'Items', 'Total', 'Payment']);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row['order_number'],
                        $row['placed_at'],
                        str_replace('_', ' ', $row['type']),
                        $row['status'],
                        $row['source'],
                        $row['items_summary'],
                        $row['total'],
                        $row['payment_status'],
                    ]);
                }
                fputcsv($out, ['TOTAL', '', '', '', '', '', number_format($grandTotal, 2, '.', ''), '']);
                fclose($out);
            }, $base.'.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        $pdf = Pdf::loadView('exports.orders-list', [
            'branchName' => $branchName,
            'from' => $from,
            'to' => $to,
            'filterNote' => $filterNote,
            'rows' => $rows,
            'grandTotal' => $grandTotal,
        ])->setPaper('a4', 'landscape');

        return $pdf->download($base.'.pdf');
    }

    /**
     * @param  Builder<Order>  $q
     */
    private function applyOrderListFilters(Request $request, Builder $q): void
    {
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        if ($type = $request->query('type')) {
            $q->where('type', $type);
        }

        if ($tableId = $request->query('table_id')) {
            $q->where('table_id', $tableId);
        }

        if ($request->query('active') === '1') {
            $q->whereNotIn('status', ['served', 'canceled', 'voided']);
        }

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $q->where('order_number', 'like', '%'.$search.'%');
        }

        if ($request->filled('from') && $request->filled('to')) {
            $from = (string) $request->query('from');
            $to = (string) $request->query('to');
            $q->whereBetween('created_at', [$from, $to.' 23:59:59']);
        }
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<int, array<string, string>>
     */
    private function orderExportRows(Collection $orders): array
    {
        return $orders->map(function (Order $o): array {
            $paid = (float) $o->payments->where('status', 'paid')->sum('amount');
            $total = (float) $o->total_amount;
            $paymentStatus = 'unpaid';
            if ($paid >= $total - 0.009 && $total > 0) {
                $paymentStatus = 'paid';
            } elseif ($paid > 0.009) {
                $paymentStatus = 'partial';
            }
            if ($o->payments->contains('status', 'pending')) {
                $paymentStatus = 'pending';
            }

            $itemsSummary = $o->items->map(fn ($i) => $i->quantity.'× '.$i->name)->implode('; ');

            return [
                'order_number' => $o->order_number,
                'placed_at' => $o->created_at?->format('Y-m-d H:i') ?? '',
                'type' => $o->type,
                'status' => $o->status,
                'source' => $o->source,
                'items_summary' => $itemsSummary,
                'total' => number_format($total, 2, '.', ''),
                'payment_status' => $paymentStatus,
            ];
        })->all();
    }

    private function exportFilterNote(Request $request): string
    {
        $parts = [];
        if ($request->filled('status')) {
            $parts[] = 'status: '.$request->query('status');
        }
        if ($request->filled('type')) {
            $parts[] = 'type: '.$request->query('type');
        }
        if (trim((string) $request->query('q', '')) !== '') {
            $parts[] = 'search: '.$request->query('q');
        }
        if ($request->query('active') === '1') {
            $parts[] = 'active only';
        }

        return implode(' · ', $parts);
    }

    /**
     * Resolve a single order by human-readable order_number for POS (e.g. pay-at-counter guest ticket).
     */
    public function lookup(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'branch_id' => TenantBranchRules::branchId($user),
            'order_number' => ['required', 'string', 'max:64'],
        ]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $raw = (string) $request->query('order_number');
        $normalized = ltrim(trim($raw), '#');
        $normalized = preg_replace('/\s+/u', '', $normalized) ?? $normalized;
        $normalized = str_replace(["\u{2013}", "\u{2014}"], '-', $normalized);
        if (preg_match('/(\d{8})-(\d{4})/', $normalized, $m)) {
            $normalized = $m[1].'-'.$m[2];
        }

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->where('order_number', $normalized)
            ->first();

        if ($order === null) {
            return response()->json([
                'message' => 'No order found with that number for this branch.',
            ], 404);
        }

        $order->load(['items.modifiers', 'items.variants', 'latestPayment', 'discount', 'taxes', 'table']);

        return response()->json([
            'data' => OrderSerializer::toArray($order),
        ]);
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        try {
            [$order, $created] = $this->orders->createOrder(
                $user,
                (string) $user->tenant_id,
                $branchId,
                $request->input('type'),
                'pos',
                $request->input('idempotency_key'),
                $request->input('items'),
                $request->input('table_id'),
                $request->input('note'),
                $request->input('discount_code'),
                $request->input('manual_discount'),
                $request->input('type') === 'takeout',
                null,
                false,
                $request->input('client_uuid'),
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['order' => [$e->getMessage()]]);
        }

        return response()->json([
            'data' => OrderSerializer::toArray($order),
        ], $created ? 201 : 200);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->with(['items.modifiers', 'items.variants'])
            ->findOrFail($id);

        return response()->json(['data' => OrderSerializer::toArray($order)]);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($id);

        // Optimistic concurrency: if the client tells us the version it expected,
        // refuse the write when the server has already moved on (server-wins).
        SyncConcurrency::assertVersion(
            $order,
            SyncConcurrency::expectedVersion($request),
            fn ($o) => OrderSerializer::toArray($o),
        );

        try {
            $order = $this->orders->transitionStatus($order, $request->input('status'), $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['status' => [$e->getMessage()]]);
        }

        return response()->json(['data' => OrderSerializer::toArray($order)]);
    }

    public function cancel(CancelOrderRequest $request, string $id): JsonResponse
    {
        $user = $request->user();

        if ($pinError = PinController::verifyForAction($user, (string) $request->input('pin'))) {
            return response()->json(['message' => $pinError, 'error_code' => 'pin_required'], 403);
        }

        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($id);

        SyncConcurrency::assertVersion(
            $order,
            SyncConcurrency::expectedVersion($request),
            fn ($o) => OrderSerializer::toArray($o),
        );

        // Cancel is forbidden once the order has any captured, un-refunded payment.
        // (Refunds remain online-only via the dedicated endpoint.)
        PaidOrderGuard::assertEditable($order, fn ($o) => OrderSerializer::toArray($o));

        try {
            $order = $this->orders->cancelOrder(
                $order,
                $user,
                (string) $request->input('reason'),
                $request->boolean('mark_as_wasted'),
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['order' => [$e->getMessage()]]);
        }

        AuditLog::record('orders.cancel.pin_verified', 'orders', $id, null, [
            'user_id' => $user->id,
            'mark_as_wasted' => $request->boolean('mark_as_wasted'),
        ]);

        return response()->json(['data' => OrderSerializer::toArray($order)]);
    }

    public function void(VoidOrderRequest $request, string $id): JsonResponse
    {
        $user = $request->user();

        if ($pinError = PinController::verifyForAction($user, (string) $request->input('pin'))) {
            return response()->json(['message' => $pinError, 'error_code' => 'pin_required'], 403);
        }

        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($id);

        SyncConcurrency::assertVersion(
            $order,
            SyncConcurrency::expectedVersion($request),
            fn ($o) => OrderSerializer::toArray($o),
        );

        try {
            $order = $this->orders->voidOrder(
                $order,
                $user,
                (string) $request->input('reason'),
                $request->boolean('mark_as_wasted'),
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['order' => [$e->getMessage()]]);
        }

        AuditLog::record('orders.void.pin_verified', 'orders', $id, null, [
            'user_id' => $user->id,
            'mark_as_wasted' => $request->boolean('mark_as_wasted'),
        ]);

        return response()->json(['data' => OrderSerializer::toArray($order)]);
    }
}

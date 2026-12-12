<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\InventoryAnalyticsService;
use App\Services\InventoryService;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function __construct(
        private InventoryService $service,
        private InventoryAnalyticsService $analyticsService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->service->list(
            $request->user(),
            $request->query('branch_id'),
            $request->query('filter'),
            $request->query('search'),
            (int) $request->query('per_page', 25),
        );

        return response()->json($items);
    }

    public function stats(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->stats($request->user(), $request->query('branch_id')),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'menu_item_id'        => ['nullable', 'string', Rule::exists('menu_items', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at')],
            'catalog_item_id'     => ['nullable', 'string', Rule::exists('inventory_catalog', 'id')->where('tenant_id', $tenantId)],
            'branch_id'           => ['nullable', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'quantity'            => 'nullable|numeric|min:0',
            'unit'                => 'required|string|max:20',
            'low_stock_threshold' => 'nullable|numeric|min:0',
            'reorder_point'       => 'nullable|numeric|min:0',
            'yield_percentage'    => 'nullable|numeric|min:0|max:100',
            'portion_size'        => 'nullable|numeric|min:0',
            'portion_unit'        => 'nullable|string|max:20',
            'best_before_date'    => 'nullable|date',
            'prep_date'           => 'nullable|date',
            'batch_number'        => 'nullable|string|max:100',
        ]);

        $item = $this->service->initItem($request->user(), $request->all());

        return response()->json(['message' => 'Inventory item created.', 'data' => $item], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'low_stock_threshold' => 'nullable|numeric|min:0',
            'reorder_point'       => 'nullable|numeric|min:0',
            'yield_percentage'    => 'nullable|numeric|min:0|max:100',
            'portion_size'        => 'nullable|numeric|min:0',
            'portion_unit'        => 'nullable|string|max:20',
            'best_before_date'    => 'nullable|date',
            'prep_date'           => 'nullable|date',
            'batch_number'        => 'nullable|string|max:100',
            'unit'                => 'nullable|string|max:20',
        ]);

        $item = $this->service->updateItem($request->user(), $id, $request->only([
            'low_stock_threshold', 'reorder_point', 'yield_percentage',
            'portion_size', 'portion_unit', 'best_before_date', 'prep_date',
            'batch_number', 'unit',
        ]));

        return response()->json(['message' => 'Updated.', 'data' => $item]);
    }

    public function adjust(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'delta'  => 'required|numeric',
            'note'   => 'nullable|string|max:500',
            'lot_id' => 'nullable|string|exists:inventory_lots,id',
        ]);

        $movement = $this->service->adjust(
            $request->user(),
            $id,
            (float) $request->delta,
            $request->note,
            $request->input('lot_id'),
        );

        return response()->json(['message' => 'Stock adjusted.', 'data' => $movement]);
    }

    public function restock(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'qty'              => 'required|numeric|min:0.001',
            'note'             => 'nullable|string|max:500',
            'batch_number'     => 'nullable|string|max:100',
            'received_at'      => 'nullable|date',
            'prep_date'        => 'nullable|date',
            'best_before_date' => 'nullable|date',
            'lot_id'           => 'nullable|string|exists:inventory_lots,id',
        ]);

        $movement = $this->service->restock(
            $request->user(),
            $id,
            (float) $request->qty,
            $request->note,
            $request->only(['batch_number', 'received_at', 'prep_date', 'best_before_date', 'lot_id']),
        );

        return response()->json(['message' => 'Restocked.', 'data' => $movement]);
    }

    /* ──────────────────────────── Lot endpoints ──────────────────────────── */

    public function lots(Request $request, string $id): JsonResponse
    {
        return response()->json([
            'data' => $this->service->listLots($request->user(), $id),
        ]);
    }

    public function storeLot(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'quantity'         => 'required|numeric|min:0.001',
            'batch_number'     => 'nullable|string|max:100',
            'received_at'      => 'nullable|date',
            'prep_date'        => 'nullable|date',
            'best_before_date' => 'nullable|date',
            'note'             => 'nullable|string|max:500',
        ]);

        $lot = $this->service->createLot($request->user(), $id, $request->all());

        return response()->json(['message' => 'Lot created.', 'data' => $lot], 201);
    }

    public function updateLot(Request $request, string $id, string $lotId): JsonResponse
    {
        $request->validate([
            'batch_number'     => 'nullable|string|max:100',
            'received_at'      => 'nullable|date',
            'prep_date'        => 'nullable|date',
            'best_before_date' => 'nullable|date',
            'is_active'        => 'nullable|boolean',
        ]);

        $lot = $this->service->updateLot($request->user(), $lotId, $request->all());

        return response()->json(['message' => 'Lot updated.', 'data' => $lot]);
    }

    public function qrLabelLot(Request $request, string $id, string $lotId): JsonResponse
    {
        return response()->json(['data' => $this->service->qrLabelForLot($request->user(), $lotId)]);
    }

    public function lotMovements(Request $request, string $id, string $lotId): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 20);
        return response()->json($this->service->listLotMovements($request->user(), $lotId, $perPage));
    }

    public function waste(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'qty'    => 'required|numeric|min:0.001',
            'reason' => 'required|string|max:500',
        ]);

        $movement = $this->service->logWaste($request->user(), $id, (float) $request->qty, $request->reason);

        return response()->json(['message' => 'Waste logged.', 'data' => $movement]);
    }

    /**
     * Catalog (single inventory row) or menu dish (BOM) waste logging.
     */
    public function wasteLog(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'           => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'waste_type'          => ['required', 'string', Rule::in(['catalog', 'menu'])],
            'qty'                 => 'required|numeric|min:0.001',
            'reason'              => 'required|string|max:500',
            'inventory_item_id'   => ['required_if:waste_type,catalog', 'nullable', 'string', Rule::exists('inventory_items', 'id')],
            'menu_item_id'        => ['required_if:waste_type,menu', 'nullable', 'string', Rule::exists('menu_items', 'id')->where('tenant_id', $tenantId)],
            'was_cooked'          => 'sometimes|boolean',
        ]);

        $data = $request->only([
            'branch_id', 'waste_type', 'qty', 'reason', 'inventory_item_id', 'menu_item_id', 'was_cooked',
        ]);

        $result = $this->service->logWasteEntry($request->user(), $data);

        return response()->json(['message' => 'Waste logged.', 'data' => $result]);
    }

    public function wasteMovements(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'         => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'inventory_item_id' => 'nullable|string',
            'menu_item_id'      => 'nullable|string',
            'per_page'          => 'nullable|integer|min:1|max:100',
        ]);

        $invId = $request->query('inventory_item_id');
        $menuId = $request->query('menu_item_id');

        if (($invId === null || $invId === '') && ($menuId === null || $menuId === '')) {
            throw ValidationException::withMessages([
                'inventory_item_id' => ['Provide inventory_item_id or menu_item_id.'],
            ]);
        }

        if ($invId && $menuId) {
            throw ValidationException::withMessages([
                'inventory_item_id' => ['Provide only one of inventory_item_id or menu_item_id.'],
            ]);
        }

        return response()->json(
            $this->service->listWasteMovements(
                $request->user(),
                (string) $request->branch_id,
                $invId ? (string) $invId : null,
                $menuId ? (string) $menuId : null,
                (int) $request->query('per_page', 20),
            )
        );
    }

    public function count(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'counted' => 'required|numeric|min:0',
        ]);

        $result = $this->service->physicalCount($request->user(), $id, (float) $request->counted);

        return response()->json(['data' => $result]);
    }

    public function bulkCount(Request $request): JsonResponse
    {
        $request->validate([
            'counts'            => 'required|array|min:1',
            'counts.*.id'       => 'required|string|exists:inventory_items,id',
            'counts.*.counted'  => 'required|numeric|min:0',
        ]);

        $results = $this->service->bulkCount($request->user(), $request->counts);

        return response()->json(['data' => $results]);
    }

    public function movements(Request $request, string $id): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 20);
        return response()->json($this->service->listMovements($request->user(), $id, $perPage));
    }

    public function alerts(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->activeAlerts($request->user(), $request->query('branch_id')),
        ]);
    }

    public function resolveAlert(Request $request, string $id): JsonResponse
    {
        $alert = $this->service->resolveAlert($request->user(), $id);
        return response()->json(['message' => 'Alert resolved.', 'data' => $alert]);
    }

    public function varianceReport(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'date'      => 'required|date',
        ]);

        return response()->json([
            'data' => $this->service->varianceReport($request->user(), $request->branch_id, $request->date),
        ]);
    }

    public function expiryReport(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'days'      => 'nullable|integer|min:1|max:90',
        ]);

        return response()->json([
            'data' => $this->service->expiryReport($request->user(), $request->branch_id, (int) ($request->days ?? 7)),
        ]);
    }

    public function expiringLots(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'days'      => 'nullable|integer|min:1|max:90',
        ]);

        return response()->json([
            'data' => $this->service->expiringLots($request->user(), $request->branch_id, (int) ($request->days ?? 7)),
        ]);
    }

    public function wasteAnalytics(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'      => 'nullable|date',
            'to'        => 'nullable|date',
        ]);

        return response()->json([
            'data' => $this->service->wasteAnalytics($request->user(), $request->branch_id, $request->from, $request->to),
        ]);
    }

    public function qrLabel(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->qrLabelData($request->user(), $id)]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $request->validate([
            'items'              => 'required|array|min:1',
            'items.*.id'         => 'required|string|exists:inventory_items,id',
            'items.*.sort_order' => 'required|integer|min:0',
        ]);

        $this->service->reorderItems($request->user(), $request->items);

        return response()->json(['message' => 'Items reordered.']);
    }

    public function snapshot(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'date'      => 'required|date',
        ]);

        return response()->json([
            'data' => $this->service->getSnapshot($request->user(), $request->branch_id, $request->date),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'branch_id'   => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'from'        => 'required|date',
            'to'          => 'required|date|after_or_equal:from',
            'granularity' => 'nullable|string|in:day,week,month',
        ]);

        $branchId = (string) BranchAccess::resolveListBranchId($request->user(), $validated['branch_id']);

        return response()->json([
            'data' => $this->analyticsService->analytics(
                $request->user(),
                $branchId,
                $validated['from'],
                $validated['to'],
                $validated['granularity'] ?? 'day',
            ),
        ]);
    }

    public function wasteForecast(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'branch_id'    => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'lookback_days' => 'nullable|integer|min:1|max:90',
        ]);

        $branchId = (string) BranchAccess::resolveListBranchId($request->user(), $request->query('branch_id'));

        return response()->json([
            'data' => $this->analyticsService->wasteForecast(
                $request->user(),
                $branchId,
                (int) ($request->lookback_days ?? 14),
            ),
        ]);
    }
}

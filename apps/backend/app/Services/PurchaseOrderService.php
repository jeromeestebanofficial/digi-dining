<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Mail\PurchaseOrderSupplierMail;
use App\Models\DeliveryDiscrepancy;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Recipe;
use App\Models\Supplier;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    public function __construct(
        private InventoryService $inventoryService,
        private CatalogService $catalogService,
    ) {}

    public function list(User $actor, ?string $requestedBranchId = null, ?string $status = null, int $perPage = 25): LengthAwarePaginator
    {
        $branchId = BranchAccess::resolveListBranchId($actor, $requestedBranchId);

        $query = PurchaseOrder::with(['supplier', 'lines.catalogItem'])
            ->where('tenant_id', $actor->tenant_id)
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', $branchId))
            ->when($status, function ($q) use ($status) {
                $s = $status === 'sent' ? 'submitted' : $status;
                $q->where('status', $s);
            });

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    public function show(User $actor, string $id): PurchaseOrder
    {
        $po = PurchaseOrder::with(['supplier', 'branch', 'lines.catalogItem'])->findOrFail($id);

        if ((string) $po->tenant_id !== (string) $actor->tenant_id) {
            abort(404);
        }

        BranchAccess::assertResourceBranch($actor, $po->branch_id);

        return $po;
    }

    public function create(User $actor, array $data): PurchaseOrder
    {
        BranchAccess::assertResourceBranch($actor, (string) $data['branch_id']);

        return DB::transaction(function () use ($actor, $data) {
            $po = PurchaseOrder::create([
                'tenant_id'              => $actor->tenant_id,
                'branch_id'              => $data['branch_id'],
                'po_number'              => $this->nextPoNumber($actor->tenant_id),
                'supplier_id'            => $data['supplier_id'] ?? null,
                'supplier_invoice_ref'   => $data['supplier_invoice_ref'] ?? null,
                'status'                 => 'draft',
                'order_date'             => $data['order_date'] ?? now()->toDateString(),
                'expected_date'          => $data['expected_date'] ?? null,
                'notes'                  => $data['notes'] ?? null,
                'tax_exempt'             => (bool) ($data['tax_exempt'] ?? false),
            ]);

            if (!empty($data['lines'])) {
                foreach ($data['lines'] as $line) {
                    $qty = (float) ($line['quantity'] ?? 0);
                    $unitCost = (float) ($line['unit_cost'] ?? 0);
                    $totalCost = round($qty * $unitCost, 2);
                    PurchaseOrderLine::create([
                        'purchase_order_id' => $po->id,
                        'catalog_item_id'   => $line['catalog_item_id'],
                        'quantity'          => $qty,
                        'unit'              => $line['unit'],
                        'unit_cost'         => $unitCost,
                        'total_cost'        => $totalCost,
                        'is_taxable'        => (bool) ($line['is_taxable'] ?? true),
                    ]);
                }
                $this->applyFinancialTotals($po->fresh(['lines', 'supplier']));
            }

            return $po->load(['supplier', 'lines.catalogItem']);
        });
    }

    /**
     * Subtotal, tax (from supplier default tax rate on taxable lines), grand total.
     */
    public function applyFinancialTotals(PurchaseOrder $po): void
    {
        $po->loadMissing(['lines', 'supplier']);
        $subtotal = round((float) $po->lines->sum('total_cost'), 2);

        $taxAmount = 0.0;
        if (!$po->tax_exempt && $po->supplier_id) {
            $rate = (float) ($po->supplier?->default_tax_rate ?? 0);
            if ($rate > 0) {
                $taxable = $po->lines->filter(fn ($l) => $l->is_taxable)->sum('total_cost');
                $taxAmount = round(((float) $taxable) * ($rate / 100), 2);
            }
        }

        $po->update([
            'subtotal'     => $subtotal,
            'tax_amount'   => $taxAmount,
            'total_amount' => round($subtotal + $taxAmount, 2),
        ]);
    }

    public function updateStatus(User $actor, string $id, string $newStatus): PurchaseOrder
    {
        $po = PurchaseOrder::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $po->branch_id);

        if ($newStatus === 'sent') {
            $newStatus = 'submitted';
        }

        $po->update(['status' => $newStatus]);

        return $po->fresh()->load(['supplier', 'lines.catalogItem']);
    }

    /**
     * Update a draft PO (e.g. assign supplier before sending email).
     */
    public function updateDraft(User $actor, string $id, array $data): PurchaseOrder
    {
        $po = PurchaseOrder::where('tenant_id', $actor->tenant_id)->findOrFail($id);

        BranchAccess::assertResourceBranch($actor, $po->branch_id);

        if ($po->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Only draft purchase orders can be updated.',
            ]);
        }

        if (! array_key_exists('supplier_id', $data)) {
            return $po->fresh()->load(['supplier', 'lines.catalogItem']);
        }

        $sid = $data['supplier_id'];
        if ($sid === null || $sid === '') {
            $po->update(['supplier_id' => null]);
        } else {
            $ok = Supplier::where('tenant_id', $actor->tenant_id)
                ->where('id', $sid)
                ->whereNull('deleted_at')
                ->exists();
            if (! $ok) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'The selected supplier is invalid.',
                ]);
            }
            $po->update(['supplier_id' => $sid]);
        }

        $po = $po->fresh(['lines', 'supplier']);
        $this->applyFinancialTotals($po);

        return $po->fresh()->load(['supplier', 'lines.catalogItem']);
    }

    /**
     * Email the PO to the supplier and mark the order as sent (submitted).
     *
     * @return array{order: PurchaseOrder, sent_to: string}
     */
    public function notifySupplierByEmail(User $actor, string $id): array
    {
        $po = PurchaseOrder::with(['supplier', 'lines.catalogItem', 'branch'])
            ->where('tenant_id', $actor->tenant_id)
            ->findOrFail($id);

        BranchAccess::assertResourceBranch($actor, $po->branch_id);

        if ($po->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Only draft orders can be emailed to the supplier.',
            ]);
        }

        if (! $po->supplier_id) {
            throw ValidationException::withMessages([
                'supplier' => 'Assign a supplier to this purchase order before sending.',
            ]);
        }

        $email = trim((string) ($po->supplier?->email ?? ''));
        if ($email === '') {
            throw ValidationException::withMessages([
                'supplier' => 'Set a supplier email on the supplier record before sending.',
            ]);
        }

        Mail::to($email)->send(new PurchaseOrderSupplierMail($po));

        $order = $this->updateStatus($actor, $id, 'submitted');

        return [
            'order'   => $order,
            'sent_to' => $email,
        ];
    }

    /**
     * Receive goods: only good_received_qty restocks inventory; damaged/rejected/short go to delivery_discrepancies.
     * Updates PO totals to payable amount based on received good quantities.
     */
    public function receive(User $actor, string $id, array $receivedLines = []): PurchaseOrder
    {
        $po = PurchaseOrder::with(['lines.catalogItem', 'supplier'])
            ->where('tenant_id', $actor->tenant_id)
            ->findOrFail($id);

        BranchAccess::assertResourceBranch($actor, $po->branch_id);

        if ($po->status !== 'submitted') {
            throw ValidationException::withMessages([
                'status' => 'Receiving is only allowed after the PO has been sent (use Send on a draft first).',
            ]);
        }

        return DB::transaction(function () use ($actor, $po, $receivedLines) {
            DeliveryDiscrepancy::where('purchase_order_id', $po->id)->delete();

            $allLinesFullyAccounted = true;
            /** @var array<string, float> $purchaseStockMemory catalog_item_id => on-hand in purchase units before this PO's remaining lines */
            $purchaseStockMemory = [];

            foreach ($po->lines as $line) {
                $entry = collect($receivedLines)->firstWhere('line_id', $line->id);
                $ordered = (float) $line->quantity;
                $good = (float) ($entry['good_received_qty'] ?? $entry['received_qty'] ?? $ordered);
                $damaged = (float) ($entry['damaged_qty'] ?? 0);
                $rejected = (float) ($entry['rejected_qty'] ?? 0);

                if ($good < 0 || $damaged < 0 || $rejected < 0) {
                    throw ValidationException::withMessages(['lines' => 'Quantities cannot be negative.']);
                }

                $accounted = $good + $damaged + $rejected;
                if ($accounted - $ordered > 0.0001) {
                    throw ValidationException::withMessages([
                        'lines' => 'Received quantities cannot exceed ordered quantity for ' . ($line->catalogItem?->name ?? 'line') . '.',
                    ]);
                }

                $short = max(0, $ordered - $accounted);
                if ($short > 0.0001) {
                    DeliveryDiscrepancy::create([
                        'tenant_id'               => $actor->tenant_id,
                        'purchase_order_id'       => $po->id,
                        'purchase_order_line_id'    => $line->id,
                        'catalog_item_id'         => $line->catalog_item_id,
                        'discrepancy_type'        => 'short',
                        'quantity'                => round($short, 3),
                        'notes'                   => $entry['notes'] ?? null,
                    ]);
                }
                if ($damaged > 0.0001) {
                    DeliveryDiscrepancy::create([
                        'tenant_id'               => $actor->tenant_id,
                        'purchase_order_id'       => $po->id,
                        'purchase_order_line_id'    => $line->id,
                        'catalog_item_id'         => $line->catalog_item_id,
                        'discrepancy_type'        => 'damaged',
                        'quantity'                => round($damaged, 3),
                        'notes'                   => $entry['notes'] ?? null,
                    ]);
                }
                if ($rejected > 0.0001) {
                    DeliveryDiscrepancy::create([
                        'tenant_id'               => $actor->tenant_id,
                        'purchase_order_id'       => $po->id,
                        'purchase_order_line_id'    => $line->id,
                        'catalog_item_id'         => $line->catalog_item_id,
                        'discrepancy_type'        => 'rejected',
                        'quantity'                => round($rejected, 3),
                        'notes'                   => $entry['notes'] ?? null,
                    ]);
                }

                $line->update(['received_qty' => round($good, 3)]);

                if (abs($accounted - $ordered) > 0.0001) {
                    $allLinesFullyAccounted = false;
                }

                if ($good <= 0) {
                    continue;
                }

                $catalog = $line->catalogItem;
                if (!$catalog) {
                    continue;
                }

                $invItem = InventoryItem::where('branch_id', $po->branch_id)
                    ->where('catalog_item_id', $line->catalog_item_id)
                    ->first();

                if (!$invItem) {
                    continue;
                }

                $restockQty = $this->convertLineQtyToInventoryUnits($catalog, $line->unit, (string) $invItem->unit, $good);

                if ($restockQty <= 0) {
                    continue;
                }

                $cid = $line->catalog_item_id;
                if (!array_key_exists($cid, $purchaseStockMemory)) {
                    $purchaseStockMemory[$cid] = $this->totalPurchaseUnitsOnHandBeforeReceipt($catalog);
                }
                $this->blendCatalogPurchaseCost(
                    $catalog,
                    $good,
                    (float) $line->unit_cost,
                    $purchaseStockMemory[$cid]
                );
                $purchaseStockMemory[$cid] += $good;

                $this->inventoryService->restock(
                    $actor,
                    $invItem->id,
                    $restockQty,
                    $po->po_number ? "PO {$po->po_number}" : "PO {$po->id}",
                    [
                        'batch_number'     => $entry['batch_number'] ?? null,
                        'received_at'      => now()->toDateString(),
                        'prep_date'        => $entry['prep_date'] ?? null,
                        'best_before_date' => $entry['best_before_date'] ?? null,
                    ]
                );
            }

            $po->refresh()->load('lines');

            $payableSubtotal = round(
                (float) $po->lines->sum(fn ($l) => (float) $l->received_qty * (float) $l->unit_cost),
                2
            );
            $taxAmount = 0.0;
            if (!$po->tax_exempt && $po->supplier_id) {
                $rate = (float) ($po->supplier?->default_tax_rate ?? 0);
                if ($rate > 0) {
                    $taxable = $po->lines->filter(fn ($l) => $l->is_taxable)->sum(
                        fn ($l) => (float) $l->received_qty * (float) $l->unit_cost
                    );
                    $taxAmount = round($taxable * ($rate / 100), 2);
                }
            }

            $po->update([
                'subtotal'      => $payableSubtotal,
                'tax_amount'    => $taxAmount,
                'total_amount'  => round($payableSubtotal + $taxAmount, 2),
                'status'        => $allLinesFullyAccounted ? 'received' : 'partial',
                'received_date' => now()->toDateString(),
            ]);

            return $po->fresh()->load(['supplier', 'lines.catalogItem']);
        });
    }

    /**
     * PO line qty is in purchase/catalog line unit; inventory is in usage unit.
     */
    private function convertLineQtyToInventoryUnits(
        CatalogItem $catalog,
        string $lineUnit,
        string $inventoryUnitString,
        float $qtyLineUnit,
    ): float {
        if ($qtyLineUnit <= 0) {
            return 0.0;
        }

        $tenantId = $catalog->tenant_id;

        $converted = $this->catalogService->convert(
            $tenantId,
            $lineUnit,
            $inventoryUnitString,
            $qtyLineUnit,
            $catalog->id
        );

        if ($converted !== null) {
            return round($converted, 3);
        }

        if ($lineUnit === $inventoryUnitString) {
            return round($qtyLineUnit, 3);
        }

        $pu = $catalog->purchase_unit;
        $uu = $catalog->usage_unit;
        if ($pu && $uu && $lineUnit === $pu) {
            $c = $this->catalogService->convert($tenantId, $pu, $uu, $qtyLineUnit, $catalog->id);
            if ($c !== null) {
                return round($c, 3);
            }
        }

        return round($qtyLineUnit, 3);
    }

    private function blendCatalogPurchaseCost(
        CatalogItem $catalog,
        float $qtyPurchaseLine,
        float $unitCostPurchase,
        float $onHandPurchaseUnits,
    ): void {
        if ($qtyPurchaseLine <= 0 || $unitCostPurchase < 0) {
            return;
        }

        $old = (float) ($catalog->cost_per_purchase_unit ?? 0);
        $den = $onHandPurchaseUnits + $qtyPurchaseLine;
        if ($den <= 0) {
            return;
        }
        $newCost = (($old * $onHandPurchaseUnits) + ($unitCostPurchase * $qtyPurchaseLine)) / $den;
        $catalog->update(['cost_per_purchase_unit' => round($newCost, 4)]);
    }

    /**
     * Approximate total on-hand for this catalog item in purchase units (all branches), before current receipt posting.
     */
    private function totalPurchaseUnitsOnHandBeforeReceipt(CatalogItem $catalog): float
    {
        $tenantId = $catalog->tenant_id;
        if (!$tenantId) {
            return 0.0;
        }

        $items = InventoryItem::where('tenant_id', $tenantId)
            ->where('catalog_item_id', $catalog->id)
            ->get();

        $purchaseUnit = $catalog->purchase_unit ?? $catalog->usage_unit ?? 'unit';
        $sum = 0.0;

        foreach ($items as $inv) {
            $q = (float) $inv->quantity;
            $u = (string) $inv->unit;
            $conv = $this->catalogService->convert($tenantId, $u, $purchaseUnit, $q, $catalog->id);
            if ($conv !== null) {
                $sum += $conv;
            } elseif ($u === $purchaseUnit) {
                $sum += $q;
            }
        }

        return $sum;
    }

    public function suggestedOrders(User $actor, string $branchId): Collection
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        return InventoryItem::with(['catalogItem.supplier', 'menuItem'])
            ->where('branch_id', $branchId)
            ->whereNotNull('reorder_point')
            ->whereColumn('quantity', '<=', 'reorder_point')
            ->get()
            ->map(function ($item) {
                $suggestedQty = $item->reorder_point
                    ? max(0, (float) $item->reorder_point * 2 - (float) $item->quantity)
                    : 0;

                $cat = $item->catalogItem;
                $unitCost = (float) ($cat?->cost_per_purchase_unit ?? 0);

                return [
                    'inventory_item'       => $item,
                    'catalog_item'         => $cat,
                    'has_catalog'          => $cat !== null,
                    /** Explicit for JSON clients (nested catalog cost is easy to miss). */
                    'unit_cost'            => round($unitCost, 4),
                    'current_qty'          => (float) $item->quantity,
                    'reorder_point'        => (float) $item->reorder_point,
                    'suggested_qty'        => round($suggestedQty, 3),
                    'unit'                 => $item->unit,
                    'estimated_line_total' => round($suggestedQty * $unitCost, 2),
                ];
            });
    }

    public function createFromSuggestions(User $actor, string $branchId, ?string $supplierId = null): PurchaseOrder
    {
        $suggestions = $this->suggestedOrders($actor, $branchId);

        if ($suggestions->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'No items below reorder point.']);
        }

        $bucket = [];

        foreach ($suggestions as $s) {
            if ($s['catalog_item'] === null) {
                continue;
            }

            $qty = (float) $s['suggested_qty'];
            if ($qty <= 0.0001) {
                continue;
            }

            $cat = $s['catalog_item'];
            $cid = (string) $cat->id;

            if (! isset($bucket[$cid])) {
                $bucket[$cid] = [
                    'catalog_item_id' => $cid,
                    'quantity'        => 0.0,
                    'unit'            => (string) ($cat->purchase_unit ?? $s['unit']),
                    'unit_cost'       => (float) ($cat->cost_per_purchase_unit ?? 0),
                    'is_taxable'      => true,
                ];
            }

            $bucket[$cid]['quantity'] += $qty;
        }

        $lines = array_values(array_map(function (array $line): array {
            $line['quantity'] = round((float) $line['quantity'], 3);

            return $line;
        }, $bucket));

        if ($lines === []) {
            $skippedNoCatalog = $suggestions->filter(fn ($s) => $s['catalog_item'] === null)->count();

            throw ValidationException::withMessages([
                'items' => $skippedNoCatalog > 0
                    ? 'Cannot create a purchase order: one or more low-stock items are not linked to a catalog item. Link each inventory row to a catalog item in Inventory, then try again.'
                    : 'No suggested order quantities above zero for catalog-linked items.',
            ]);
        }

        return $this->create($actor, [
            'branch_id'   => $branchId,
            'supplier_id' => $supplierId,
            'notes'       => 'Auto-generated from par-level suggestions',
            'lines'       => $lines,
        ]);
    }

    /**
     * Smart Suggest: par-level shortfalls + demand forecast from recent menu sales exploded through recipe BOM.
     * Grouped by catalog supplier_id (vendor). Uses branch inventory reorder_point as par level.
     *
     * @return array{groups: list<array{supplier_id: ?string, supplier: Supplier|null, lines: list<array<string, mixed>>}>, meta: array<string, mixed>}
     */
    public function smartSuggestGrouped(User $actor, string $branchId): array
    {
        BranchAccess::assertResourceBranch($actor, $branchId);
        $tenantId = (string) $actor->tenant_id;
        $salesWindowDays = 21;
        $forecastDays    = 3;

        $parByCatalog = [];
        $inventoryItems = InventoryItem::with(['catalogItem.supplier'])
            ->where('branch_id', $branchId)
            ->whereNotNull('reorder_point')
            ->whereNotNull('catalog_item_id')
            ->whereColumn('quantity', '<=', 'reorder_point')
            ->get();

        foreach ($inventoryItems as $item) {
            $cat = $item->catalogItem;
            if (! $cat) {
                continue;
            }
            $suggestedQty = $item->reorder_point
                ? max(0, (float) $item->reorder_point * 2 - (float) $item->quantity)
                : 0;
            $cid = (string) $cat->id;
            if (! isset($parByCatalog[$cid])) {
                $parByCatalog[$cid] = [
                    'catalog_item'   => $cat,
                    'inventory_item' => $item,
                    'qty_par'        => 0.0,
                    'par_level'      => (float) $item->reorder_point,
                    'current_qty'    => (float) $item->quantity,
                ];
            }
            $parByCatalog[$cid]['qty_par'] += round($suggestedQty, 3);
        }

        $forecastByCatalog = [];

        $orderIds = Order::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['canceled', 'voided', 'cancelled'])
            ->where('created_at', '>=', now()->subDays($salesWindowDays))
            ->pluck('id');

        if ($orderIds->isNotEmpty()) {
            $sold = OrderItem::query()
                ->whereIn('order_id', $orderIds)
                ->whereNotNull('menu_item_id')
                ->selectRaw('menu_item_id, SUM(quantity) as total_qty')
                ->groupBy('menu_item_id')
                ->get()
                ->pluck('total_qty', 'menu_item_id');

            foreach ($sold as $menuId => $totalQty) {
                $avgDaily      = (float) $totalQty / max(1, $salesWindowDays);
                $forecastUnits = $avgDaily * $forecastDays;

                $recipes = Recipe::with(['lines.catalogItem.supplier'])
                    ->where('tenant_id', $tenantId)
                    ->where('menu_item_id', $menuId)
                    ->get();

                foreach ($recipes as $recipe) {
                    $yield = (float) ($recipe->yield_qty ?: 1);
                    if ($yield <= 0) {
                        $yield = 1;
                    }
                    $batches = $forecastUnits / $yield;

                    foreach ($recipe->lines as $line) {
                        $ing = $line->catalogItem;
                        if (! $ing) {
                            continue;
                        }
                        $cid = (string) $ing->id;
                        $lineQty = (float) $line->quantity;
                        $waste     = 1 + ((float) ($line->wastage_pct ?? 0) / 100);
                        $needInLineUnit = $batches * $lineQty * $waste;

                        $purchaseUnit = (string) ($ing->purchase_unit ?? $ing->usage_unit ?? 'unit');
                        $fromUnit     = trim((string) ($line->unit ?: $purchaseUnit));

                        $conv = $this->catalogService->convert($tenantId, $fromUnit, $purchaseUnit, $needInLineUnit, $cid);
                        $needPurchase = $conv;
                        if ($needPurchase === null) {
                            $needPurchase = strcasecmp($fromUnit, $purchaseUnit) === 0
                                ? $needInLineUnit
                                : $needInLineUnit;
                        }

                        $forecastByCatalog[$cid] = ($forecastByCatalog[$cid] ?? 0) + (float) $needPurchase;
                    }
                }
            }
        }

        $catalogIds = array_unique(array_merge(array_keys($parByCatalog), array_keys($forecastByCatalog)));
        $merged     = [];

        foreach ($catalogIds as $cid) {
            $qtyPar = isset($parByCatalog[$cid]) ? (float) $parByCatalog[$cid]['qty_par'] : 0.0;
            $qtyFc  = (float) ($forecastByCatalog[$cid] ?? 0);
            $suggestedQty = max($qtyPar, $qtyFc);
            if ($suggestedQty <= 0.0001) {
                continue;
            }

            $cat = $parByCatalog[$cid]['catalog_item'] ?? CatalogItem::with('supplier')->find($cid);
            if (! $cat) {
                continue;
            }

            $reasons = [];
            if ($qtyPar > 0.0001) {
                $reasons[] = ['code' => 'low_stock', 'label' => 'Low stock'];
            }
            if ($qtyFc > 0.0001) {
                $reasons[] = ['code' => 'forecast', 'label' => 'High demand forecast'];
            }

            $unitCost = (float) ($cat->cost_per_purchase_unit ?? 0);

            $merged[$cid] = [
                'catalog_item'          => $cat,
                'inventory_item'        => $parByCatalog[$cid]['inventory_item'] ?? null,
                'par_level'             => $parByCatalog[$cid]['par_level'] ?? null,
                'current_qty'         => $parByCatalog[$cid]['current_qty'] ?? null,
                'qty_from_par'          => round($qtyPar, 3),
                'qty_from_forecast'     => round($qtyFc, 3),
                'suggested_qty'         => round($suggestedQty, 3),
                'unit_cost'             => round($unitCost, 4),
                'estimated_line_total'  => round($suggestedQty * $unitCost, 2),
                'reasons'               => $reasons,
                'has_catalog'           => true,
            ];
        }

        $groupsMap = [];
        foreach ($merged as $row) {
            /** @var CatalogItem $cat */
            $cat = $row['catalog_item'];
            $sid = $cat->supplier_id ? (string) $cat->supplier_id : null;
            $key = $sid ?? '__none__';
            if (! isset($groupsMap[$key])) {
                $groupsMap[$key] = [
                    'supplier_id' => $sid,
                    'supplier'    => $sid ? (Supplier::find($sid) ?? $cat->supplier) : null,
                    'lines'       => [],
                ];
            }
            $groupsMap[$key]['lines'][] = $row;
        }

        return [
            'groups' => array_values($groupsMap),
            'meta'   => [
                'sales_window_days'     => $salesWindowDays,
                'forecast_horizon_days' => $forecastDays,
                'notes'                   => 'Par uses branch reorder point (below or at par). Forecast averages sales over the window and applies the next 3 days to recipe BOM (conservative max of par vs forecast). Link catalog items to suppliers for vendor grouping.',
            ],
        ];
    }

    /**
     * Create a single PO from Smart Suggest lines for one supplier bucket (or unassigned when supplier_id is null).
     */
    public function createFromSmartSuggest(User $actor, string $branchId, ?string $supplierId): PurchaseOrder
    {
        $data   = $this->smartSuggestGrouped($actor, $branchId);
        $bucket = [];

        foreach ($data['groups'] as $group) {
            $gSid = $group['supplier_id'] ?? null;
            if ((string) ($gSid ?? '') !== (string) ($supplierId ?? '')) {
                continue;
            }
            foreach ($group['lines'] as $row) {
                /** @var CatalogItem $cat */
                $cat = $row['catalog_item'];
                $cid = (string) $cat->id;
                $qty = (float) $row['suggested_qty'];
                if ($qty <= 0.0001) {
                    continue;
                }
                if (! isset($bucket[$cid])) {
                    $bucket[$cid] = [
                        'catalog_item_id' => $cid,
                        'quantity'        => 0.0,
                        'unit'            => (string) ($cat->purchase_unit ?? 'unit'),
                        'unit_cost'       => (float) ($cat->cost_per_purchase_unit ?? 0),
                        'is_taxable'      => true,
                    ];
                }
                $bucket[$cid]['quantity'] += $qty;
            }
        }

        $lines = array_values(array_map(function (array $line): array {
            $line['quantity'] = round((float) $line['quantity'], 3);

            return $line;
        }, $bucket));

        if ($lines === []) {
            throw ValidationException::withMessages([
                'items' => 'No smart-suggest lines for this supplier. Try another vendor or link catalog items to suppliers.',
            ]);
        }

        return $this->create($actor, [
            'branch_id'   => $branchId,
            'supplier_id' => $supplierId ?: null,
            'notes'       => 'Auto-generated from Smart Suggest (par + demand forecast)',
            'lines'       => $lines,
        ]);
    }

    /**
     * Explode menu portion quantities through recipe BOM into catalog purchase units (same UOM rules as Smart Suggest forecast).
     *
     * @param  array<int, array{menu_item_id: string, quantity: float|int, menu_item_variant_id?: string|null}>  $menuRows
     * @return array{merged_lines: list<array<string, mixed>>, menu_explosion: list<array<string, mixed>>, warnings: list<string>}
     */
    public function explodeMenuOrderToPurchaseLines(User $actor, string $branchId, array $menuRows): array
    {
        BranchAccess::assertResourceBranch($actor, $branchId);
        $tenantId = (string) $actor->tenant_id;
        $warnings = [];
        $menuExplosion = [];
        /** @var array<string, array{catalog_item: CatalogItem, quantity: float, unit: string, unit_cost: float, is_taxable: bool}> $mergeMap */
        $mergeMap = [];

        foreach ($menuRows as $row) {
            $menuItemId = (string) ($row['menu_item_id'] ?? '');
            $portionQty = (float) ($row['quantity'] ?? 0);
            $variantId = isset($row['menu_item_variant_id']) && $row['menu_item_variant_id'] !== null && $row['menu_item_variant_id'] !== ''
                ? (string) $row['menu_item_variant_id'] : null;

            if ($menuItemId === '' || $portionQty <= 0) {
                continue;
            }

            $menuItem = MenuItem::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->find($menuItemId);

            if (! $menuItem) {
                $warnings[] = "Menu item {$menuItemId} was not found for this branch.";

                continue;
            }

            $variant = null;
            if ($variantId) {
                $variant = MenuItemVariant::query()
                    ->where('tenant_id', $tenantId)
                    ->where('menu_item_id', $menuItemId)
                    ->where('id', $variantId)
                    ->first();
                if (! $variant) {
                    $warnings[] = "{$menuItem->name}: selected variant was not found.";

                    continue;
                }
            }

            $recipe = Recipe::with(['lines.catalogItem.supplier'])
                ->where('tenant_id', $tenantId)
                ->where('menu_item_id', $menuItemId)
                ->when($variantId, fn ($q) => $q->where('menu_item_variant_id', $variantId), fn ($q) => $q->whereNull('menu_item_variant_id'))
                ->first();

            $usedFallback = false;
            if ((! $recipe || $recipe->lines->isEmpty()) && $variantId) {
                $recipe = Recipe::with(['lines.catalogItem.supplier'])
                    ->where('tenant_id', $tenantId)
                    ->where('menu_item_id', $menuItemId)
                    ->whereNull('menu_item_variant_id')
                    ->first();
                if ($recipe && $recipe->lines->isNotEmpty()) {
                    $usedFallback = true;
                    $warnings[] = "{$menuItem->name}: no BOM for the selected size — using the base recipe instead.";
                }
            }

            if (! $recipe || $recipe->lines->isEmpty()) {
                $warnings[] = "{$menuItem->name}: no recipe (BOM) configured for this menu item.";
                $menuExplosion[] = [
                    'menu_item_id'           => $menuItemId,
                    'menu_item_name'         => $menuItem->name,
                    'portion_qty'            => $portionQty,
                    'menu_item_variant_id'   => $variantId,
                    'variant_label'          => $variant?->name,
                    'catalog_lines'          => [],
                    'recipe_missing'         => true,
                    'used_base_recipe_fallback' => false,
                ];

                continue;
            }

            $yield = (float) ($recipe->yield_qty ?: 1);
            if ($yield <= 0) {
                $yield = 1;
            }
            $batches = $portionQty / $yield;

            $catalogLinesForRow = [];

            foreach ($recipe->lines as $line) {
                $ing = $line->catalogItem;
                if (! $ing) {
                    continue;
                }
                $cid = (string) $ing->id;
                $lineQty = (float) $line->quantity;
                $waste = 1 + ((float) ($line->wastage_pct ?? 0) / 100);
                $needInLineUnit = $batches * $lineQty * $waste;

                $purchaseUnit = (string) ($ing->purchase_unit ?? $ing->usage_unit ?? 'unit');
                $fromUnit = trim((string) ($line->unit ?: $purchaseUnit));

                $conv = $this->catalogService->convert($tenantId, $fromUnit, $purchaseUnit, $needInLineUnit, $cid);
                $needPurchase = $conv;
                if ($needPurchase === null) {
                    $needPurchase = strcasecmp($fromUnit, $purchaseUnit) === 0
                        ? $needInLineUnit
                        : $needInLineUnit;
                }

                $needPurchase = round((float) $needPurchase, 6);

                if (! isset($mergeMap[$cid])) {
                    $mergeMap[$cid] = [
                        'catalog_item' => $ing,
                        'quantity'     => 0.0,
                        'unit'         => $purchaseUnit,
                        'unit_cost'    => (float) ($ing->cost_per_purchase_unit ?? 0),
                        'is_taxable'   => true,
                    ];
                }
                $mergeMap[$cid]['quantity'] += $needPurchase;

                $catalogLinesForRow[] = [
                    'catalog_item_id' => $cid,
                    'catalog_item'    => [
                        'id'            => $ing->id,
                        'name'          => $ing->name,
                        'sku'           => $ing->sku,
                        'purchase_unit' => $ing->purchase_unit,
                        'supplier_id'   => $ing->supplier_id,
                    ],
                    'need_qty_purchase' => $needPurchase,
                    'unit'              => $purchaseUnit,
                    'unit_cost'         => round((float) ($ing->cost_per_purchase_unit ?? 0), 4),
                    'bom_line_quantity' => $lineQty,
                    'bom_line_unit'     => (string) $line->unit,
                    'wastage_pct'       => (float) ($line->wastage_pct ?? 0),
                ];
            }

            $menuExplosion[] = [
                'menu_item_id'               => $menuItemId,
                'menu_item_name'             => $menuItem->name,
                'portion_qty'                => $portionQty,
                'menu_item_variant_id'       => $variantId,
                'variant_label'              => $variant?->name,
                'yield_qty'                  => (float) ($recipe->yield_qty ?: 1),
                'yield_unit'                 => $recipe->yield_unit,
                'used_base_recipe_fallback'  => $usedFallback,
                'catalog_lines'              => $catalogLinesForRow,
                'recipe_missing'             => false,
            ];
        }

        $mergedLines = [];
        foreach ($mergeMap as $cid => $row) {
            /** @var CatalogItem $cat */
            $cat = $row['catalog_item'];
            $mergedLines[] = [
                'catalog_item_id' => $cid,
                'catalog_item'    => [
                    'id'            => $cat->id,
                    'name'          => $cat->name,
                    'sku'           => $cat->sku,
                    'purchase_unit' => $cat->purchase_unit,
                    'supplier_id'   => $cat->supplier_id,
                    'supplier'      => $cat->supplier ? ['id' => $cat->supplier->id, 'name' => $cat->supplier->name] : null,
                ],
                'quantity'        => round((float) $row['quantity'], 3),
                'unit'            => $row['unit'],
                'unit_cost'       => round((float) $row['unit_cost'], 4),
                'is_taxable'      => true,
                'supplier_id'     => $cat->supplier_id ? (string) $cat->supplier_id : null,
            ];
        }

        usort($mergedLines, fn ($a, $b) => strcmp((string) ($a['catalog_item']['name'] ?? ''), (string) ($b['catalog_item']['name'] ?? '')));

        return [
            'merged_lines'   => $mergedLines,
            'menu_explosion' => $menuExplosion,
            'warnings'       => $warnings,
        ];
    }

    /**
     * @param  array<int, array{menu_item_id: string, quantity: float|int, menu_item_variant_id?: string|null}>  $menuRows
     * @return array{purchase_orders: list<PurchaseOrder>, warnings: list<string>}
     */
    public function createDraftPurchaseOrdersFromMenuRows(User $actor, string $branchId, array $menuRows): array
    {
        $data = $this->explodeMenuOrderToPurchaseLines($actor, $branchId, $menuRows);
        $merged = $data['merged_lines'];

        if ($merged === []) {
            throw ValidationException::withMessages([
                'menu_rows' => 'Nothing to order — add menu quantities with configured recipe (BOM) lines.',
            ]);
        }

        $bucket = [];

        foreach ($merged as $line) {
            $cid = (string) $line['catalog_item_id'];
            $supKey = isset($line['supplier_id']) && $line['supplier_id'] !== ''
                ? (string) $line['supplier_id']
                : '__none__';

            if (! isset($bucket[$supKey])) {
                $bucket[$supKey] = [];
            }

            $qty = (float) $line['quantity'];
            if ($qty <= 0.0001) {
                continue;
            }

            if (! isset($bucket[$supKey][$cid])) {
                $bucket[$supKey][$cid] = [
                    'catalog_item_id' => $cid,
                    'quantity'        => 0.0,
                    'unit'            => (string) $line['unit'],
                    'unit_cost'       => (float) $line['unit_cost'],
                    'is_taxable'      => true,
                ];
            }

            $bucket[$supKey][$cid]['quantity'] += $qty;
        }

        $created = [];

        foreach ($bucket as $supKey => $catMap) {
            $lines = array_values(array_map(function (array $line): array {
                $line['quantity'] = round((float) $line['quantity'], 3);

                return $line;
            }, $catMap));

            if ($lines === []) {
                continue;
            }

            $created[] = $this->create($actor, [
                'branch_id'   => $branchId,
                'supplier_id' => $supKey === '__none__' ? null : $supKey,
                'notes'       => 'Menu order (recipe BOM)',
                'lines'       => $lines,
            ]);
        }

        return [
            'purchase_orders' => $created,
            'warnings'        => $data['warnings'],
        ];
    }

    private function nextPoNumber(string $tenantId): string
    {
        $year = (int) now()->format('Y');
        $prefix = 'PO-' . $year . '-';

        $max = (int) PurchaseOrder::where('tenant_id', $tenantId)
            ->where('po_number', 'like', $prefix . '%')
            ->get()
            ->map(function ($po) use ($prefix) {
                $suffix = substr((string) $po->po_number, strlen($prefix));

                return (int) $suffix;
            })
            ->max();

        return $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }
}

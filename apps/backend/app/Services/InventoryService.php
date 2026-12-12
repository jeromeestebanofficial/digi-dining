<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\DailyInventorySnapshot;
use App\Models\InventoryItem;
use App\Models\InventoryLot;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Recipe;
use App\Models\RecipeLine;
use App\Models\StockAlert;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class InventoryService
{
    public function __construct(private readonly CatalogService $catalogService) {}

    /* ──────────────────────────── List / Read ──────────────────────────── */

    public function list(User $actor, ?string $requestedBranchId = null, ?string $filter = null, ?string $search = null, int $perPage = 25): LengthAwarePaginator
    {
        $branchId = BranchAccess::resolveListBranchId($actor, $requestedBranchId);
        $this->ensureCatalogInventoryRowsForBranch($actor, $branchId);

        $query = InventoryItem::with(['menuItem', 'catalogItem'])
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', $branchId));

        if ($filter === 'low_stock') {
            $query->whereColumn('quantity', '<=', 'low_stock_threshold')
                ->where('quantity', '>', 0);
        } elseif ($filter === 'oos') {
            $query->where('quantity', '<=', 0);
        } elseif ($filter === 'expiring') {
            $query->whereNotNull('best_before_date')
                ->where('best_before_date', '<=', now()->addDays(7));
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('menuItem', fn ($sq) => $sq->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"))
                    ->orWhereHas('catalogItem', fn ($sq) => $sq->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"));
            });
        }

        return $query->orderBy('sort_order')->orderBy('created_at', 'desc')->paginate($perPage);
    }

    /**
     * Ensure branch inventory includes tenant catalog items even before first restock.
     */
    private function ensureCatalogInventoryRowsForBranch(User $actor, mixed $branchId): void
    {
        if (! is_string($branchId) || $branchId === '') {
            return;
        }

        $existingCatalogIds = InventoryItem::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->where('branch_id', $branchId)
            ->whereNotNull('catalog_item_id')
            ->pluck('catalog_item_id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->values()
            ->all();

        $missingCatalogItems = CatalogItem::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereNotIn('id', $existingCatalogIds)
            ->get(['id', 'usage_unit', 'purchase_unit']);

        foreach ($missingCatalogItems as $catalogItem) {
            InventoryItem::create([
                'tenant_id' => $actor->tenant_id,
                'branch_id' => $branchId,
                'menu_item_id' => null,
                'catalog_item_id' => $catalogItem->id,
                'quantity' => 0,
                'unit' => $catalogItem->usage_unit ?: ($catalogItem->purchase_unit ?: 'pcs'),
            ]);
        }
    }

    public function show(User $actor, string $id): InventoryItem
    {
        $item = InventoryItem::with(['menuItem', 'catalogItem', 'lots'])->findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        return $item;
    }

    public function stats(User $actor, ?string $requestedBranchId = null): array
    {
        $branchId = BranchAccess::resolveListBranchId($actor, $requestedBranchId);

        $base = InventoryItem::query()
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', $branchId));

        $total = (clone $base)->count();
        $lowStock = (clone $base)->whereColumn('quantity', '<=', 'low_stock_threshold')
            ->where('quantity', '>', 0)->count();
        $oos = (clone $base)->where('quantity', '<=', 0)->count();
        $expiring = (clone $base)->whereNotNull('best_before_date')
            ->where('best_before_date', '<=', now()->addDays(7))->count();

        return compact('total', 'lowStock', 'oos', 'expiring');
    }

    /* ──────────────────────────── Create / Update ──────────────────────────── */

    public function initItem(User $actor, array $data): InventoryItem
    {
        $branchId = $data['branch_id'] ?? null;

        if (! empty($data['menu_item_id'])) {
            $menuItem = MenuItem::findOrFail($data['menu_item_id']);
            BranchAccess::assertResourceBranch($actor, $menuItem->branch_id);

            if ($branchId !== null && $branchId !== '' && (string) $branchId !== (string) $menuItem->branch_id) {
                throw ValidationException::withMessages([
                    'branch_id' => 'branch_id must match the menu item branch.',
                ]);
            }

            $branchId = $menuItem->branch_id;

            $existing = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $branchId)
                ->where('menu_item_id', $menuItem->id)
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'menu_item_id' => 'An inventory record already exists for this menu item in this branch.',
                ]);
            }
        }

        if (! empty($data['catalog_item_id'])) {
            $existing = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $branchId)
                ->where('catalog_item_id', $data['catalog_item_id'])
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'catalog_item_id' => 'An inventory record already exists for this catalog item in this branch.',
                ]);
            }
        }

        if ($branchId === null || $branchId === '') {
            throw ValidationException::withMessages([
                'branch_id' => 'branch_id is required.',
            ]);
        }

        BranchAccess::assertResourceBranch($actor, (string) $branchId);

        return DB::transaction(function () use ($actor, $data, $branchId) {
            $initialQty = (float) ($data['quantity'] ?? 0);

            $item = InventoryItem::create([
                'tenant_id' => $actor->tenant_id,
                'branch_id' => $branchId,
                'menu_item_id' => $data['menu_item_id'] ?? null,
                'catalog_item_id' => $data['catalog_item_id'] ?? null,
                'quantity' => 0,
                'unit' => $data['unit'],
                'low_stock_threshold' => $data['low_stock_threshold'] ?? null,
                'reorder_point' => $data['reorder_point'] ?? null,
                'yield_percentage' => $data['yield_percentage'] ?? null,
                'portion_size' => $data['portion_size'] ?? null,
                'portion_unit' => $data['portion_unit'] ?? null,
                'best_before_date' => $data['best_before_date'] ?? null,
                'prep_date' => $data['prep_date'] ?? null,
                'batch_number' => $data['batch_number'] ?? null,
            ]);

            if ($initialQty > 0) {
                $this->recordMovement($item, 'initial_balance', $initialQty, $actor, null, null, 'Initial balance');
                $item->update(['last_restocked_at' => now()]);
            }

            return $item->load(['menuItem', 'catalogItem']);
        });
    }

    public function updateItem(User $actor, string $id, array $data): InventoryItem
    {
        $item = InventoryItem::findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);
        $item->update($data);
        $this->checkAlerts($item->fresh());

        return $item->fresh()->load(['menuItem', 'catalogItem']);
    }

    /**
     * Reorder items for shelf-to-sheet counting.
     */
    public function reorderItems(User $actor, array $items): void
    {
        $tenantId = $actor->tenant_id;
        $ids = collect($items)->pluck('id')->all();
        $uniqueIds = array_values(array_unique($ids));

        $scopeQuery = InventoryItem::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $uniqueIds);

        if (! BranchAccess::isOwner($actor)) {
            if ($actor->branch_id === null || $actor->branch_id === '') {
                abort(403, 'No branch assignment for this account.');
            }
            $scopeQuery->where('branch_id', $actor->branch_id);
        }

        $matched = $scopeQuery->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $expected = collect($uniqueIds)->map(fn ($id) => (string) $id)->sort()->values()->all();

        if ($matched !== $expected) {
            abort(403, 'One or more inventory items are not accessible for your account.');
        }

        DB::transaction(function () use ($items) {
            foreach ($items as $entry) {
                InventoryItem::where('id', $entry['id'])->update(['sort_order' => $entry['sort_order']]);
            }
        });
    }

    /* ──────────────────────────── Stock movements ──────────────────────────── */

    public function recordMovement(
        InventoryItem $item,
        string $type,
        float $delta,
        ?User $actor = null,
        ?string $refType = null,
        ?string $refId = null,
        ?string $note = null,
        ?string $lotId = null,
    ): StockMovement {
        $newQty = round((float) $item->quantity + $delta, 3);

        $item->update(['quantity' => $newQty]);

        // FK allows NULL only; empty string is not a valid inventory_lots.id
        $resolvedLotId = ($lotId !== null && $lotId !== '') ? $lotId : null;

        $movement = StockMovement::create([
            'tenant_id' => $item->tenant_id,
            'branch_id' => $item->branch_id,
            'inventory_item_id' => $item->id,
            'lot_id' => $resolvedLotId,
            'type' => $type,
            'quantity_change' => $delta,
            'quantity_after' => $newQty,
            'actor_type' => $actor ? 'user' : 'system',
            'actor_id' => $actor?->id,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'note' => $note,
        ]);

        $this->checkAlerts($item->fresh());

        return $movement;
    }

    /**
     * Deduct from lots (FEFO) and record one StockMovement per lot with lot_id set.
     * Updates item.quantity incrementally. Returns the last movement created (for compat).
     *
     * @param  array<array{lot_id: string|null, qty: float}>  $deductions  from deductFromLots()
     */
    private function recordLotMovements(
        InventoryItem $item,
        array $deductions,
        string $type,
        ?User $actor,
        ?string $refType,
        ?string $refId,
        ?string $note,
    ): StockMovement {
        $last = null;
        foreach ($deductions as $d) {
            $last = $this->recordMovement($item, $type, -(float) $d['qty'], $actor, $refType, $refId, $note, $d['lot_id']);
            $item->refresh();
        }
        // Fallback: if deductions was empty, create an aggregate (no lot_id)
        if ($last === null) {
            $last = $this->recordMovement($item, $type, 0, $actor, $refType, $refId, $note);
        }

        return $last;
    }

    public function adjust(User $actor, string $id, float $delta, ?string $note = null, ?string $lotId = null): StockMovement
    {
        $item = InventoryItem::findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        if ($lotId !== null && $lotId !== '') {
            $lot = InventoryLot::where('id', $lotId)
                ->where('inventory_item_id', $item->id)
                ->firstOrFail();

            $newLotQty = round((float) $lot->quantity + $delta, 3);
            if ($newLotQty < -0.0001) {
                throw ValidationException::withMessages([
                    'delta' => 'This adjustment would exceed the quantity in the selected batch.',
                ]);
            }

            $lot->update([
                'quantity' => max(0.0, $newLotQty),
                'is_active' => $newLotQty > 0.0001,
            ]);

            return $this->recordMovement($item, 'manual_adjustment', $delta, $actor, null, null, $note, $lotId);
        }

        return $this->recordMovement($item, 'manual_adjustment', $delta, $actor, null, null, $note);
    }

    /**
     * @param  array{batch_number?: string|null, received_at?: string|null, prep_date?: string|null, best_before_date?: string|null, lot_id?: string|null}  $lotData
     */
    public function restock(User $actor, string $id, float $qty, ?string $note = null, array $lotData = []): StockMovement
    {
        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Restock quantity must be positive.']);
        }

        $item = InventoryItem::findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        $existingLotId = $lotData['lot_id'] ?? null;
        if ($existingLotId !== null && $existingLotId !== '') {
            $lot = InventoryLot::where('id', $existingLotId)
                ->where('inventory_item_id', $item->id)
                ->firstOrFail();

            $lot->update([
                'quantity' => round((float) $lot->quantity + $qty, 3),
                'is_active' => true,
            ]);

            $movement = $this->recordMovement($item, 'restock', $qty, $actor, null, null, $note, $lot->id);
            $item->update(['last_restocked_at' => now()]);

            return $movement;
        }

        $lot = InventoryLot::create([
            'inventory_item_id' => $item->id,
            'batch_number' => $lotData['batch_number'] ?? null,
            'quantity' => round($qty, 3),
            'received_at' => $lotData['received_at'] ?? now()->toDateString(),
            'prep_date' => $lotData['prep_date'] ?? null,
            'best_before_date' => $lotData['best_before_date'] ?? null,
            'is_active' => true,
        ]);

        $movement = $this->recordMovement($item, 'restock', $qty, $actor, null, null, $note, $lot->id);
        $item->update(['last_restocked_at' => now()]);

        return $movement;
    }

    public function logWaste(User $actor, string $id, float $qty, string $reason): StockMovement
    {
        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Waste quantity must be positive.']);
        }

        $item = InventoryItem::findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        $deductions = $this->deductFromLots($item, $qty);

        return $this->recordLotMovements($item, $deductions, 'waste', $actor, null, null, $reason);
    }

    /**
     * Log waste from catalog (single inventory row) or menu item (BOM / same resolution as POS orders).
     *
     * @return array{waste_type: string, movements: array<int, array<string, mixed>>, total_cost_estimate: float}
     */
    public function logWasteEntry(User $actor, array $data): array
    {
        $type = $data['waste_type'] ?? 'catalog';
        $branchId = (string) ($data['branch_id'] ?? '');
        $qty = (float) ($data['qty'] ?? 0);
        $reason = (string) ($data['reason'] ?? '');
        $wasCooked = array_key_exists('was_cooked', $data) ? (bool) $data['was_cooked'] : true;

        BranchAccess::assertResourceBranch($actor, $branchId);

        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Waste quantity must be positive.']);
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }

        $reasonNote = $reason.($wasCooked ? '' : ' | cooked: no');

        if ($type === 'catalog') {
            $inventoryItemId = (string) ($data['inventory_item_id'] ?? '');
            if ($inventoryItemId === '') {
                throw ValidationException::withMessages(['inventory_item_id' => 'Select an inventory item.']);
            }

            return DB::transaction(function () use ($actor, $inventoryItemId, $qty, $reasonNote) {
                $movement = $this->logWaste($actor, $inventoryItemId, $qty, $reasonNote);
                $movement->load('inventoryItem.catalogItem');
                $cost = $this->estimateWasteLineCost($movement);

                return [
                    'waste_type' => 'catalog',
                    'movements' => [$this->serializeWasteMovement($movement)],
                    'total_cost_estimate' => round($cost, 2),
                ];
            });
        }

        if ($type !== 'menu') {
            throw ValidationException::withMessages(['waste_type' => 'Invalid waste type.']);
        }

        $menuItemId = (string) ($data['menu_item_id'] ?? '');
        if ($menuItemId === '') {
            throw ValidationException::withMessages(['menu_item_id' => 'Select a menu item.']);
        }

        $menuItem = MenuItem::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->where('branch_id', $branchId)
            ->where('id', $menuItemId)
            ->first();

        if (! $menuItem) {
            throw ValidationException::withMessages(['menu_item_id' => 'Menu item not found for this branch.']);
        }

        $demands = [];
        $this->accumulateDemandsForMenuPortion($branchId, $menuItemId, $qty, $demands);

        if ($demands === []) {
            throw ValidationException::withMessages([
                'menu_item_id' => 'This dish is not linked to tracked inventory or recipes for this branch.',
            ]);
        }

        $this->assertBranchDemandsMet($branchId, $demands);

        return DB::transaction(function () use ($actor, $branchId, $menuItemId, $qty, $reasonNote, $menuItem) {
            $movements = $this->deductWasteForMenuPortion($actor, $branchId, $menuItemId, $qty, $reasonNote, $menuItem->name);
            $total = 0.0;
            $out = [];
            foreach ($movements as $m) {
                $m->load('inventoryItem.catalogItem');
                $total += $this->estimateWasteLineCost($m);
                $out[] = $this->serializeWasteMovement($m);
            }

            return [
                'waste_type' => 'menu',
                'movements' => $out,
                'total_cost_estimate' => round($total, 2),
            ];
        });
    }

    /**
     * @param  array<string, float>  $demands
     */
    private function assertBranchDemandsMet(string $branchId, array $demands): void
    {
        foreach ($demands as $inventoryItemId => $need) {
            $need = (float) $need;
            if ($need <= 0) {
                continue;
            }

            $inv = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $branchId)
                ->where('id', $inventoryItemId)
                ->first();

            if (! $inv) {
                throw ValidationException::withMessages(['qty' => 'A required inventory item is missing.']);
            }

            if ((float) $inv->quantity + 0.0001 < $need) {
                $name = $inv->catalogItem?->name ?? $inv->menuItem?->name ?? 'ingredient';
                throw ValidationException::withMessages([
                    'qty' => "Insufficient stock to waste this dish ({$name}).",
                ]);
            }
        }
    }

    /**
     * @return Collection<int, StockMovement>
     */
    private function deductWasteForMenuPortion(
        User $actor,
        string $branchId,
        string $menuItemId,
        float $deductQty,
        string $reasonNote,
        string $dishName,
    ): Collection {
        $movements = collect();

        $recipe = Recipe::where('menu_item_id', $menuItemId)
            ->with('lines')
            ->first();

        if ($recipe && $recipe->lines->isNotEmpty()) {
            $this->deductRecipeIngredientsForWaste($actor, $branchId, $recipe, $deductQty, $menuItemId, $reasonNote, $dishName, $movements);

            return $movements;
        }

        $invItem = InventoryItem::withoutGlobalScope('tenant')
            ->where('branch_id', $branchId)
            ->where('menu_item_id', $menuItemId)
            ->first();

        if ($invItem) {
            $extra = $this->deductViaInventoryItemForWaste($actor, $branchId, $invItem, $deductQty, $menuItemId, $reasonNote, $dishName, $movements);
            if ($extra) {
                return $movements;
            }
        }

        if (! $invItem) {
            $menuItem = MenuItem::withoutGlobalScope('tenant')->find($menuItemId);
            if ($menuItem) {
                $catalogInv = InventoryItem::withoutGlobalScope('tenant')
                    ->where('branch_id', $branchId)
                    ->whereNotNull('catalog_item_id')
                    ->whereNull('menu_item_id')
                    ->whereHas('catalogItem', function ($q) use ($menuItem) {
                        $q->withoutGlobalScope('tenant')
                            ->where('name', $menuItem->name);
                    })
                    ->first();

                if ($catalogInv) {
                    $catalogInv->update(['menu_item_id' => $menuItem->id]);
                    $invItem = $catalogInv;
                }

                if ($invItem) {
                    $this->deductViaInventoryItemForWaste($actor, $branchId, $invItem, $deductQty, $menuItemId, $reasonNote, $dishName, $movements);
                }
            }
        }

        return $movements;
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     */
    private function deductRecipeIngredientsForWaste(
        User $actor,
        string $branchId,
        Recipe $recipe,
        float $servings,
        string $menuItemId,
        string $reasonNote,
        string $dishName,
        Collection $movements,
        array $visited = [],
    ): void {
        if (in_array($recipe->id, $visited, true)) {
            return;
        }
        $visited[] = $recipe->id;

        $yieldQty = (float) $recipe->yield_qty ?: 1;
        $multiplier = $servings / $yieldQty;

        foreach ($recipe->lines as $line) {
            $wastage = (float) ($line->wastage_pct ?? 0);
            $rawAmount = round((float) $line->quantity * $multiplier, 3);
            $amount = $wastage > 0 ? round($rawAmount * (1 + $wastage / 100), 3) : $rawAmount;

            $subRecipe = Recipe::where('catalog_item_id', $line->catalog_item_id)
                ->with('lines')
                ->first();

            if ($subRecipe && $subRecipe->lines->isNotEmpty()) {
                $this->deductRecipeIngredientsForWaste($actor, $branchId, $subRecipe, $amount, $menuItemId, $reasonNote, $dishName, $movements, $visited);

                continue;
            }

            $ingredientItem = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $branchId)
                ->where('catalog_item_id', $line->catalog_item_id)
                ->first();

            if (! $ingredientItem) {
                continue;
            }

            $note = 'Waste: '.$dishName.' | '.$reasonNote.' | Recipe: '.($recipe->catalogItem?->name ?? $recipe->menuItem?->name ?? '—');
            $deductions = $this->deductFromLots($ingredientItem, $amount);
            $m = $this->recordLotMovements($ingredientItem, $deductions, 'waste', $actor, 'menu_items', $menuItemId, $note);
            $movements->push($m);
        }
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     */
    private function deductViaInventoryItemForWaste(
        User $actor,
        string $branchId,
        InventoryItem $invItem,
        float $qty,
        string $menuItemId,
        string $reasonNote,
        string $dishName,
        Collection $movements,
    ): bool {
        if ($invItem->catalog_item_id) {
            $catalogRecipe = Recipe::where('catalog_item_id', $invItem->catalog_item_id)
                ->with('lines')
                ->first();

            if ($catalogRecipe && $catalogRecipe->lines->isNotEmpty()) {
                $this->deductRecipeIngredientsForWaste($actor, $branchId, $catalogRecipe, $qty, $menuItemId, $reasonNote, $dishName, $movements);

                return true;
            }
        }

        $note = 'Waste: '.$dishName.' | '.$reasonNote;
        $deductions = $this->deductFromLots($invItem, $qty);
        $m = $this->recordLotMovements($invItem, $deductions, 'waste', $actor, 'menu_items', $menuItemId, $note);
        $movements->push($m);

        return true;
    }

    /**
     * Stock movements store quantity in catalog usage units (same as recipe deductions).
     * Cost must use cost per usage unit, not raw cost_per_purchase_unit (which is per purchase UOM).
     */
    private function estimateWasteLineCost(StockMovement $movement): float
    {
        $movement->loadMissing('inventoryItem.catalogItem');
        $cat = $movement->inventoryItem?->catalogItem;
        if (! $cat) {
            return 0.0;
        }

        return $this->wasteDollarValueForUsageQty($cat, abs((float) $movement->quantity_change));
    }

    /**
     * Monetary value of a usage-quantity of a catalog item at current cost (aligned with RecipeService costing).
     */
    private function wasteDollarValueForUsageQty(CatalogItem $cat, float $qtyUsage): float
    {
        if ($qtyUsage <= 0) {
            return 0.0;
        }

        $perUsage = $this->catalogService->costPerUsageUnit($cat);
        if ($perUsage !== null && $perUsage > 0) {
            return round($qtyUsage * $perUsage, 4);
        }

        // No conversion row: if purchase and usage UOM match, purchase cost applies per usage qty.
        if ($cat->purchase_unit && $cat->usage_unit && (string) $cat->purchase_unit === (string) $cat->usage_unit) {
            return round($qtyUsage * (float) ($cat->cost_per_purchase_unit ?? 0), 4);
        }

        // Legacy rows without units: treat stored cost as per stock unit (best effort).
        if (! $cat->purchase_unit && ! $cat->usage_unit && $cat->cost_per_purchase_unit) {
            return round($qtyUsage * (float) $cat->cost_per_purchase_unit, 4);
        }

        return 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeWasteMovement(StockMovement $m): array
    {
        return [
            'id' => $m->id,
            'inventory_item_id' => $m->inventory_item_id,
            'type' => $m->type,
            'quantity_change' => $m->quantity_change,
            'quantity_after' => $m->quantity_after,
            'note' => $m->note,
            'reference_type' => $m->reference_type,
            'reference_id' => $m->reference_id,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    /**
     * Filtered waste movements for history panels (catalog row or menu dish).
     *
     * @return LengthAwarePaginator<StockMovement>
     */
    public function listWasteMovements(
        User $actor,
        string $branchId,
        ?string $inventoryItemId,
        ?string $menuItemId,
        int $perPage = 20,
    ): LengthAwarePaginator {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $q = StockMovement::with(['inventoryItem.catalogItem', 'inventoryItem.menuItem'])
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->where('branch_id', $branchId)
            ->where('type', 'waste')
            ->orderByDesc('created_at');

        if ($inventoryItemId) {
            $q->where('inventory_item_id', $inventoryItemId);
        } elseif ($menuItemId) {
            $q->where('reference_type', 'menu_items')->where('reference_id', $menuItemId);
        }

        return $q->paginate($perPage);
    }

    public function physicalCount(User $actor, string $id, float $counted): array
    {
        $item = InventoryItem::findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);
        $systemQty = (float) $item->quantity;
        $variance = round($counted - $systemQty, 3);

        $movement = null;
        if ($variance !== 0.0) {
            $movement = $this->recordMovement(
                $item, 'manual_adjustment', $variance, $actor, null, null,
                "Physical count: system={$systemQty}, counted={$counted}"
            );
        }

        return [
            'item' => $item->fresh()->load(['menuItem', 'catalogItem']),
            'system_qty' => $systemQty,
            'counted' => $counted,
            'variance' => $variance,
            'movement' => $movement,
        ];
    }

    public function bulkCount(User $actor, array $counts): array
    {
        $results = [];

        DB::transaction(function () use ($actor, $counts, &$results) {
            foreach ($counts as $entry) {
                $results[] = $this->physicalCount($actor, $entry['id'], (float) $entry['counted']);
            }
        });

        return $results;
    }

    public function physicalCountLot(User $actor, string $lotId, float $counted): array
    {
        $lot = InventoryLot::with('inventoryItem.catalogItem')->findOrFail($lotId);
        $item = $lot->inventoryItem;
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        $systemQty = (float) $lot->quantity;
        $variance = round($counted - $systemQty, 3);

        $movement = null;
        DB::transaction(function () use (&$movement, $lot, $item, $counted, $variance, $systemQty, $actor) {
            $lot->update([
                'quantity' => $counted,
                'is_active' => $counted > 0,
            ]);

            $newTotal = InventoryLot::where('inventory_item_id', $item->id)
                ->where('is_active', true)
                ->sum('quantity');
            $item->update(['quantity' => $newTotal]);

            if ($variance !== 0.0) {
                $movement = $this->recordMovement(
                    $item->fresh(), 'manual_adjustment', $variance, $actor, null, null,
                    "Lot stocktake: lot={$lot->id}, system={$systemQty}, counted={$counted}",
                    $lot->id
                );
            }
        });

        return [
            'lot' => $lot->fresh(),
            'item' => $item->fresh()->load(['menuItem', 'catalogItem']),
            'system_qty' => $systemQty,
            'counted' => $counted,
            'variance' => $variance,
            'movement' => $movement,
        ];
    }

    /* ──────────────────────────── FEFO Lot Deduction ──────────────────────────── */

    /**
     * Deduct quantity from lots using First-Expiring-First-Out (FEFO).
     *
     * - Lots with a best-before date are used in ascending date order (soonest expiry first).
     * - Lots without a date are used after dated lots, oldest received first (FIFO among undated).
     * - Within the loop, each lot is depleted until the line’s remaining need is satisfied, then the next lot.
     *
     * @return array<array{lot_id: string|null, qty: float}>
     */
    private function deductFromLots(InventoryItem $item, float $qty): array
    {
        $lots = InventoryLot::where('inventory_item_id', $item->id)
            ->where('is_active', true)
            ->where('quantity', '>', 0)
            // Dated lots before undated (plain orderBy(best_before_date) can sort NULLs first in MySQL)
            ->orderByRaw('best_before_date IS NULL')
            ->orderBy('best_before_date')
            ->orderBy('received_at')
            ->orderBy('id')
            ->get();

        $remaining = $qty;
        $deductions = [];

        foreach ($lots as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $deduct = min($remaining, (float) $lot->quantity);
            $newQty = round((float) $lot->quantity - $deduct, 3);
            $lot->update([
                'quantity' => $newQty,
                'is_active' => $newQty > 0,
            ]);

            $deductions[] = ['lot_id' => (string) $lot->id, 'qty' => $deduct];
            $remaining -= $deduct;
        }

        if ($remaining > 0.0001) {
            Log::warning('inventory.lot_shortfall', [
                'inventory_item_id' => $item->id,
                'shortfall' => round($remaining, 3),
                'message' => 'Sale exceeded sum of active lots; quantity was still reduced via stock movement.',
            ]);
            // Record the shortfall as a deduction without a specific lot (NULL lot_id, not '')
            $deductions[] = ['lot_id' => null, 'qty' => $remaining];
        }

        return $deductions;
    }

    /* ──────────────────────────── Order integration ──────────────────────────── */

    /**
     * Deduct inventory for a completed order.
     *
     * Resolution priority per order line:
     *  1. Recipe linked to menu_item_id → deduct BOM ingredients
     *  2. InventoryItem with menu_item_id:
     *     a. Its catalog item has a recipe → deduct BOM ingredients
     *     b. No recipe → deduct directly
     *  3. InventoryItem with catalog_item_id found via MenuItem→inventoryItem→catalog:
     *     a. Catalog item has a recipe → deduct BOM ingredients
     *     b. No recipe → deduct directly
     *  4. Nothing found → skip (item not tracked)
     */
    public function deductForOrder(Order $order): void
    {
        $order->loadMissing('items');

        foreach ($order->items as $orderItem) {
            $deductQty = (float) $orderItem->quantity;
            $menuItemId = $orderItem->menu_item_id;

            // 1) Recipe linked directly to this menu item (Menu Recipe)
            $recipe = Recipe::where('menu_item_id', $menuItemId)
                ->with('lines')
                ->first();

            if ($recipe && $recipe->lines->isNotEmpty()) {
                $this->deductRecipeIngredients($order, $recipe, $deductQty);

                continue;
            }

            // 2) InventoryItem linked by menu_item_id
            $invItem = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $order->branch_id)
                ->where('menu_item_id', $menuItemId)
                ->first();

            if ($invItem) {
                if ($this->deductViaInventoryItem($order, $invItem, $deductQty)) {
                    continue;
                }
            }

            // 3) No direct inventory link — look for a catalog-only inventory item
            //    that can be matched to this menu item by name
            if (! $invItem) {
                $menuItem = MenuItem::withoutGlobalScope('tenant')->find($menuItemId);
                if ($menuItem) {
                    $catalogInv = InventoryItem::withoutGlobalScope('tenant')
                        ->where('branch_id', $order->branch_id)
                        ->whereNotNull('catalog_item_id')
                        ->whereNull('menu_item_id')
                        ->whereHas('catalogItem', function ($q) use ($menuItem) {
                            $q->withoutGlobalScope('tenant')
                                ->where('name', $menuItem->name);
                        })
                        ->first();

                    if ($catalogInv) {
                        $catalogInv->update(['menu_item_id' => $menuItem->id]);
                        $invItem = $catalogInv;
                    }

                    if ($invItem) {
                        $this->deductViaInventoryItem($order, $invItem, $deductQty);
                    }
                }
            }

            // 4) Nothing found → item not tracked in inventory
        }
    }

    /**
     * Attempt to deduct stock through an InventoryItem.
     * Returns true if deduction was handled, false otherwise.
     */
    private function deductViaInventoryItem(Order $order, InventoryItem $invItem, float $qty): bool
    {
        // If the inventory item links to a catalog item, check for a catalog recipe
        if ($invItem->catalog_item_id) {
            $catalogRecipe = Recipe::where('catalog_item_id', $invItem->catalog_item_id)
                ->with('lines')
                ->first();

            if ($catalogRecipe && $catalogRecipe->lines->isNotEmpty()) {
                $this->deductRecipeIngredients($order, $catalogRecipe, $qty);

                return true;
            }
        }

        // No recipe — deduct directly from this inventory item
        $deductions = $this->deductFromLots($invItem, $qty);
        $this->recordLotMovements($invItem, $deductions, 'sale', null, 'orders', $order->id, "Order #{$order->order_number}");

        return true;
    }

    /**
     * Deduct raw ingredients based on a recipe's BOM (Bill of Materials).
     * Handles nested recipes recursively with cycle detection.
     */
    private function deductRecipeIngredients(Order $order, Recipe $recipe, float $servings, array $visited = []): void
    {
        if (in_array($recipe->id, $visited, true)) {
            return;
        }
        $visited[] = $recipe->id;

        $yieldQty = (float) $recipe->yield_qty ?: 1;
        $multiplier = $servings / $yieldQty;

        foreach ($recipe->lines as $line) {
            $wastage = (float) ($line->wastage_pct ?? 0);
            $rawAmount = round((float) $line->quantity * $multiplier, 3);
            $amount = $wastage > 0 ? round($rawAmount * (1 + $wastage / 100), 3) : $rawAmount;

            // Check if this ingredient is itself a recipe (nested/sub-recipe)
            $subRecipe = Recipe::where('catalog_item_id', $line->catalog_item_id)
                ->with('lines')
                ->first();

            if ($subRecipe && $subRecipe->lines->isNotEmpty()) {
                $this->deductRecipeIngredients($order, $subRecipe, $amount, $visited);

                continue;
            }

            // Find the inventory item for this catalog ingredient
            $ingredientItem = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $order->branch_id)
                ->where('catalog_item_id', $line->catalog_item_id)
                ->first();

            if (! $ingredientItem) {
                continue;
            }

            $deductions = $this->deductFromLots($ingredientItem, $amount);
            $this->recordLotMovements(
                $ingredientItem,
                $deductions,
                'sale',
                null,
                'orders',
                $order->id,
                'Recipe: '.($recipe->catalogItem?->name ?? $recipe->menuItem?->name ?? 'Unknown')
            );
        }
    }

    /**
     * Build required inventory quantities for this order (mirrors deductForOrder / recipe expansion).
     *
     * @return array<string, float> inventory_item_id => quantity required
     */
    private function demandMapForOrder(Order $order): array
    {
        $order->loadMissing('items');
        $demands = [];

        foreach ($order->items as $orderItem) {
            $this->addDemandForOrderLine($order, $orderItem, $demands);
        }

        return $demands;
    }

    /**
     * Fail fast if tracked ingredients / sellable stock cannot cover this order.
     */
    public function assertSufficientStockForOrder(Order $order): void
    {
        $demands = $this->demandMapForOrder($order);

        foreach ($demands as $inventoryItemId => $need) {
            $need = (float) $need;
            if ($need <= 0) {
                continue;
            }

            $inv = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $order->branch_id)
                ->where('id', $inventoryItemId)
                ->first();

            if (! $inv) {
                throw new InvalidArgumentException('A required inventory item is missing for this order.');
            }

            if ((float) $inv->quantity + 0.0001 < $need) {
                $name = $inv->catalogItem?->name ?? $inv->menuItem?->name ?? 'inventory item';
                throw new InvalidArgumentException("Insufficient stock for {$name}.");
            }
        }
    }

    /**
     * Reverse sale movements when an order is canceled before fulfillment.
     */
    public function restoreInventoryAfterOrderCancel(Order $order, User $actor): void
    {
        $movements = StockMovement::withoutGlobalScope('tenant')
            ->where('branch_id', $order->branch_id)
            ->where('reference_type', 'orders')
            ->where('reference_id', $order->id)
            ->where('type', 'sale')
            ->get();

        foreach ($movements as $m) {
            $qty = abs((float) $m->quantity_change);
            if ($qty <= 0.0001) {
                continue;
            }

            $item = InventoryItem::withoutGlobalScope('tenant')->find($m->inventory_item_id);
            if (! $item) {
                continue;
            }

            $this->restoreToLots($item, $qty);
            $item->refresh();

            $this->recordMovement(
                $item,
                'void',
                $qty,
                $actor,
                'orders',
                $order->id,
                'Order canceled — stock restored'
            );
        }
    }

    /**
     * Leave deducted quantities as-is and reclassify sale ledger rows as waste
     * when cancel/void should not return ingredients to stock.
     */
    public function finalizeOrderDeductionAsWaste(Order $order, string $context): void
    {
        $note = $context === 'void'
            ? 'Waste Loss — order voided'
            : 'Waste Loss — order canceled';

        StockMovement::withoutGlobalScope('tenant')
            ->where('branch_id', $order->branch_id)
            ->where('reference_type', 'orders')
            ->where('reference_id', $order->id)
            ->where('type', 'sale')
            ->update([
                'type' => 'waste',
                'note' => $note,
            ]);
    }

    private function restoreToLots(InventoryItem $item, float $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        $lot = InventoryLot::where('inventory_item_id', $item->id)
            ->where('is_active', true)
            ->orderByDesc('received_at')
            ->orderByDesc('created_at')
            ->first();

        if ($lot) {
            $lot->update([
                'quantity' => round((float) $lot->quantity + $qty, 3),
                'is_active' => true,
            ]);
        }
    }

    private function addDemandForOrderLine(Order $order, OrderItem $orderItem, array &$demands): void
    {
        $this->accumulateDemandsForMenuPortion(
            (string) $order->branch_id,
            (string) $orderItem->menu_item_id,
            (float) $orderItem->quantity,
            $demands
        );
    }

    /**
     * BOM / inventory demand for one menu item quantity (same resolution as order lines).
     *
     * @param  array<string, float>  $demands
     */
    public function accumulateDemandsForMenuPortion(string $branchId, string $menuItemId, float $deductQty, array &$demands): void
    {
        $recipe = Recipe::where('menu_item_id', $menuItemId)
            ->with('lines')
            ->first();

        if ($recipe && $recipe->lines->isNotEmpty()) {
            $this->accumulateRecipeLeafDemands($branchId, $recipe, $deductQty, $demands);

            return;
        }

        $invItem = InventoryItem::withoutGlobalScope('tenant')
            ->where('branch_id', $branchId)
            ->where('menu_item_id', $menuItemId)
            ->first();

        if ($invItem) {
            if ($this->demandViaInventoryItem($branchId, $invItem, $deductQty, $demands)) {
                return;
            }
        }

        if (! $invItem) {
            $menuItem = MenuItem::withoutGlobalScope('tenant')->find($menuItemId);
            if ($menuItem) {
                $catalogInv = InventoryItem::withoutGlobalScope('tenant')
                    ->where('branch_id', $branchId)
                    ->whereNotNull('catalog_item_id')
                    ->whereNull('menu_item_id')
                    ->whereHas('catalogItem', function ($q) use ($menuItem) {
                        $q->withoutGlobalScope('tenant')
                            ->where('name', $menuItem->name);
                    })
                    ->first();

                if ($catalogInv) {
                    $invItem = $catalogInv;
                }

                if ($invItem) {
                    $this->demandViaInventoryItem($branchId, $invItem, $deductQty, $demands);
                }
            }
        }
    }

    /**
     * @param  array<string, float>  $demands
     */
    private function demandViaInventoryItem(string $branchId, InventoryItem $invItem, float $qty, array &$demands): bool
    {
        if ($invItem->catalog_item_id) {
            $catalogRecipe = Recipe::where('catalog_item_id', $invItem->catalog_item_id)
                ->with('lines')
                ->first();

            if ($catalogRecipe && $catalogRecipe->lines->isNotEmpty()) {
                $this->accumulateRecipeLeafDemands($branchId, $catalogRecipe, $qty, $demands);

                return true;
            }
        }

        $demands[$invItem->id] = round(($demands[$invItem->id] ?? 0) + $qty, 3);

        return true;
    }

    /**
     * @param  array<string, float>  $demands
     * @param  array<int, string>  $visited
     */
    private function accumulateRecipeLeafDemands(string $branchId, Recipe $recipe, float $servings, array &$demands, array &$visited = []): void
    {
        if (in_array($recipe->id, $visited, true)) {
            return;
        }
        $visited[] = $recipe->id;

        $yieldQty = (float) $recipe->yield_qty ?: 1;
        $multiplier = $servings / $yieldQty;

        foreach ($recipe->lines as $line) {
            $wastage = (float) ($line->wastage_pct ?? 0);
            $rawAmount = round((float) $line->quantity * $multiplier, 3);
            $amount = $wastage > 0 ? round($rawAmount * (1 + $wastage / 100), 3) : $rawAmount;

            $subRecipe = Recipe::where('catalog_item_id', $line->catalog_item_id)
                ->with('lines')
                ->first();

            if ($subRecipe && $subRecipe->lines->isNotEmpty()) {
                $this->accumulateRecipeLeafDemands($branchId, $subRecipe, $amount, $demands, $visited);

                continue;
            }

            $ingredientItem = InventoryItem::withoutGlobalScope('tenant')
                ->where('branch_id', $branchId)
                ->where('catalog_item_id', $line->catalog_item_id)
                ->first();

            if (! $ingredientItem) {
                continue;
            }

            $demands[$ingredientItem->id] = round(($demands[$ingredientItem->id] ?? 0) + $amount, 3);
        }
    }

    /* ──────────────────────────── Alerts ──────────────────────────── */

    public function checkAlerts(InventoryItem $item): void
    {
        $qty = (float) $item->quantity;
        $threshold = $item->low_stock_threshold !== null ? (float) $item->low_stock_threshold : null;

        if ($qty <= 0) {
            $item->menuItem?->update(['is_out_of_stock' => true]);
            $this->fireAlertIfNew($item, 'out_of_stock');
        } elseif ($threshold !== null && $qty <= $threshold) {
            $item->menuItem?->update(['is_out_of_stock' => false]);
            $this->fireAlertIfNew($item, 'low_stock');
            $this->resolveAlertsByType($item, 'out_of_stock');
        } else {
            $item->menuItem?->update(['is_out_of_stock' => false]);
            $this->resolveAlertsByType($item, 'low_stock');
            $this->resolveAlertsByType($item, 'out_of_stock');
        }
    }

    private function fireAlertIfNew(InventoryItem $item, string $type): void
    {
        $existing = StockAlert::withoutGlobalScope('tenant')
            ->where('inventory_item_id', $item->id)
            ->where('type', $type)
            ->whereNull('resolved_at')
            ->exists();

        if (! $existing) {
            StockAlert::create([
                'tenant_id' => $item->tenant_id,
                'branch_id' => $item->branch_id,
                'inventory_item_id' => $item->id,
                'type' => $type,
            ]);
        }
    }

    private function resolveAlertsByType(InventoryItem $item, string $type): void
    {
        StockAlert::withoutGlobalScope('tenant')
            ->where('inventory_item_id', $item->id)
            ->where('type', $type)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);
    }

    public function activeAlerts(User $actor, ?string $requestedBranchId = null): Collection
    {
        $branchId = BranchAccess::resolveListBranchId($actor, $requestedBranchId);

        return StockAlert::with('inventoryItem.menuItem')
            ->whereNull('resolved_at')
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('created_at')
            ->get();
    }

    public function resolveAlert(User $actor, string $alertId): StockAlert
    {
        $alert = StockAlert::findOrFail($alertId);
        BranchAccess::assertResourceBranch($actor, $alert->branch_id);
        $alert->update(['resolved_at' => now()]);

        return $alert;
    }

    /* ──────────────────────────── Movement history ──────────────────────────── */

    public function listMovements(User $actor, string $inventoryItemId, int $perPage = 20): LengthAwarePaginator
    {
        $item = InventoryItem::findOrFail($inventoryItemId);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        return StockMovement::where('inventory_item_id', $inventoryItemId)
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /* ──────────────────────────── Reports ──────────────────────────── */

    public function varianceReport(User $actor, string $branchId, string $date): array
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $movements = StockMovement::with('inventoryItem.menuItem', 'inventoryItem.catalogItem')
            ->where('branch_id', $branchId)
            ->whereDate('created_at', $date)
            ->get()
            ->groupBy('inventory_item_id');

        $results = [];
        foreach ($movements as $itemId => $itemMovements) {
            $sales = $itemMovements->where('type', 'sale')->sum('quantity_change');
            $waste = $itemMovements->where('type', 'waste')->sum('quantity_change');
            $adjustments = $itemMovements->where('type', 'manual_adjustment')->sum('quantity_change');

            $item = $itemMovements->first()->inventoryItem;

            // Theoretical: calculate expected usage from recipes
            $theoreticalUsage = $this->calculateTheoreticalUsage($item, $date);

            $results[] = [
                'inventory_item' => $item?->load(['menuItem', 'catalogItem']),
                'total_sold' => abs($sales),
                'total_waste' => abs($waste),
                'adjustments' => $adjustments,
                'net_change' => round($sales + $waste + $adjustments, 3),
                'theoretical_usage' => $theoreticalUsage,
                'actual_usage' => abs($sales) + abs($waste),
                'usage_variance' => $theoreticalUsage !== null
                    ? round((abs($sales) + abs($waste)) - $theoreticalUsage, 3)
                    : null,
            ];
        }

        return $results;
    }

    /**
     * Calculate theoretical usage based on recipe BOM and orders sold.
     */
    private function calculateTheoreticalUsage(InventoryItem $item, string $date): ?float
    {
        if (! $item->catalog_item_id) {
            return null;
        }

        $recipesUsingThis = RecipeLine::where('catalog_item_id', $item->catalog_item_id)
            ->with('recipe.catalogItem.inventoryItems')
            ->get();

        if ($recipesUsingThis->isEmpty()) {
            return null;
        }

        $totalUsage = 0;

        foreach ($recipesUsingThis as $line) {
            $recipe = $line->recipe;
            if (! $recipe) {
                continue;
            }

            $soldMovements = StockMovement::where('branch_id', $item->branch_id)
                ->whereDate('created_at', $date)
                ->where('type', 'sale')
                ->whereHas('inventoryItem', fn ($q) => $q->where('catalog_item_id', $recipe->catalog_item_id))
                ->sum('quantity_change');

            $unitsSold = abs($soldMovements);
            $yieldQty = (float) $recipe->yield_qty ?: 1;
            $totalUsage += ($unitsSold / $yieldQty) * (float) $line->quantity;
        }

        return round($totalUsage, 3);
    }

    public function expiryReport(User $actor, string $branchId, int $days = 7): Collection
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        return InventoryItem::with(['menuItem', 'catalogItem'])
            ->where('branch_id', $branchId)
            ->whereNotNull('best_before_date')
            ->where('best_before_date', '<=', now()->addDays($days))
            ->where('quantity', '>', 0)
            ->orderBy('best_before_date')
            ->get();
    }

    /**
     * Get lots expiring within N days (FEFO dashboard data).
     *
     * Includes real {@see InventoryLot} rows (e.g. from PO receive). Also includes a single
     * synthetic row per {@see InventoryItem} that has no lot records but carries
     * best-before / quantity on the stock line (common when stock was added without batch splits).
     */
    public function expiringLots(User $actor, string $branchId, int $days = 7): Collection
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $deadline = now()->addDays($days);

        $fromLots = InventoryLot::with('inventoryItem.catalogItem', 'inventoryItem.menuItem')
            ->whereHas('inventoryItem', fn ($q) => $q->where('branch_id', $branchId))
            ->where('is_active', true)
            ->where('quantity', '>', 0)
            ->whereNotNull('best_before_date')
            ->where('best_before_date', '<=', $deadline)
            ->orderBy('best_before_date')
            ->get();

        $fromItems = InventoryItem::with(['catalogItem', 'menuItem'])
            ->where('branch_id', $branchId)
            ->where('quantity', '>', 0)
            ->whereNotNull('best_before_date')
            ->where('best_before_date', '<=', $deadline)
            ->whereDoesntHave('lots')
            ->orderBy('best_before_date')
            ->get();

        $synthetic = $fromItems->map(function (InventoryItem $item) {
            $lot = new InventoryLot([
                'inventory_item_id' => $item->id,
                'batch_number' => $item->batch_number,
                'quantity' => $item->quantity,
                'received_at' => $item->last_restocked_at ?? $item->updated_at,
                'best_before_date' => $item->best_before_date,
                'is_active' => true,
            ]);
            $lot->id = 'item-level:'.$item->id;
            $lot->exists = false;
            $lot->setRelation('inventoryItem', $item);

            return $lot;
        });

        return $fromLots->concat($synthetic)->sortBy(fn ($l) => $l->best_before_date)->values();
    }

    /**
     * Waste analytics: cost and trends.
     */
    public function wasteAnalytics(User $actor, string $branchId, ?string $from = null, ?string $to = null): array
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $query = StockMovement::with('inventoryItem.catalogItem')
            ->where('branch_id', $branchId)
            ->where('type', 'waste');

        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to.' 23:59:59');
        }

        $movements = $query->get();

        $totalQty = $movements->sum(fn ($m) => abs((float) $m->quantity_change));
        $totalCost = $movements->sum(fn ($m) => $this->estimateWasteLineCost($m));

        $byReason = $movements->groupBy('note')->map(fn ($group) => [
            'count' => $group->count(),
            'quantity' => round($group->sum(fn ($m) => abs((float) $m->quantity_change)), 3),
        ]);

        $byDay = $movements->groupBy(fn ($m) => $m->created_at->toDateString())->map(fn ($group) => [
            'count' => $group->count(),
            'quantity' => round($group->sum(fn ($m) => abs((float) $m->quantity_change)), 3),
        ]);

        return [
            'total_quantity' => round($totalQty, 3),
            'total_cost' => round($totalCost, 2),
            'by_reason' => $byReason,
            'by_day' => $byDay,
        ];
    }

    /* ──────────────────────────── Daily Snapshots ──────────────────────────── */

    /**
     * Take a nightly snapshot of all inventory levels.
     */
    public function takeSnapshot(?string $date = null): int
    {
        $date = $date ?? now()->toDateString();
        $count = 0;

        InventoryItem::with('catalogItem')->chunk(200, function ($items) use ($date, &$count) {
            foreach ($items as $item) {
                $costPerUnit = $item->catalogItem?->cost_per_purchase_unit ?? 0;
                $closingValue = round((float) $item->quantity * (float) $costPerUnit, 2);

                DailyInventorySnapshot::updateOrCreate(
                    [
                        'branch_id' => $item->branch_id,
                        'inventory_item_id' => $item->id,
                        'snapshot_date' => $date,
                    ],
                    [
                        'tenant_id' => $item->tenant_id,
                        'closing_quantity' => $item->quantity,
                        'closing_value' => $closingValue,
                    ]
                );
                $count++;
            }
        });

        return $count;
    }

    /**
     * Get snapshot data for a specific date and branch.
     */
    public function getSnapshot(User $actor, string $branchId, string $date): Collection
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        return DailyInventorySnapshot::with('inventoryItem.menuItem', 'inventoryItem.catalogItem')
            ->where('branch_id', $branchId)
            ->where('snapshot_date', $date)
            ->get();
    }

    /* ──────────────────────────── QR Label data ──────────────────────────── */

    public function qrLabelData(User $actor, string $id): array
    {
        $item = InventoryItem::with(['menuItem', 'catalogItem'])->findOrFail($id);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        return [
            'id' => $item->id,
            'name' => $item->catalogItem?->name ?? $item->menuItem?->name,
            'sku' => $item->catalogItem?->sku ?? $item->menuItem?->sku,
            'batch_number' => $item->batch_number,
            'prep_date' => $item->prep_date?->toDateString(),
            'best_before_date' => $item->best_before_date?->toDateString(),
            'unit' => $item->unit,
            'reorder_point' => $item->reorder_point,
        ];
    }

    /* ──────────────────────────── Lot CRUD ──────────────────────────── */

    public function listLots(User $actor, string $inventoryItemId): Collection
    {
        $item = InventoryItem::findOrFail($inventoryItemId);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        return InventoryLot::where('inventory_item_id', $inventoryItemId)
            ->orderBy('is_active', 'desc')
            ->orderBy('best_before_date')
            ->orderBy('received_at')
            ->get();
    }

    public function createLot(User $actor, string $inventoryItemId, array $data): InventoryLot
    {
        $item = InventoryItem::findOrFail($inventoryItemId);
        BranchAccess::assertResourceBranch($actor, $item->branch_id);

        $qty = (float) ($data['quantity'] ?? 0);

        if ($qty <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Lot quantity must be positive.']);
        }

        return DB::transaction(function () use ($actor, $item, $data, $qty) {
            $lot = InventoryLot::create([
                'inventory_item_id' => $item->id,
                'batch_number' => $data['batch_number'] ?? null,
                'quantity' => round($qty, 3),
                'received_at' => $data['received_at'] ?? now()->toDateString(),
                'prep_date' => $data['prep_date'] ?? null,
                'best_before_date' => $data['best_before_date'] ?? null,
                'is_active' => true,
            ]);

            $this->recordMovement(
                $item,
                'restock',
                $qty,
                $actor,
                null,
                null,
                $data['note'] ?? 'Manual lot addition',
                $lot->id,
            );

            $item->update(['last_restocked_at' => now()]);

            return $lot;
        });
    }

    public function updateLot(User $actor, string $lotId, array $data): InventoryLot
    {
        $lot = InventoryLot::with('inventoryItem')->findOrFail($lotId);
        BranchAccess::assertResourceBranch($actor, $lot->inventoryItem->branch_id);

        $lot->update(array_filter([
            'batch_number' => $data['batch_number'] ?? $lot->batch_number,
            'received_at' => $data['received_at'] ?? $lot->received_at?->toDateString(),
            'prep_date' => array_key_exists('prep_date', $data) ? $data['prep_date'] : $lot->prep_date?->toDateString(),
            'best_before_date' => array_key_exists('best_before_date', $data) ? $data['best_before_date'] : $lot->best_before_date?->toDateString(),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $lot->is_active,
        ], fn ($v) => $v !== null));

        return $lot->fresh();
    }

    public function qrLabelForLot(User $actor, string $lotId): array
    {
        $lot = InventoryLot::with('inventoryItem.catalogItem', 'inventoryItem.menuItem')->findOrFail($lotId);
        BranchAccess::assertResourceBranch($actor, $lot->inventoryItem->branch_id);

        $item = $lot->inventoryItem;

        return [
            'lot_id' => $lot->id,
            'inventory_item_id' => $item->id,
            'name' => $item->catalogItem?->name ?? $item->menuItem?->name,
            'sku' => $item->catalogItem?->sku ?? $item->menuItem?->sku,
            'batch_number' => $lot->batch_number,
            'received_at' => $lot->received_at?->toDateString(),
            'prep_date' => $lot->prep_date?->toDateString(),
            'best_before_date' => $lot->best_before_date?->toDateString(),
            'quantity' => (float) $lot->quantity,
            'unit' => $item->unit,
        ];
    }

    public function listLotMovements(User $actor, string $lotId, int $perPage = 20): LengthAwarePaginator
    {
        $lot = InventoryLot::with('inventoryItem')->findOrFail($lotId);
        BranchAccess::assertResourceBranch($actor, $lot->inventoryItem->branch_id);

        return StockMovement::where('lot_id', $lotId)
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }
}

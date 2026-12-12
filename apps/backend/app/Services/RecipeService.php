<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\PurchaseOrderLine;
use App\Models\Recipe;
use App\Models\RecipeLine;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RecipeService
{
    public function __construct(private CatalogService $catalogService) {}

    public function list(User $actor, ?string $search = null): Collection
    {
        $query = Recipe::with(['catalogItem', 'menuItem', 'menuItemVariant', 'lines.catalogItem'])
            ->where('tenant_id', $actor->tenant_id);

        if (! BranchAccess::isOwner($actor)) {
            $bid = BranchAccess::resolveListBranchId($actor, null);
            $query->where(function ($q) use ($bid): void {
                $q->whereNull('menu_item_id')
                    ->orWhereHas('menuItem', fn ($m) => $m->where('branch_id', $bid));
            });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('catalogItem', fn ($sub) => $sub->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('menuItem', fn ($sub) => $sub->where('name', 'like', "%{$search}%"));
            });
        }

        return $query->orderBy('created_at', 'desc')->get();
    }

    public function show(User $actor, string $id): Recipe
    {
        $recipe = Recipe::with(['catalogItem', 'menuItem', 'menuItemVariant', 'lines.catalogItem'])
            ->where('tenant_id', $actor->tenant_id)
            ->findOrFail($id);
        $this->ensureActorCanAccessRecipe($actor, $recipe);

        return $recipe;
    }

    /**
     * Replace the BOM for a menu item (base or a specific variant). Pass empty lines to remove.
     */
    public function replaceMenuRecipe(User $actor, string $menuItemId, ?string $menuItemVariantId, array $data): ?Recipe
    {
        return DB::transaction(function () use ($actor, $menuItemId, $menuItemVariantId, $data) {
            $q = Recipe::where('tenant_id', $actor->tenant_id)
                ->where('menu_item_id', $menuItemId);
            if ($menuItemVariantId) {
                $q->where('menu_item_variant_id', $menuItemVariantId);
            } else {
                $q->whereNull('menu_item_variant_id');
            }
            $q->delete();

            $lines = $data['lines'] ?? [];
            if (! is_array($lines) || count($lines) === 0) {
                return null;
            }

            if ($menuItemVariantId) {
                MenuItemVariant::where('tenant_id', $actor->tenant_id)
                    ->where('id', $menuItemVariantId)
                    ->where('menu_item_id', $menuItemId)
                    ->firstOrFail();
            }

            $menu = MenuItem::where('tenant_id', $actor->tenant_id)->where('id', $menuItemId)->firstOrFail();
            BranchAccess::assertResourceBranch($actor, (string) $menu->branch_id);

            return $this->create($actor, [
                'catalog_item_id'       => null,
                'menu_item_id'          => $menuItemId,
                'menu_item_variant_id'  => $menuItemVariantId,
                'yield_qty'             => $data['yield_qty'] ?? 1,
                'yield_unit'            => $data['yield_unit'] ?? 'portion',
                'instructions'        => $data['instructions'] ?? null,
                'lines'                 => $lines,
            ]);
        });
    }

    public function create(User $actor, array $data): Recipe
    {
        return DB::transaction(function () use ($actor, $data) {
            if (! empty($data['menu_item_id'])) {
                $menu = MenuItem::where('tenant_id', $actor->tenant_id)->where('id', $data['menu_item_id'])->firstOrFail();
                BranchAccess::assertResourceBranch($actor, (string) $menu->branch_id);
            }

            $recipe = Recipe::create([
                'tenant_id'              => $actor->tenant_id,
                'catalog_item_id'        => $data['catalog_item_id'] ?? null,
                'menu_item_id'           => $data['menu_item_id'] ?? null,
                'menu_item_variant_id'   => $data['menu_item_variant_id'] ?? null,
                'yield_qty'              => $data['yield_qty'] ?? 1,
                'yield_unit'             => $data['yield_unit'] ?? null,
                'instructions'           => $data['instructions'] ?? null,
            ]);

            if (!empty($data['lines'])) {
                foreach ($data['lines'] as $i => $line) {
                    RecipeLine::create([
                        'recipe_id'       => $recipe->id,
                        'catalog_item_id' => $line['catalog_item_id'],
                        'quantity'        => $line['quantity'],
                        'unit'            => $line['unit'],
                        'wastage_pct'     => $line['wastage_pct'] ?? 0,
                        'sort_order'      => $line['sort_order'] ?? $i,
                    ]);
                }
            }

            return $recipe->load(['catalogItem', 'menuItem', 'lines.catalogItem']);
        });
    }

    public function update(User $actor, string $id, array $data): Recipe
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $recipe = Recipe::where('tenant_id', $actor->tenant_id)->findOrFail($id);
            $this->ensureActorCanAccessRecipe($actor, $recipe);

            $recipe->update(array_filter([
                'yield_qty'    => $data['yield_qty'] ?? null,
                'yield_unit'   => $data['yield_unit'] ?? null,
                'instructions' => $data['instructions'] ?? null,
            ], fn ($v) => $v !== null));

            if (isset($data['lines'])) {
                $recipe->lines()->delete();
                foreach ($data['lines'] as $i => $line) {
                    RecipeLine::create([
                        'recipe_id'       => $recipe->id,
                        'catalog_item_id' => $line['catalog_item_id'],
                        'quantity'        => $line['quantity'],
                        'unit'            => $line['unit'],
                        'wastage_pct'     => $line['wastage_pct'] ?? 0,
                        'sort_order'      => $line['sort_order'] ?? $i,
                    ]);
                }
            }

            return $recipe->fresh()->load(['catalogItem', 'menuItem', 'lines.catalogItem']);
        });
    }

    public function delete(User $actor, string $id): void
    {
        $recipe = Recipe::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        $this->ensureActorCanAccessRecipe($actor, $recipe);
        $recipe->delete();
    }

    private function ensureActorCanAccessRecipe(User $actor, Recipe $recipe): void
    {
        if ((string) $recipe->tenant_id !== (string) $actor->tenant_id) {
            abort(404);
        }

        if ($recipe->menu_item_id) {
            $menu = MenuItem::query()
                ->where('tenant_id', $actor->tenant_id)
                ->where('id', $recipe->menu_item_id)
                ->first();
            if ($menu === null) {
                abort(404);
            }
            BranchAccess::assertResourceBranch($actor, (string) $menu->branch_id);
        }
    }

    /**
     * Calculate the total ingredient cost for a recipe (supports nested recipes + wastage).
     */
    public function calculateCost(string $recipeId, array &$visited = []): array
    {
        $recipe = Recipe::with('lines.catalogItem.recipe.lines')->findOrFail($recipeId);
        $visited[] = $recipeId;

        $totalCost = 0;
        $lineDetails = [];

        foreach ($recipe->lines as $line) {
            $catalogItem = $line->catalogItem;
            $costPerUnit = $this->resolveIngredientCost($catalogItem, $visited);
            $wastage = 1 + ((float) ($line->wastage_pct ?? 0) / 100);
            $lineCost = $costPerUnit !== null ? $costPerUnit * (float) $line->quantity * $wastage : null;

            $lineDetails[] = [
                'catalog_item' => $catalogItem,
                'quantity'     => $line->quantity,
                'unit'         => $line->unit,
                'wastage_pct'  => $line->wastage_pct ?? 0,
                'unit_cost'    => $costPerUnit,
                'line_cost'    => $lineCost !== null ? round($lineCost, 4) : null,
                'has_recipe'   => $catalogItem->recipe !== null,
            ];

            if ($lineCost !== null) {
                $totalCost += $lineCost;
            }
        }

        $costPerYield = $recipe->yield_qty > 0 ? $totalCost / (float) $recipe->yield_qty : $totalCost;

        return [
            'recipe'         => $recipe,
            'lines'          => $lineDetails,
            'total_cost'     => round($totalCost, 4),
            'cost_per_yield' => round($costPerYield, 4),
        ];
    }

    /**
     * Resolve cost per unit for an ingredient, preferring its own recipe cost if available.
     */
    private function resolveIngredientCost(CatalogItem $item, array &$visited): ?float
    {
        $subRecipe = $item->recipe;

        if ($subRecipe && !in_array($subRecipe->id, $visited)) {
            $subCost = $this->calculateCost($subRecipe->id, $visited);
            if ($subCost['cost_per_yield'] > 0) {
                return round($subCost['cost_per_yield'], 6);
            }
        }

        return $this->catalogService->costPerUsageUnit($item);
    }

    /**
     * Batch cost + metadata for a set of catalog items (used by the recipe form for live costing).
     */
    public function ingredientCosts(User $actor, array $catalogItemIds): array
    {
        $items = CatalogItem::with('recipe.lines')
            ->whereIn('id', $catalogItemIds)
            ->where(fn ($q) => $q->where('tenant_id', $actor->tenant_id)->orWhere('is_global', true))
            ->get();

        $latestPoCosts = PurchaseOrderLine::query()
            ->whereIn('catalog_item_id', $catalogItemIds)
            ->whereHas('purchaseOrder', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->orderByDesc('created_at')
            ->get()
            ->unique('catalog_item_id')
            ->keyBy('catalog_item_id');

        $result = [];
        foreach ($items as $item) {
            $visited = [];
            $costPerUsage = $this->resolveIngredientCost($item, $visited);
            $hasRecipe = $item->recipe !== null;
            $recipeCostPerYield = null;

            if ($hasRecipe) {
                $v2 = [];
                $sub = $this->calculateCost($item->recipe->id, $v2);
                $recipeCostPerYield = $sub['cost_per_yield'];
            }

            $catalogPurchaseCost = $item->cost_per_purchase_unit ? (float) $item->cost_per_purchase_unit : null;
            $latestPo = $latestPoCosts->get($item->id);
            $latestPoUnitCost = $latestPo ? (float) $latestPo->unit_cost : null;

            $costChangePct = null;
            if ($catalogPurchaseCost && $latestPoUnitCost && $catalogPurchaseCost > 0) {
                $costChangePct = round((($latestPoUnitCost - $catalogPurchaseCost) / $catalogPurchaseCost) * 100, 1);
            }

            $result[$item->id] = [
                'cost_per_usage_unit'    => $costPerUsage,
                'usage_unit'             => $item->usage_unit,
                'has_recipe'             => $hasRecipe,
                'recipe_cost_per_yield'  => $recipeCostPerYield,
                'latest_po_unit_cost'    => $latestPoUnitCost,
                'catalog_purchase_cost'  => $catalogPurchaseCost,
                'cost_change_pct'        => $costChangePct,
            ];
        }

        return $result;
    }
}

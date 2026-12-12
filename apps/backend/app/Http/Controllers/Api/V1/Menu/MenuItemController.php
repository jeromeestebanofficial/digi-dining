<?php

namespace App\Http\Controllers\Api\V1\Menu;

use App\Http\Controllers\Controller;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\TaxRate;
use App\Services\RecipeService;
use App\Support\BranchAccess;
use App\Support\MenuCache;
use App\Support\MenuMediaDeletion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MenuItemController extends Controller
{
    public function __construct(private RecipeService $recipeService) {}

    /**
     * GET /v1/menu/items
     *
     * Query:
     *  - branch_id, category_id — filters
     *  - full=1 — shorthand for include=variants,modifier_groups (one response for POS; avoids per-item GET)
     *  - include=variants,modifier_groups,recipes — comma-separated; eager-loads nested relations (no N+1)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = BranchAccess::resolveListBranchId($user, $request->query('branch_id'));
        $categoryId = $request->query('category_id');

        $includeRaw = (string) $request->query('include', '');
        $parts = array_filter(array_map('trim', explode(',', $includeRaw)));
        $wantFull = $request->boolean('full');
        $wantVariants = $wantFull || in_array('variants', $parts, true);
        $wantModifierGroups = $wantFull || in_array('modifier_groups', $parts, true);
        $wantRecipes = in_array('recipes', $parts, true);

        $with = ['category'];
        if ($wantVariants || $wantRecipes) {
            $with[] = 'variants';
            if ($wantRecipes) {
                $with[] = 'variants.recipe.lines.catalogItem.supplier';
            }
        }
        if ($wantModifierGroups) {
            $with[] = 'modifierGroups.modifiers';
        }
        if ($wantRecipes) {
            $with[] = 'recipes.lines.catalogItem.supplier';
        }

        $query = MenuItem::where('tenant_id', $user->tenant_id)
            ->with($with)
            ->orderBy('sort_order');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }

        if ($branchId === null || $branchId === '') {
            return response()->json(['data' => $query->get()]);
        }

        $data = MenuCache::remember(
            $user->tenant_id,
            $branchId,
            'items.index',
            [
                'category_id' => $categoryId,
                'full' => $wantFull,
                'variants' => $wantVariants,
                'modifier_groups' => $wantModifierGroups,
                'recipes' => $wantRecipes,
            ],
            fn () => $query->get()
        );

        $ttl = max(1, (int) config('pos.menu_cache_ttl_seconds', 60));

        return response()->json(['data' => $data])
            ->header('Cache-Control', "private, max-age={$ttl}");
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate(array_merge([
            'branch_id' => ['nullable', 'string'],
            'category_id' => ['required', 'string', 'exists:menu_categories,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'base_price' => ['required', 'numeric', 'min:0'],
            'image_path' => ['nullable', 'string', 'max:500'],
            'sku' => ['nullable', 'string', 'max:100'],
            'is_active' => ['boolean'],
            'is_out_of_stock' => ['boolean'],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_until' => ['nullable', 'date_format:H:i'],
            'available_days' => ['nullable', 'array'],
            'available_days.*' => ['string', 'in:mon,tue,wed,thu,fri,sat,sun'],
            'sort_order' => ['nullable', 'integer'],
            'tax_rate_id' => ['nullable', 'string', 'exists:tax_rates,id'],
            'tax_group_id' => ['nullable', 'string', 'exists:tax_groups,id'],
            'prep_station' => ['nullable', 'string', 'max:50', 'in:kitchen,bar,grill,pastry'],
            'variants' => ['nullable', 'array'],
            'variants.*.name' => ['required', 'string', 'max:100'],
            'variants.*.price_adjustment' => ['required', 'numeric'],
            'variants.*.sku' => ['nullable', 'string'],
            'variants.*.is_active' => ['boolean'],
        ], self::recipeValidationRules('recipe'), self::variantRecipeValidationRules()));

        if (! empty($validated['variants'])) {
            self::assertVariantAdjustmentsNonNegative((float) $validated['base_price'], $validated['variants']);
        }

        $category = MenuCategory::where('tenant_id', $user->tenant_id)
            ->where('id', $validated['category_id'])
            ->firstOrFail();

        BranchAccess::assertResourceBranch($user, $category->branch_id);

        $branchId = $validated['branch_id'] ?? $user->branch_id ?? $category->branch_id;

        if ((string) $branchId !== (string) $category->branch_id) {
            return response()->json(['message' => 'branch_id must match the category branch.'], 422);
        }

        if (! empty($validated['tax_rate_id'])) {
            $tax = TaxRate::where('tenant_id', $user->tenant_id)->where('id', $validated['tax_rate_id'])->firstOrFail();
            if ((string) $tax->branch_id !== (string) $branchId) {
                return response()->json(['message' => 'tax_rate_id must belong to the same branch as this item.'], 422);
            }
        }

        $itemPayload = collect($validated)
            ->except(['variants', 'recipe'])
            ->merge([
                'tenant_id' => $user->tenant_id,
                'branch_id' => $branchId,
                'is_active' => $validated['is_active'] ?? true,
                'is_out_of_stock' => $validated['is_out_of_stock'] ?? false,
                'sort_order' => $validated['sort_order'] ?? 0,
            ])
            ->all();

        $item = MenuItem::create($itemPayload);

        $base = (float) $item->base_price;

        if (! empty($validated['variants'])) {
            foreach ($validated['variants'] as $i => $v) {
                $adj = (float) $v['price_adjustment'];
                MenuItemVariant::create([
                    'tenant_id' => $user->tenant_id,
                    'branch_id' => $branchId,
                    'menu_item_id' => $item->id,
                    'name' => $v['name'],
                    'price_adjustment' => number_format($adj, 2, '.', ''),
                    'price' => self::effectiveVariantPrice($base, $adj),
                    'sku' => $v['sku'] ?? null,
                    'is_active' => $v['is_active'] ?? true,
                    'sort_order' => $i,
                ]);
            }
        }

        if (array_key_exists('recipe', $validated)) {
            $this->recipeService->replaceMenuRecipe($user, (string) $item->id, null, $validated['recipe'] ?? ['lines' => []]);
        }

        if (! empty($validated['variants'])) {
            $ordered = $item->variants()->orderBy('sort_order')->get();
            foreach ($validated['variants'] as $i => $v) {
                if (! array_key_exists('recipe', $v) || ! is_array($v['recipe'])) {
                    continue;
                }
                $variantRow = $ordered[$i] ?? null;
                if ($variantRow) {
                    $this->recipeService->replaceMenuRecipe($user, (string) $item->id, (string) $variantRow->id, $v['recipe']);
                }
            }
        }

        MenuCache::invalidateBranch($user->tenant_id, $branchId);

        return response()->json(['data' => $item->fresh()->load([
            'variants.recipe.lines.catalogItem',
            'recipes.lines.catalogItem',
            'category',
            'taxRate',
        ])], 201);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function recipeValidationRules(string $prefix): array
    {
        return [
            $prefix => ['nullable', 'array'],
            "{$prefix}.yield_qty" => ['nullable', 'numeric', 'min:0.001'],
            "{$prefix}.yield_unit" => ['nullable', 'string', 'max:30'],
            "{$prefix}.instructions" => ['nullable', 'string'],
            "{$prefix}.lines" => ['nullable', 'array'],
            "{$prefix}.lines.*.catalog_item_id" => ['required', 'string', 'exists:inventory_catalog,id'],
            "{$prefix}.lines.*.quantity" => ['required', 'numeric', 'min:0.001'],
            "{$prefix}.lines.*.unit" => ['required', 'string', 'max:30'],
            "{$prefix}.lines.*.wastage_pct" => ['nullable', 'numeric', 'min:0', 'max:99'],
            "{$prefix}.lines.*.sort_order" => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @param  array<int, array{name?: string, price_adjustment?: float|int|string, ...}>  $variants
     */
    private static function assertVariantAdjustmentsNonNegative(float $basePrice, array $variants): void
    {
        foreach ($variants as $idx => $v) {
            $adj = (float) ($v['price_adjustment'] ?? 0);
            if ($basePrice + $adj < 0) {
                throw ValidationException::withMessages([
                    "variants.{$idx}.price_adjustment" => ['Base price plus this adjustment cannot be negative.'],
                ]);
            }
        }
    }

    private static function effectiveVariantPrice(float $base, float $adjustment): string
    {
        return number_format(round($base + $adjustment, 2), 2, '.', '');
    }

    private static function variantRecipeValidationRules(): array
    {
        return [
            'variants.*.recipe' => ['nullable', 'array'],
            'variants.*.recipe.yield_qty' => ['nullable', 'numeric', 'min:0.001'],
            'variants.*.recipe.yield_unit' => ['nullable', 'string', 'max:30'],
            'variants.*.recipe.instructions' => ['nullable', 'string'],
            'variants.*.recipe.lines' => ['nullable', 'array'],
            'variants.*.recipe.lines.*.catalog_item_id' => ['required', 'string', 'exists:inventory_catalog,id'],
            'variants.*.recipe.lines.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'variants.*.recipe.lines.*.unit' => ['required', 'string', 'max:30'],
            'variants.*.recipe.lines.*.wastage_pct' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'variants.*.recipe.lines.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function show(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $item = MenuItem::where('tenant_id', $user->tenant_id)
            ->with([
                'category',
                'variants.recipe.lines.catalogItem',
                'recipes.lines.catalogItem',
                'modifierGroups.modifiers',
                'taxRate',
            ])
            ->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $item->branch_id);

        return response()->json(['data' => $item]);
    }

    public function update(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $item = MenuItem::where('tenant_id', $user->tenant_id)->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $item->branch_id);

        $validated = $request->validate(array_merge([
            'category_id' => ['sometimes', 'string', 'exists:menu_categories,id'],
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'base_price' => ['sometimes', 'numeric', 'min:0'],
            'image_path' => ['nullable', 'string', 'max:500'],
            'sku' => ['nullable', 'string', 'max:100'],
            'is_active' => ['boolean'],
            'is_out_of_stock' => ['boolean'],
            'available_from' => ['nullable', 'date_format:H:i'],
            'available_until' => ['nullable', 'date_format:H:i'],
            'available_days' => ['nullable', 'array'],
            'available_days.*' => ['string', 'in:mon,tue,wed,thu,fri,sat,sun'],
            'sort_order' => ['nullable', 'integer'],
            'tax_rate_id' => ['nullable', 'string', 'exists:tax_rates,id'],
            'tax_group_id' => ['nullable', 'string', 'exists:tax_groups,id'],
            'prep_station' => ['nullable', 'string', 'max:50', 'in:kitchen,bar,grill,pastry'],
            'variants' => ['nullable', 'array'],
            'variants.*.id' => ['nullable', 'string'],
            'variants.*.name' => ['required', 'string', 'max:100'],
            'variants.*.price_adjustment' => ['required', 'numeric'],
            'variants.*.sku' => ['nullable', 'string'],
            'variants.*.is_active' => ['boolean'],
        ], self::recipeValidationRules('recipe'), self::variantRecipeValidationRules()));

        if (array_key_exists('category_id', $validated)) {
            $cat = MenuCategory::where('tenant_id', $user->tenant_id)
                ->where('id', $validated['category_id'])
                ->firstOrFail();
            if ((string) $cat->branch_id !== (string) $item->branch_id) {
                return response()->json(['message' => 'category_id must belong to the same branch as this item.'], 422);
            }
            BranchAccess::assertResourceBranch($user, $cat->branch_id);
        }

        if (array_key_exists('tax_rate_id', $validated) && $validated['tax_rate_id'] !== null && $validated['tax_rate_id'] !== '') {
            $tax = TaxRate::where('tenant_id', $user->tenant_id)->where('id', $validated['tax_rate_id'])->firstOrFail();
            if ((string) $tax->branch_id !== (string) $item->branch_id) {
                return response()->json(['message' => 'tax_rate_id must belong to the same branch as this item.'], 422);
            }
        }

        $itemFields = collect($validated)->except(['id', 'tenant_id', 'branch_id', 'variants', 'recipe'])->toArray();

        if (array_key_exists('image_path', $itemFields)) {
            MenuMediaDeletion::deleteReplacedObject(
                (string) $user->tenant_id,
                $item->getRawOriginal('image_path'),
                $itemFields['image_path'] ?? null,
            );
        }

        $item->update($itemFields);
        $item->refresh();

        if (array_key_exists('variants', $validated) && is_array($validated['variants'])) {
            self::assertVariantAdjustmentsNonNegative((float) $item->base_price, $validated['variants']);

            $incomingIds = collect($validated['variants'])->pluck('id')->filter()->all();

            // Delete removed variants
            $item->variants()->whereNotIn('id', $incomingIds)->delete();

            $base = (float) $item->base_price;

            foreach ($validated['variants'] as $i => $v) {
                $adj = (float) $v['price_adjustment'];
                $effPrice = self::effectiveVariantPrice($base, $adj);
                $adjStr = number_format($adj, 2, '.', '');

                if (! empty($v['id'])) {
                    MenuItemVariant::where('id', $v['id'])
                        ->where('menu_item_id', $item->id)
                        ->update([
                            'name' => $v['name'],
                            'price_adjustment' => $adjStr,
                            'price' => $effPrice,
                            'sku' => $v['sku'] ?? null,
                            'is_active' => $v['is_active'] ?? true,
                            'sort_order' => $i,
                        ]);
                } else {
                    MenuItemVariant::create([
                        'tenant_id' => $user->tenant_id,
                        'branch_id' => $item->branch_id,
                        'menu_item_id' => $item->id,
                        'name' => $v['name'],
                        'price_adjustment' => $adjStr,
                        'price' => $effPrice,
                        'sku' => $v['sku'] ?? null,
                        'is_active' => $v['is_active'] ?? true,
                        'sort_order' => $i,
                    ]);
                }
            }
        }

        if (array_key_exists('recipe', $validated)) {
            $this->recipeService->replaceMenuRecipe($user, (string) $item->id, null, $validated['recipe'] ?? ['lines' => []]);
        }

        if (array_key_exists('variants', $validated) && is_array($validated['variants'])) {
            $ordered = $item->variants()->orderBy('sort_order')->get();
            foreach ($validated['variants'] as $i => $v) {
                if (! array_key_exists('recipe', $v) || ! is_array($v['recipe'])) {
                    continue;
                }
                $variantRow = $ordered[$i] ?? null;
                if ($variantRow) {
                    $this->recipeService->replaceMenuRecipe($user, (string) $item->id, (string) $variantRow->id, $v['recipe']);
                }
            }
        }

        MenuCache::invalidateBranch($user->tenant_id, $item->branch_id);

        return response()->json(['data' => $item->fresh()->load([
            'variants.recipe.lines.catalogItem',
            'recipes.lines.catalogItem',
            'category',
            'taxRate',
        ])]);
    }

    public function destroy(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $item = MenuItem::where('tenant_id', $user->tenant_id)->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $item->branch_id);

        $item->delete();
        MenuCache::invalidateBranch($user->tenant_id, $item->branch_id);

        return response()->json(['message' => 'Item deleted.']);
    }

    public function toggle(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $item = MenuItem::where('tenant_id', $user->tenant_id)->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $item->branch_id);

        $request->validate([
            'field' => ['required', 'in:is_active,is_out_of_stock'],
        ]);

        $field = $request->input('field');
        $item->update([$field => ! $item->$field]);
        MenuCache::invalidateBranch($user->tenant_id, $item->branch_id);

        return response()->json(['data' => $item]);
    }

    public function bulkToggle(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['string'],
            'field' => ['required', 'in:is_active,is_out_of_stock'],
            'value' => ['required', 'boolean'],
        ]);

        $q = MenuItem::where('tenant_id', $user->tenant_id)
            ->whereIn('id', $request->ids);

        if (! BranchAccess::isOwner($user)) {
            if ($user->branch_id === null || $user->branch_id === '') {
                abort(403, 'No branch assignment for this account.');
            }
            $q->where('branch_id', $user->branch_id);
        }

        $branchIds = (clone $q)->pluck('branch_id')->filter()->unique()->values();
        $q->update([$request->field => $request->value]);

        foreach ($branchIds as $branchId) {
            MenuCache::invalidateBranch($user->tenant_id, (string) $branchId);
        }

        return response()->json(['message' => 'Items updated.']);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Menu;

use App\Http\Controllers\Controller;
use App\Models\MenuCategory;
use App\Support\BranchAccess;
use App\Support\MenuCache;
use App\Support\MenuMediaDeletion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MenuCategoryController extends Controller
{
    /**
     * GET /v1/menu/categories?branch_id=&with_items=1
     *
     * Queries:
     *  - 1 SELECT for categories (tenant scope auto-applied)
     *  - 1 subquery for items_count (withCount)
     *  - If with_items: +1 SELECT for all items (eager loaded, NOT N+1)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = BranchAccess::resolveListBranchId($user, $request->query('branch_id'));

        $query = MenuCategory::query()
            ->withCount('items')
            ->orderBy('sort_order');

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', $branchId);
        }

        // Optional: include items in the same response to save a round-trip.
        // Frontend can call GET /categories?with_items=1 instead of 2 separate calls.
        if ($request->boolean('with_items')) {
            $query->with(['items' => fn ($q) => $q->orderBy('sort_order')]);
        }

        if ($branchId === null || $branchId === '') {
            return response()->json(['data' => $query->get()]);
        }

        $withItems = $request->boolean('with_items');
        $data = MenuCache::remember(
            $user->tenant_id,
            $branchId,
            'categories.index',
            ['with_items' => $withItems],
            fn () => $query->get()
        );

        $ttl = max(1, (int) config('pos.menu_cache_ttl_seconds', 60));

        return response()->json(['data' => $data])
            ->header('Cache-Control', "private, max-age={$ttl}");
    }

    /**
     * POST /v1/menu/categories
     *
     * Queries: 1 INSERT
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'branch_id'   => ['nullable', 'string'],
            'name'        => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'image_path'  => ['nullable', 'string', 'max:2048'],
            'sort_order'  => ['nullable', 'integer'],
            'is_active'   => ['boolean'],
        ]);

        $branchId = $validated['branch_id'] ?? $user->branch_id;

        if (! $branchId) {
            return response()->json(['message' => 'branch_id is required.'], 422);
        }

        BranchAccess::assertResourceBranch($user, (string) $branchId);

        $category = MenuCategory::create([
            'branch_id'  => $branchId,
            'name'       => $validated['name'],
            'description' => $validated['description'] ?? null,
            'image_path' => $validated['image_path'] ?? null,
            'is_active'  => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        MenuCache::invalidateBranch($user->tenant_id, $branchId);

        return response()->json(['data' => $category], 201);
    }

    /**
     * GET /v1/menu/categories/{id}
     *
     * Queries: 1 SELECT category + 1 SELECT items (eager loaded)
     */
    public function show(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $category = MenuCategory::query()
            ->with(['items' => fn ($q) => $q->orderBy('sort_order')])
            ->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $category->branch_id);

        return response()->json(['data' => $category]);
    }

    /**
     * PUT /v1/menu/categories/{id}
     *
     * Queries: 1 SELECT + 1 UPDATE
     */
    public function update(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $category = MenuCategory::query()->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $category->branch_id);

        $validated = $request->validate([
            'name'        => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'image_path'  => ['nullable', 'string', 'max:2048'],
            'sort_order'  => ['nullable', 'integer'],
            'is_active'   => ['boolean'],
        ]);

        if (array_key_exists('image_path', $validated)) {
            MenuMediaDeletion::deleteReplacedObject(
                (string) $user->tenant_id,
                $category->getRawOriginal('image_path'),
                $validated['image_path'],
            );
        }

        $category->update($validated);
        MenuCache::invalidateBranch($user->tenant_id, $category->branch_id);

        return response()->json(['data' => $category]);
    }

    /**
     * DELETE /v1/menu/categories/{id}
     *
     * Queries: 1 SELECT + 1 UPDATE (soft delete)
     */
    public function destroy(string $id, Request $request): JsonResponse
    {
        $user = $request->user();

        $category = MenuCategory::query()->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $category->branch_id);

        $category->delete();
        MenuCache::invalidateBranch($user->tenant_id, $category->branch_id);

        return response()->json(['message' => 'Category deleted.']);
    }

    /**
     * POST /v1/menu/categories/reorder
     *
     * Single bulk UPDATE via CASE/WHEN — replaces N individual UPDATEs.
     *
     * Queries: 1 UPDATE (regardless of how many categories)
     */
    public function reorder(Request $request): JsonResponse
    {
        $request->validate([
            'items'              => ['required', 'array', 'min:1'],
            'items.*.id'         => ['required', 'string'],
            'items.*.sort_order' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $items = collect($request->items);
        $ids = $items->pluck('id')->all();
        $tenantId = $user->tenant_id;

        $uniqueIds = array_values(array_unique($ids));
        $scopeQuery = MenuCategory::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $uniqueIds);

        if (! BranchAccess::isOwner($user)) {
            if ($user->branch_id === null || $user->branch_id === '') {
                abort(403, 'No branch assignment for this account.');
            }
            $scopeQuery->where('branch_id', $user->branch_id);
        }

        $matched = $scopeQuery->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $expected = collect($uniqueIds)->map(fn ($id) => (string) $id)->sort()->values()->all();

        if ($matched !== $expected) {
            abort(403, 'One or more categories are not accessible for your account.');
        }

        $branchIds = MenuCategory::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $uniqueIds)
            ->pluck('branch_id')
            ->filter()
            ->unique()
            ->values();

        // Build a single CASE/WHEN UPDATE instead of N queries in a loop.
        $cases = [];
        $caseBindings = [];

        foreach ($items as $item) {
            $cases[] = 'WHEN id = ? THEN ?';
            $caseBindings[] = $item['id'];
            $caseBindings[] = $item['sort_order'];
        }

        $casesSql = implode(' ', $cases);

        // Bindings order must match SQL placeholder order: CASE/WHEN pairs → IN list → tenant_id.
        $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
        $bindings = array_merge($caseBindings, $uniqueIds, [$tenantId]);

        DB::update(
            "UPDATE menu_categories SET sort_order = CASE {$casesSql} END, updated_at = NOW() WHERE id IN ({$placeholders}) AND tenant_id = ?",
            $bindings
        );

        foreach ($branchIds as $branchId) {
            MenuCache::invalidateBranch($tenantId, (string) $branchId);
        }

        return response()->json(['message' => 'Order updated.']);
    }
}

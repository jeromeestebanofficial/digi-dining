<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\RecipeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecipeController extends Controller
{
    public function __construct(private RecipeService $service) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->list($request->user(), $request->query('search')),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'catalog_item_id'          => 'required_without:menu_item_id|nullable|string|exists:inventory_catalog,id',
            'menu_item_id'             => 'required_without:catalog_item_id|nullable|string|exists:menu_items,id',
            'menu_item_variant_id'      => 'nullable|string|exists:menu_item_variants,id',
            'yield_qty'                => 'nullable|numeric|min:0.001',
            'yield_unit'               => 'nullable|string|max:30',
            'instructions'             => 'nullable|string',
            'lines'                    => 'nullable|array',
            'lines.*.catalog_item_id'  => 'required|string|exists:inventory_catalog,id',
            'lines.*.quantity'         => 'required|numeric|min:0.001',
            'lines.*.unit'             => 'required|string|max:30',
            'lines.*.wastage_pct'      => 'nullable|numeric|min:0|max:99',
            'lines.*.sort_order'       => 'nullable|integer|min:0',
        ]);

        $recipe = $this->service->create($request->user(), $request->all());
        return response()->json(['message' => 'Recipe created.', 'data' => $recipe], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'yield_qty'                => 'nullable|numeric|min:0.001',
            'yield_unit'               => 'nullable|string|max:30',
            'instructions'             => 'nullable|string',
            'lines'                    => 'nullable|array',
            'lines.*.catalog_item_id'  => 'required|string|exists:inventory_catalog,id',
            'lines.*.quantity'         => 'required|numeric|min:0.001',
            'lines.*.unit'             => 'required|string|max:30',
            'lines.*.wastage_pct'      => 'nullable|numeric|min:0|max:99',
            'lines.*.sort_order'       => 'nullable|integer|min:0',
        ]);

        $recipe = $this->service->update($request->user(), $id, $request->all());
        return response()->json(['message' => 'Updated.', 'data' => $recipe]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->service->delete($request->user(), $id);
        return response()->json(['message' => 'Recipe deleted.']);
    }

    public function cost(Request $request, string $id): JsonResponse
    {
        $recipe = $this->service->show($request->user(), $id);

        return response()->json(['data' => $this->service->calculateCost($recipe->id)]);
    }

    public function ingredientCosts(Request $request): JsonResponse
    {
        $request->validate([
            'catalog_item_ids'   => 'required|array|min:1',
            'catalog_item_ids.*' => 'required|string',
        ]);

        $data = $this->service->ingredientCosts($request->user(), $request->input('catalog_item_ids'));

        return response()->json(['data' => $data]);
    }
}

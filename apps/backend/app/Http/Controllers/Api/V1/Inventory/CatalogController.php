<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\CatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function __construct(private CatalogService $service) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->service->list(
            $request->user(),
            $request->query('type'),
            $request->query('search'),
            (int) $request->query('per_page', 25),
        );
        return response()->json($items);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'supplier_id'            => 'nullable|string|exists:suppliers,id',
            'name'                   => 'required|string|max:255',
            'sku'                    => 'nullable|string|max:100',
            'image_path'             => 'nullable|string|max:500',
            'item_type'              => 'required|in:raw_ingredient,wip,finished_good,supplies',
            'category'               => 'nullable|string|max:100',
            'description'            => 'nullable|string',
            'storage_location'       => 'nullable|string|max:255',
            'purchase_unit'          => 'nullable|string|max:30',
            'usage_unit'             => 'nullable|string|max:30',
            'cost_per_purchase_unit' => 'nullable|numeric|min:0',
            'is_global'              => 'nullable|boolean',
        ]);

        $item = $this->service->create($request->user(), $request->all());
        return response()->json(['message' => 'Catalog item created.', 'data' => $item], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'supplier_id'            => 'nullable|string|exists:suppliers,id',
            'name'                   => 'nullable|string|max:255',
            'sku'                    => 'nullable|string|max:100',
            'image_path'             => 'nullable|string|max:500',
            'item_type'              => 'nullable|in:raw_ingredient,wip,finished_good,supplies',
            'category'               => 'nullable|string|max:100',
            'description'            => 'nullable|string',
            'storage_location'       => 'nullable|string|max:255',
            'purchase_unit'          => 'nullable|string|max:30',
            'usage_unit'             => 'nullable|string|max:30',
            'cost_per_purchase_unit' => 'nullable|numeric|min:0',
        ]);

        $item = $this->service->update($id, $request->only([
            'supplier_id', 'name', 'sku', 'image_path', 'item_type', 'category',
            'description', 'storage_location', 'purchase_unit', 'usage_unit', 'cost_per_purchase_unit',
        ]));

        return response()->json(['message' => 'Updated.', 'data' => $item]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->service->delete($id);
        return response()->json(['message' => 'Catalog item deleted.']);
    }

    /* ── UOM Conversions ── */

    public function conversions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->listConversions(
                $request->user()->tenant_id,
                $request->query('catalog_item_id')
            ),
        ]);
    }

    public function storeConversion(Request $request): JsonResponse
    {
        $request->validate([
            'catalog_item_id' => 'nullable|string|exists:inventory_catalog,id',
            'from_unit'       => 'required|string|max:30',
            'to_unit'         => 'required|string|max:30',
            'factor'          => 'required|numeric|min:0.000001',
            'is_global'       => 'nullable|boolean',
        ]);

        $conversion = $this->service->createConversion($request->user(), $request->all());
        return response()->json(['message' => 'Conversion created.', 'data' => $conversion], 201);
    }

    public function destroyConversion(string $id): JsonResponse
    {
        $this->service->deleteConversion($id);
        return response()->json(['message' => 'Conversion deleted.']);
    }

    public function costPerUsageUnit(string $id): JsonResponse
    {
        $item = $this->service->show($id);
        $cost = $this->service->costPerUsageUnit($item);
        return response()->json(['data' => ['cost_per_usage_unit' => $cost]]);
    }

    public function importGlobal(Request $request): JsonResponse
    {
        $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'string|exists:inventory_catalog,id',
        ]);

        $imported = $this->service->importGlobalItems($request->user(), $request->ids);
        return response()->json(['message' => "Imported {$imported->count()} items.", 'data' => $imported]);
    }
}

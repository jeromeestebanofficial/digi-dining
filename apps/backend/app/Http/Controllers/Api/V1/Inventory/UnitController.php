<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\UnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UnitController extends Controller
{
    public function __construct(private UnitService $service) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->list($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'from_unit'       => 'required|string|max:30',
            'to_unit'         => 'required|string|max:30',
            'factor'          => 'required|numeric|min:0.000001',
            'catalog_item_id' => 'nullable|string|exists:inventory_catalog,id',
            'is_global'       => 'nullable|boolean',
        ]);

        $conversion = $this->service->create($request->user(), $request->all());
        return response()->json(['message' => 'Unit conversion created.', 'data' => $conversion], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'from_unit' => 'nullable|string|max:30',
            'to_unit'   => 'nullable|string|max:30',
            'factor'    => 'nullable|numeric|min:0.000001',
        ]);

        $conversion = $this->service->update($id, $request->only(['from_unit', 'to_unit', 'factor']));
        return response()->json(['message' => 'Updated.', 'data' => $conversion]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->service->delete($id);
        return response()->json(['message' => 'Conversion deleted.']);
    }
}

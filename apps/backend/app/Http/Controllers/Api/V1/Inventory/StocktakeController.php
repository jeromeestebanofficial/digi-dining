<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Services\StocktakeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StocktakeController extends Controller
{
    public function __construct(
        private readonly StocktakeService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'branch_id' => ['required', 'string'],
            'status'    => ['nullable', 'string'],
        ]);

        $data = $this->service->listForBranch(
            $request->user(),
            $request->branch_id,
            $request->status,
        );

        return response()->json(['data' => $data]);
    }

    public function pending(Request $request): JsonResponse
    {
        $request->validate([
            'branch_id' => ['required', 'string'],
        ]);

        $data = $this->service->pendingApproval($request->user(), $request->branch_id);

        return response()->json(['data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'branch_id'    => ['required', 'string'],
            'mode'         => ['nullable', Rule::in(['blind', 'guided'])],
            'location_key' => ['nullable', 'string', 'max:160'],
            'title'        => ['nullable', 'string', 'max:200'],
            'group_id'     => ['nullable', 'string', 'max:36'],
        ]);

        $session = $this->service->create($request->user(), $request->all());

        return response()->json(['message' => 'Stocktake session created.', 'data' => $session], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'lines'                         => ['required', 'array', 'min:1'],
            'lines.*.inventory_item_id'     => ['required', 'string'],
            'lines.*.inventory_lot_id'      => ['nullable', 'string', 'max:36'],
            'lines.*.counted'               => ['required', 'numeric', 'min:0'],
            'lines.*.batch_label'           => ['nullable', 'string', 'max:120'],
        ]);

        $session = $this->service->saveDraftLines($request->user(), $id, $request->lines);

        return response()->json(['message' => 'Draft saved.', 'data' => $session]);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $session = $this->service->submit($request->user(), $id);

        return response()->json(['message' => 'Submitted for approval.', 'data' => $session]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $session = $this->service->approve($request->user(), $id);

        return response()->json(['message' => 'Stocktake approved and stock updated.', 'data' => $session]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $session = $this->service->reject($request->user(), $id);

        return response()->json(['message' => 'Stocktake rejected.', 'data' => $session]);
    }
}

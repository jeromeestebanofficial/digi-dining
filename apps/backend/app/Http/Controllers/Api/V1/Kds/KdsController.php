<?php

namespace App\Http\Controllers\Api\V1\Kds;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\ActiveBranch;
use App\Support\OrderSerializer;
use App\Support\SyncConcurrency;
use App\Support\Validation\TenantBranchRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class KdsController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    public function queue(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $orders = $this->orders->kdsQueue($branchId, (string) $user->tenant_id);

        // KDS data is real-time — prevent any proxy or browser from caching the queue.
        return response()->json([
            'data' => $orders->map(fn (Order $o) => OrderSerializer::kdsToArray($o)),
        ])->header('Cache-Control', 'no-store');
    }

    public function advance(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($id);

        // Optimistic concurrency: if a peer already advanced this order from
        // received → preparing on another KDS, return the canonical state with 409.
        SyncConcurrency::assertVersion(
            $order,
            SyncConcurrency::expectedVersion($request),
            fn ($o) => OrderSerializer::toArray($o),
        );

        try {
            $order = $this->orders->advanceToNextStatus($order, $user);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['order' => [$e->getMessage()]]);
        }

        return response()->json(['data' => OrderSerializer::toArray($order)]);
    }
}

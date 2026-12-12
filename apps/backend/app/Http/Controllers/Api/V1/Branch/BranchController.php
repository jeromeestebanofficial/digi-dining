<?php

namespace App\Http\Controllers\Api\V1\Branch;

use App\Http\Controllers\Controller;
use App\Http\Requests\Branch\StoreBranchRequest;
use App\Http\Requests\Branch\UpdateBranchRequest;
use App\Models\Branch;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\StorefrontBranchResolver;

class BranchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = request()->user();
        $tenantId = $user?->tenant_id;
        if (!$tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $user->loadMissing('role');

        $query = Branch::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('name');

        $isStaffTransferScope = $request->query('scope') === 'staff_transfer' && $user->hasPermission('staff.transfer');

        if (! $isStaffTransferScope && ! empty($user->branch_id) && $user->role?->name !== 'owner') {
            $query->where('id', $user->branch_id);
        }

        return response()->json([
            'data' => $query->get(),
        ]);
    }

    public function store(StoreBranchRequest $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user?->tenant_id;
        if (!$tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $data = $request->validated();
        if (empty($data['storefront_slug'])) {
            unset($data['storefront_slug']);
        } else {
            $data['storefront_slug'] = strtolower(trim((string) $data['storefront_slug']));
        }

        $branch = Branch::create([
            ...$data,
            'tenant_id'               => $tenantId,
            'is_active'               => (bool) ($data['is_active'] ?? true),
            'currency'                => strtoupper((string) $data['currency']),
            'country'                 => strtoupper((string) $data['country']),
            'exchange_rate_strategy'  => $data['exchange_rate_strategy'] ?? 'per_transaction',
        ]);

        return response()->json([
            'message' => 'Branch created successfully.',
            'data' => $branch,
        ], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branch = Branch::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $branch->id);

        return response()->json(['data' => $branch]);
    }

    public function update(UpdateBranchRequest $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branch = Branch::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $branch->id);

        $data = $request->validated();

        // Currency is immutable once the branch has processed any order
        if (isset($data['currency'])) {
            if ($branch->currency_locked_at !== null) {
                return response()->json([
                    'message' => 'Branch currency cannot be changed after the first order has been processed.',
                    'errors'  => ['currency' => ['Currency is locked and cannot be changed.']],
                ], 422);
            }
            $data['currency'] = strtoupper($data['currency']);
        }

        if (isset($data['country'])) {
            $data['country'] = strtoupper($data['country']);
        }
        if (isset($data['is_active'])) {
            $data['is_active'] = (bool) $data['is_active'];
        }
        if (isset($data['storefront_slug'])) {
            $data['storefront_slug'] = strtolower(trim((string) $data['storefront_slug']));
        }

        $branch->update($data);

        StorefrontBranchResolver::forgetPublicPayloadCache((string) $branch->tenant_id, (string) $branch->id);

        return response()->json([
            'message' => 'Branch updated successfully.',
            'data'    => $branch->fresh(),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branch = Branch::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $branch->id);
        StorefrontBranchResolver::forgetPublicPayloadCache((string) $branch->tenant_id, (string) $branch->id);
        $branch->delete();

        return response()->json(['message' => 'Branch deleted successfully.']);
    }
}

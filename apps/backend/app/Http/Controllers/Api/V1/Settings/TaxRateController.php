<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\TaxRate;
use App\Support\ActiveBranch;
use App\Support\BranchAccess;
use App\Support\Validation\TenantBranchRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxRateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchFilter = BranchAccess::resolveListBranchId($user, $request->query('branch_id'));

        $query = TaxRate::where('tenant_id', $user->tenant_id);
        if ($branchFilter !== null) {
            $query->where('branch_id', $branchFilter);
        }

        return response()->json(['data' => $query->orderBy('sort_order')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'branch_id' => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $user->tenant_id)],
            'name' => 'required|string|max:100',
            'rate' => 'required|numeric|min:0|max:1',
            'type' => 'required|in:inclusive,exclusive',
            'category' => 'in:tax,fee',
            'application' => 'in:all,dine_in,takeaway,delivery',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ]);

        BranchAccess::assertResourceBranch($user, (string) $data['branch_id']);

        $tax = TaxRate::create([
            'tenant_id' => $user->tenant_id,
            'branch_id' => $data['branch_id'],
            'name' => $data['name'],
            'rate' => $data['rate'],
            'type' => $data['type'],
            'category' => $data['category'] ?? 'tax',
            'application' => $data['application'] ?? 'all',
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        return response()->json(['data' => $tax, 'message' => 'Tax rate created.'], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $tax = TaxRate::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $tax->branch_id);

        $data = $request->validate([
            'name' => 'sometimes|string|max:100',
            'rate' => 'sometimes|numeric|min:0|max:1',
            'type' => 'sometimes|in:inclusive,exclusive',
            'category' => 'sometimes|in:tax,fee',
            'application' => 'sometimes|in:all,dine_in,takeaway,delivery',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ]);

        $tax->update($data);

        return response()->json(['data' => $tax->fresh(), 'message' => 'Tax rate updated.']);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $tax = TaxRate::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $tax->branch_id);
        $tax->delete();

        return response()->json(['message' => 'Tax rate deleted.']);
    }

    public function activeBranchRates(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $rates = TaxRate::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return response()->json(['data' => $rates]);
    }
}

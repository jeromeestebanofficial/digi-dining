<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\TaxGroup;
use App\Support\BranchAccess;
use App\Models\TaxRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $branchFilter = BranchAccess::resolveListBranchId($user, $request->query('branch_id'));

        $query = TaxGroup::with('rates')
            ->where('tenant_id', $user->tenant_id);

        if ($branchFilter !== null) {
            $query->where('branch_id', $branchFilter);
        }

        return response()->json(['data' => $query->orderBy('name')->get()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $group = TaxGroup::with('rates')
            ->where('tenant_id', $user->tenant_id)
            ->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $group->branch_id);

        return response()->json(['data' => $group]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'branch_id'   => ['required', 'string', Rule::exists('branches', 'id')->where('tenant_id', $user->tenant_id)],
            'name'        => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
            'is_active'   => 'boolean',
            'rate_ids'    => 'nullable|array',
            'rate_ids.*'  => ['string', Rule::exists('tax_rates', 'id')->where('tenant_id', $user->tenant_id)],
        ]);

        BranchAccess::assertResourceBranch($user, (string) $data['branch_id']);

        $group = TaxGroup::create([
            'tenant_id'   => $user->tenant_id,
            'branch_id'   => $data['branch_id'],
            'name'        => $data['name'],
            'description' => $data['description'] ?? null,
            'is_active'   => $data['is_active'] ?? true,
        ]);

        if (! empty($data['rate_ids'])) {
            $group->rates()->sync($data['rate_ids']);
        }

        return response()->json([
            'data'    => $group->load('rates'),
            'message' => 'Tax group created.',
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user  = $request->user();
        $group = TaxGroup::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $group->branch_id);

        $data = $request->validate([
            'name'        => 'sometimes|string|max:100',
            'description' => 'nullable|string|max:500',
            'is_active'   => 'boolean',
            'rate_ids'    => 'nullable|array',
            'rate_ids.*'  => ['string', Rule::exists('tax_rates', 'id')->where('tenant_id', $user->tenant_id)],
        ]);

        $group->update(array_filter([
            'name'        => $data['name'] ?? null,
            'description' => array_key_exists('description', $data) ? $data['description'] : null,
            'is_active'   => $data['is_active'] ?? null,
        ], fn ($v) => $v !== null));

        if (array_key_exists('rate_ids', $data)) {
            $group->rates()->sync($data['rate_ids'] ?? []);
        }

        return response()->json([
            'data'    => $group->fresh('rates'),
            'message' => 'Tax group updated.',
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $group = TaxGroup::where('tenant_id', $user->tenant_id)->findOrFail($id);
        BranchAccess::assertResourceBranch($user, (string) $group->branch_id);
        $group->rates()->detach();
        $group->delete();

        return response()->json(['message' => 'Tax group deleted.']);
    }
}

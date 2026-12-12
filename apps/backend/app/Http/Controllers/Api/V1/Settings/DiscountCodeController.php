<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\DiscountCode;
use App\Support\ActiveBranch;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiscountCodeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing('role');

        $query = DiscountCode::where('tenant_id', $user->tenant_id);
        if (! BranchAccess::isOwner($user)) {
            $bid = BranchAccess::resolveListBranchId($user, null);
            $query->where(function ($q) use ($bid): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $bid);
            });
        }

        $codes = $query->orderByDesc('created_at')->get();

        return response()->json(['data' => $codes]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'code'             => ['required', 'string', 'max:100', Rule::unique('discount_codes')->where('tenant_id', $user->tenant_id)->whereNull('deleted_at')],
            'type'             => 'required|in:percentage,fixed',
            'value'            => 'required|numeric|min:0.01',
            'branch_id'        => ['nullable', 'string', Rule::exists('branches', 'id')->where('tenant_id', $user->tenant_id)],
            'min_order_amount' => 'nullable|numeric|min:0',
            'max_uses'         => 'nullable|integer|min:1',
            'is_active'        => 'boolean',
            'valid_from'       => 'nullable|date',
            'valid_until'      => 'nullable|date|after_or_equal:valid_from',
        ]);

        if (! empty($data['branch_id'])) {
            BranchAccess::assertResourceBranch($user, (string) $data['branch_id']);
        } elseif (! BranchAccess::isOwner($user)) {
            abort(403, 'Only owners can create tenant-wide discount codes.');
        }

        $code = DiscountCode::create([
            'tenant_id'        => $user->tenant_id,
            'branch_id'        => $data['branch_id'] ?? null,
            'code'             => strtoupper(trim($data['code'])),
            'type'             => $data['type'],
            'value'            => $data['value'],
            'min_order_amount' => $data['min_order_amount'] ?? null,
            'max_uses'         => $data['max_uses'] ?? null,
            'uses_count'       => 0,
            'version'          => 1,
            'is_active'        => $data['is_active'] ?? true,
            'valid_from'       => $data['valid_from'] ?? null,
            'valid_until'      => $data['valid_until'] ?? null,
        ]);

        return response()->json(['data' => $code, 'message' => 'Discount code created.'], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $code = DiscountCode::where('tenant_id', $user->tenant_id)->findOrFail($id);
        if ($code->branch_id) {
            BranchAccess::assertResourceBranch($user, (string) $code->branch_id);
        }

        return response()->json(['data' => $code]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $code = DiscountCode::where('tenant_id', $user->tenant_id)->findOrFail($id);

        $data = $request->validate([
            'code'             => ['sometimes', 'string', 'max:100', Rule::unique('discount_codes')->where('tenant_id', $user->tenant_id)->whereNull('deleted_at')->ignore($code->id)],
            'type'             => 'sometimes|in:percentage,fixed',
            'value'            => 'sometimes|numeric|min:0.01',
            'branch_id'        => ['nullable', 'string', Rule::exists('branches', 'id')->where('tenant_id', $user->tenant_id)],
            'min_order_amount' => 'nullable|numeric|min:0',
            'max_uses'         => 'nullable|integer|min:1',
            'is_active'        => 'boolean',
            'valid_from'       => 'nullable|date',
            'valid_until'      => 'nullable|date',
        ]);

        if (isset($data['code'])) {
            $data['code'] = strtoupper(trim($data['code']));
        }
        if ($code->branch_id) {
            BranchAccess::assertResourceBranch($user, (string) $code->branch_id);
        } elseif (! BranchAccess::isOwner($user)) {
            abort(403, 'Only owners can edit tenant-wide discount codes.');
        }
        if (isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== '') {
            BranchAccess::assertResourceBranch($user, (string) $data['branch_id']);
        } elseif (array_key_exists('branch_id', $data) && ($data['branch_id'] === null || $data['branch_id'] === '') && ! BranchAccess::isOwner($user)) {
            abort(403, 'Only owners can set a discount code to tenant-wide.');
        }

        $code->update($data);

        return response()->json(['data' => $code->fresh(), 'message' => 'Discount code updated.']);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $code = DiscountCode::where('tenant_id', $user->tenant_id)->findOrFail($id);
        if ($code->branch_id) {
            BranchAccess::assertResourceBranch($user, (string) $code->branch_id);
        } elseif (! BranchAccess::isOwner($user)) {
            abort(403, 'Only owners can delete tenant-wide discount codes.');
        }
        $code->delete();
        return response()->json(['message' => 'Discount code deleted.']);
    }

    public function validate_code(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'code'      => 'required|string',
            'branch_id' => 'required|string',
            'subtotal'  => 'required|numeric|min:0',
        ]);

        BranchAccess::assertResourceBranch($user, (string) $request->input('branch_id'));

        $code = DiscountCode::where('tenant_id', $user->tenant_id)
            ->where('code', strtoupper(trim($request->input('code'))))
            ->first();

        if (! $code || ! $code->isUsable($request->input('branch_id'), (float) $request->input('subtotal'))) {
            return response()->json(['valid' => false, 'message' => 'Invalid or expired discount code.']);
        }

        return response()->json([
            'valid'    => true,
            'data'     => [
                'id'    => $code->id,
                'code'  => $code->code,
                'type'  => $code->type,
                'value' => $code->value,
                'deduction' => $code->calculateDeduction((float) $request->input('subtotal')),
            ],
        ]);
    }
}

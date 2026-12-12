<?php

namespace App\Http\Controllers\Api\V1\Branch;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchSettings;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BranchSettingsController extends Controller
{
    private const RECEIPT_PAPER_SIZES = ['58mm', '80mm', '88mm'];

    public function index(Request $request, string $branchId): JsonResponse
    {
        $user = $request->user();
        Branch::where('tenant_id', $user->tenant_id)->findOrFail($branchId);
        BranchAccess::assertResourceBranch($user, $branchId);

        $settings = BranchSettings::where('branch_id', $branchId)
            ->get()
            ->pluck('value', 'key');

        return response()->json(['data' => $settings]);
    }

    public function update(Request $request, string $branchId): JsonResponse
    {
        $user = $request->user();
        Branch::where('tenant_id', $user->tenant_id)->findOrFail($branchId);
        BranchAccess::assertResourceBranch($user, $branchId);

        $data = $request->validate([
            'settings'   => 'required|array',
            'settings.*' => 'nullable|string|max:2000',
        ]);

        foreach ($data['settings'] as $key => $value) {
            if ($key === 'receipt_paper_size' && $value !== null && $value !== '' && ! in_array($value, self::RECEIPT_PAPER_SIZES, true)) {
                return response()->json([
                    'message' => 'The selected receipt paper size is invalid.',
                    'errors' => ['settings.receipt_paper_size' => ['Allowed values: 58mm, 80mm, 88mm.']],
                ], 422);
            }

            if ($value === null || $value === '') {
                BranchSettings::where('branch_id', $branchId)->where('key', $key)->delete();
            } else {
                BranchSettings::updateOrCreate(
                    ['branch_id' => $branchId, 'key' => $key],
                    ['tenant_id' => $user->tenant_id, 'value' => (string) $value]
                );
            }
        }

        $settings = BranchSettings::where('branch_id', $branchId)
            ->get()
            ->pluck('value', 'key');

        return response()->json(['data' => $settings, 'message' => 'Branch settings updated.']);
    }
}

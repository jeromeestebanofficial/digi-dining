<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\User;

class ActiveBranch
{
    /**
     * Resolve branch id for POS/KDS: staff use users.branch_id; owners pass branch_id.
     */
    public static function idOrAbort(User $user, ?string $requestedBranchId): string
    {
        $branchId = $user->branch_id ?? $requestedBranchId;

        if ($branchId === null || $branchId === '') {
            abort(422, 'branch_id is required.');
        }

        if ($user->branch_id !== null && $user->branch_id !== $branchId) {
            abort(403, 'You are not allowed to access this branch.');
        }

        $exists = Branch::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('id', $branchId)
            ->exists();

        if (! $exists) {
            abort(404, 'Branch not found.');
        }

        return $branchId;
    }
}

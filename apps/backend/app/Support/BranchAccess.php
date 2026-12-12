<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\User;

/**
 * Central place for "may this user act on this branch?" checks.
 * PRD: owners see all branches under their tenant; manager/staff only their assigned branch_id.
 */
final class BranchAccess
{
    public static function isOwner(User $user): bool
    {
        $user->loadMissing('role');

        return $user->role?->name === 'owner';
    }

    /**
     * True if the branch exists under the user's tenant and the user's role allows it.
     */
    public static function userMayAccessBranch(User $user, string $branchId): bool
    {
        if ($user->tenant_id === null || $user->tenant_id === '') {
            return false;
        }

        $exists = Branch::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $user->tenant_id)
            ->where('id', $branchId)
            ->exists();

        if (! $exists) {
            return false;
        }

        if (self::isOwner($user)) {
            return true;
        }

        return (string) $user->branch_id === (string) $branchId;
    }

    /**
     * Abort unless the user may access this branch (after a tenant-scoped resource load).
     */
    public static function assertResourceBranch(User $user, ?string $resourceBranchId): void
    {
        if ($resourceBranchId === null || $resourceBranchId === '') {
            abort(404);
        }

        if (! self::userMayAccessBranch($user, (string) $resourceBranchId)) {
            abort(403, 'You do not have access to this branch.');
        }
    }

    /**
     * Resolve branch filter for list/aggregate endpoints.
     * Owners: optional query branch_id (must be in tenant), or null = all branches.
     * Non-owners: fixed to users.branch_id; query cannot widen scope.
     *
     * @return string|null null means "do not filter by branch" (owner-wide tenant lists only)
     */
    public static function resolveListBranchId(User $user, ?string $requestedBranchId): ?string
    {
        $user->loadMissing('role');

        if (self::isOwner($user)) {
            $r = $requestedBranchId !== null && $requestedBranchId !== ''
                ? trim((string) $requestedBranchId)
                : null;

            if ($r !== null && ! self::userMayAccessBranch($user, $r)) {
                abort(403, 'You do not have access to this branch.');
            }

            return $r;
        }

        $b = $user->branch_id;
        if ($b === null || $b === '') {
            abort(403, 'No branch assignment for this account.');
        }

        return (string) $b;
    }
}

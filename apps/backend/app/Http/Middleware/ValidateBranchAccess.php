<?php

namespace App\Http\Middleware;

use App\Support\BranchAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When a request supplies branch_id (query or JSON body), ensure the user may access that branch.
 * Stops staff/managers from escalating scope via client-supplied IDs (PRD: branch from user record).
 */
class ValidateBranchAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $branchId = $request->query('branch_id');
        if ($branchId === null || $branchId === '') {
            $branchId = $request->input('branch_id');
        }

        $route = $request->route();
        $routeName = (string) ($route?->getName() ?? '');
        if (($branchId === null || $branchId === '') && str_starts_with($routeName, 'branches.')) {
            $routeBranchId = $route?->parameter('id');
            if (is_string($routeBranchId) && $routeBranchId !== '') {
                $branchId = $routeBranchId;
            }
        }

        if ($branchId === null || $branchId === '') {
            return $next($request);
        }

        if (! BranchAccess::userMayAccessBranch($user, (string) $branchId)) {
            return response()->json([
                'message'    => 'You do not have access to this branch.',
                'error_code' => 'branch_access_denied',
            ], 403);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    /**
     * Usage in routes:
     *   ->middleware('permission:orders.create')          // single
     *   ->middleware('permission:orders.create,orders.void')  // any-of
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $flat = [];
        foreach ($permissions as $chunk) {
            foreach (preg_split('/\s*,\s*/', $chunk, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $perm) {
                $flat[] = $perm;
            }
        }

        if ($flat !== [] && $user->hasAnyPermission($flat)) {
            return $next($request);
        }

        return response()->json([
            'message' => 'You do not have permission to perform this action.',
        ], 403);
    }
}

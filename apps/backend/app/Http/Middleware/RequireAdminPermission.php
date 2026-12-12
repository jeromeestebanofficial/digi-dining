<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdminPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $admin = $request->user();

        if (! $admin) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $admin->loadMissing('roles.permissions');

        foreach ($permissions as $permission) {
            if (! $admin->hasPermission($permission)) {
                return response()->json([
                    'message'    => 'You do not have permission to perform this action.',
                    'required'   => $permission,
                ], 403);
            }
        }

        return $next($request);
    }
}

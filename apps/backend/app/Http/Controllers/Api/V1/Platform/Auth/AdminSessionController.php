<?php

namespace App\Http\Controllers\Api\V1\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminSessionController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $admin = $request->user()->load('roles.permissions');

        return response()->json([
            'admin' => [
                'id'             => $admin->id,
                'name'           => $admin->name,
                'email'          => $admin->email,
                'last_login_at'  => $admin->last_login_at?->toIso8601String(),
                'totp_enabled'   => $admin->totp_enabled,
                'roles'          => $admin->roles->map(fn ($r) => [
                    'id'   => $r->id,
                    'slug' => $r->slug,
                    'name' => $r->name,
                ]),
                'permissions'    => $admin->roles->flatMap(
                    fn ($r) => $r->permissions->pluck('key')
                )->unique()->values(),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $admin = $request->user();
        $token = $admin->currentAccessToken();

        AuditLog::record('platform.logout', 'admins', (string) $admin->id);

        if ($token) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out.']);
    }
}

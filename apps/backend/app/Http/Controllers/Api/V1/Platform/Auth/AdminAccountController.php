<?php

namespace App\Http\Controllers\Api\V1\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AdminAccountController extends Controller
{
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password'     => ['required', 'string', 'confirmed', Password::min(12)->mixedCase()->numbers()],
        ]);

        $admin = $request->user();

        if (! Hash::check($validated['current_password'], (string) $admin->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        if (Hash::check($validated['new_password'], (string) $admin->password)) {
            return response()->json(['message' => 'New password must differ from the current password.'], 422);
        }

        $admin->forceFill(['password' => Hash::make($validated['new_password'])])->save();

        // Revoke all tokens except the current one to force re-login on other sessions.
        $currentTokenId = $admin->currentAccessToken()?->id;
        $admin->tokens()->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))->delete();

        AuditLog::record('platform.password_changed', 'admins', (string) $admin->id);

        return response()->json(['message' => 'Password updated successfully.']);
    }

    public function logoutAllDevices(Request $request): JsonResponse
    {
        $admin = $request->user();

        $count = $admin->tokens()->count();
        $admin->tokens()->delete();

        AuditLog::record('platform.logout_all_devices', 'admins', (string) $admin->id, null, null, [
            'tokens_revoked' => $count,
        ]);

        return response()->json([
            'message'        => 'All sessions have been revoked.',
            'tokens_revoked' => $count,
        ]);
    }
}

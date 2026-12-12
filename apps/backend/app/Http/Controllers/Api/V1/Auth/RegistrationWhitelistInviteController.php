<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\RegistrationWhitelistEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/auth/whitelist-invite?token=
 */
class RegistrationWhitelistInviteController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'min:32', 'max:128'],
        ], [
            'token.required' => 'Invite token is required.',
        ]);

        if (! RegistrationWhitelistEntry::registrationWhitelistRequired()) {
            return response()->json([
                'message' => 'Registration whitelist is not enabled.',
            ], 404);
        }

        $plain = (string) $request->query('token');
        $hash = RegistrationWhitelistEntry::hashInviteToken($plain);
        $entry = RegistrationWhitelistEntry::query()
            ->where('invite_token_hash', $hash)
            ->where('status', RegistrationWhitelistEntry::STATUS_APPROVED)
            ->whereNull('used_at')
            ->where('invite_expires_at', '>', now())
            ->first();

        if (! $entry) {
            return response()->json([
                'message' => 'This invitation is invalid or has expired.',
            ], 422);
        }

        return response()->json([
            'data' => [
                'email' => $entry->email,
                'registration_whitelist_enabled' => true,
            ],
        ]);
    }
}

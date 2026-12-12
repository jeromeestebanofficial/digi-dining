<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;

class SecurityController extends Controller
{
    /**
     * GET /v1/auth/security
     *
     * Returns the full security status used to render the security dashboard.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing('securityState');

        $security       = $user->securityState;
        $failedAttempts = (int) ($security?->failed_login_attempts ?? 0);
        $isLocked       = (bool) ($security?->isLocked() ?? false);

        $sessionCount = DB::table('personal_access_tokens')
            ->where('tokenable_type', \App\Models\User::class)
            ->where('tokenable_id', $user->id)
            ->count();

        $totpEnabled = (bool) ($security?->totp_enabled ?? false);
        $pinSet      = $security?->pin_hash !== null && ! ($security?->pin_must_change ?? true);

        $factors = [
            [
                'key'    => 'email_verified',
                'label'  => 'Email Verified',
                'detail' => 'Your email address has been confirmed.',
                'met'    => $user->isEmailVerified(),
                'points' => 25,
            ],
            [
                'key'    => 'no_failed_attempts',
                'label'  => 'No Recent Login Failures',
                'detail' => 'No failed login attempts on record.',
                'met'    => $failedAttempts === 0,
                'points' => 20,
            ],
            [
                'key'    => 'not_locked',
                'label'  => 'Account Not Locked',
                'detail' => 'Your account is accessible and not under lockout.',
                'met'    => ! $isLocked,
                'points' => 20,
            ],
            [
                'key'    => 'account_active',
                'label'  => 'Account Active',
                'detail' => 'Your account is in good standing.',
                'met'    => (bool) $user->is_active,
                'points' => 15,
            ],
            [
                'key'    => 'two_factor_enabled',
                'label'  => 'Two-Factor Authentication',
                'detail' => 'Protect your login with an authenticator app.',
                'met'    => $totpEnabled,
                'points' => 12,
            ],
            [
                'key'    => 'pin_configured',
                'label'  => 'Action PIN Configured',
                'detail' => 'PIN required for sensitive operations like cancellations and refunds.',
                'met'    => $pinSet,
                'points' => 8,
            ],
        ];

        $score = collect($factors)->where('met', true)->sum('points');

        $level = match (true) {
            $score >= 90 => 'Excellent',
            $score >= 70 => 'Good',
            $score >= 50 => 'Fair',
            default      => 'At Risk',
        };

        return response()->json([
            'data' => [
                'score'                   => $score,
                'level'                   => $level,
                'factors'                 => $factors,
                'email_verified'          => $user->isEmailVerified(),
                'failed_attempts'         => $failedAttempts,
                'is_locked'               => $isLocked,
                'locked_until'            => $security?->locked_until?->toIso8601String(),
                'last_failed_at'          => $security?->last_failed_at?->toIso8601String(),
                'last_login_at'           => $user->last_login_at?->toIso8601String(),
                'session_count'           => $sessionCount,
                'session_timeout_enabled' => (bool) ($security?->session_timeout_enabled ?? false),
                'session_timeout_minutes' => (int) ($security?->session_timeout_minutes ?? 30),
                // 2FA
                'totp_enabled'            => $totpEnabled,
                'totp_enabled_at'         => $security?->totp_enabled_at?->toIso8601String(),
                // PIN
                'pin_set'                 => $security?->pin_hash !== null,
                'pin_must_change'         => (bool) ($security?->pin_must_change ?? true),
                'pin_locked'              => $security?->isPinLocked() ?? false,
                'pin_locked_until'        => $security?->pin_locked_until?->toIso8601String(),
            ],
        ]);
    }

    /**
     * PATCH /v1/auth/security/settings
     *
     * Updates session timeout preferences for the authenticated user.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_timeout_enabled' => ['sometimes', 'boolean'],
            'session_timeout_minutes' => ['sometimes', 'integer', 'min:5', 'max:480'],
        ]);

        $user     = $request->user();
        $security = $user->securityState;

        if (! $security) {
            $security = $user->securityState()->create(['failed_login_attempts' => 0]);
        }

        $before = [
            'session_timeout_enabled' => (bool) $security->session_timeout_enabled,
            'session_timeout_minutes' => (int) $security->session_timeout_minutes,
        ];

        $security->fill($validated)->save();

        AuditLog::record('auth.security.settings_updated', 'users', (string) $user->id, $before, [
            'session_timeout_enabled' => (bool) $security->session_timeout_enabled,
            'session_timeout_minutes' => (int) $security->session_timeout_minutes,
        ]);

        return response()->json([
            'message' => 'Security settings updated.',
            'data'    => [
                'session_timeout_enabled' => (bool) $security->session_timeout_enabled,
                'session_timeout_minutes' => (int) $security->session_timeout_minutes,
            ],
        ]);
    }

    /**
     * POST /v1/auth/security/change-password
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password'         => ['required', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            return response()->json([
                'message' => 'Current password is incorrect.',
                'errors'  => ['current_password' => ['The current password you entered is incorrect.']],
            ], 422);
        }

        $user->update(['password' => $validated['password']]);

        // Revoke all OTHER sessions; current session stays active.
        $currentTokenId = $user->currentAccessToken()?->id;
        $deleted = $user->tokens()
            ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();

        AuditLog::record('auth.password.changed', 'users', (string) $user->id, null, [
            'sessions_revoked' => $deleted,
        ]);

        return response()->json([
            'message' => 'Password changed successfully. All other sessions have been revoked.',
        ]);
    }

    /**
     * GET /v1/auth/security/sessions
     */
    public function sessions(Request $request): JsonResponse
    {
        $user           = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', \App\Models\User::class)
            ->where('tokenable_id', $user->id)
            ->orderByDesc('last_used_at')
            ->get(['id', 'name', 'last_used_at', 'created_at', 'expires_at']);

        $sessions = $tokens->map(fn ($t) => [
            'id'           => $t->id,
            'name'         => $t->name,
            'is_current'   => $t->id === $currentTokenId,
            'last_used_at' => $t->last_used_at,
            'created_at'   => $t->created_at,
            'expires_at'   => $t->expires_at,
        ]);

        return response()->json(['data' => $sessions]);
    }

    /**
     * DELETE /v1/auth/security/sessions/others
     */
    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $user           = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $deleted = $user->tokens()
            ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
            ->delete();

        AuditLog::record('auth.sessions.revoked_all', 'users', (string) $user->id, null, [
            'revoked_count'    => $deleted,
            'kept_token_id'    => $currentTokenId,
        ]);

        return response()->json([
            'message'       => 'All other sessions have been revoked.',
            'revoked_count' => $deleted,
        ]);
    }

    /**
     * DELETE /v1/auth/security/sessions/{tokenId}
     */
    public function revokeSession(Request $request, int $tokenId): JsonResponse
    {
        $user           = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        if ($tokenId === $currentTokenId) {
            return response()->json([
                'message' => 'Cannot revoke your current session. Use logout instead.',
            ], 422);
        }

        $deleted = $user->tokens()
            ->where('id', $tokenId)
            ->delete();

        if (! $deleted) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        AuditLog::record('auth.session.revoked', 'users', (string) $user->id, null, [
            'revoked_token_id' => $tokenId,
        ]);

        return response()->json(['message' => 'Session revoked.']);
    }
}

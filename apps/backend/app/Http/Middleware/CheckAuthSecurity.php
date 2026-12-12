<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces active-account status, single-session policy, and session inactivity timeout.
 *
 * Must run AFTER auth:sanctum so that $request->user() is guaranteed to be resolved.
 *
 * Order of checks (fail-fast):
 *   1. is_active = false           → 403 account_deactivated
 *   2. active_token_id mismatch    → 401 session_conflict
 *   3. Session inactivity timeout  → 401 session_expired  (only when opted-in)
 */
class CheckAuthSecurity
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Public routes or unauthenticated requests — nothing to check.
        if (! $user) {
            return $next($request);
        }

        // ── 1. Global is_active guard ──────────────────────────────────────────
        // Catches deactivation done via any path (admin action, direct DB write, script).
        // Even if a token somehow survived the revocation, the user cannot proceed.
        if (! (bool) $user->is_active) {
            return response()->json([
                'message'    => 'Your account has been deactivated. Please contact your administrator.',
                'error_code' => 'account_deactivated',
            ], 403);
        }

        // Parse the Sanctum token ID from the bearer string (format: "{id}|{plainToken}").
        $bearer  = $request->bearerToken();
        $tokenId = $bearer ? (int) explode('|', $bearer, 2)[0] : null;

        // Impersonation tokens are issued by Super Admins and must bypass single-session
        // and inactivity rules — they live alongside the user's real token, not replacing it.
        $currentToken = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($currentToken && $this->isImpersonationToken($currentToken)) {
            return $next($request);
        }

        // Load security state. CacheSanctumUser eager-loads 'securityState' so this
        // hits the relation cache, not the database, on warm requests.
        $security = $user->relationLoaded('securityState')
            ? $user->securityState
            : $user->securityState()->first();

        // ── 2. Single-session enforcement ─────────────────────────────────────
        // If a new login created a different token, this one must be rejected.
        if ($tokenId && $security && $security->active_token_id !== null) {
            if ((int) $security->active_token_id !== $tokenId) {
                return response()->json([
                    'message'    => 'Your account was signed in on another device. You have been logged out.',
                    'error_code' => 'session_conflict',
                ], 401);
            }
        }

        // ── 3. Session inactivity timeout ─────────────────────────────────────
        if ($tokenId && $security && $security->session_timeout_enabled) {
            $timeoutMinutes = max(5, (int) ($security->session_timeout_minutes ?: 30));

            $lastUsedAt = DB::table('personal_access_tokens')
                ->where('id', $tokenId)
                ->value('last_used_at');

            if ($lastUsedAt !== null) {
                $idleMinutes = Carbon::parse($lastUsedAt)->diffInMinutes(now());

                if ($idleMinutes >= $timeoutMinutes) {
                    // Revoke the expired token and clear its Sanctum cache entry.
                    DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
                    if ($bearer) {
                        Cache::forget('sanctum_user:' . hash('sha256', $bearer));
                    }

                    return response()->json([
                        'message'    => 'Your session expired due to inactivity. Please sign in again.',
                        'error_code' => 'session_expired',
                    ], 401);
                }

                // Refresh last_used_at so the idle clock resets on every active request.
                // Sanctum only updates this on DB-path resolution; cache-path requests
                // skip Sanctum's own update, so we do it ourselves here.
                DB::table('personal_access_tokens')
                    ->where('id', $tokenId)
                    ->update(['last_used_at' => now()]);
            }
        }

        return $next($request);
    }

    private function isImpersonationToken(mixed $token): bool
    {
        $abilities = $token->abilities ?? [];
        if (! is_array($abilities)) {
            return false;
        }
        foreach ($abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'impersonation')) {
                return true;
            }
        }
        return false;
    }
}

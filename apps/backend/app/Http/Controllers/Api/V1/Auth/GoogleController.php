<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class GoogleController extends Controller
{
    /**
     * GET /api/v1/auth/google/redirect
     * Redirect the browser to Google's OAuth consent screen.
     */
    public function redirect(): RedirectResponse
    {
        return Socialite::driver('google')->stateless()->redirect();
    }

    /**
     * GET /api/v1/auth/google/callback
     * Handle the OAuth callback from Google, issue a Sanctum token,
     * and redirect the browser back to the frontend.
     */
    public function callback(): RedirectResponse
    {
        $frontendUrl  = rtrim(config('services.tenant.frontend_url'), '/');
        $callbackBase = $frontendUrl . '/auth/google/callback';

        try {
            $googleUser = Socialite::driver('google')->stateless()->user();
        } catch (Throwable) {
            return redirect($callbackBase . '?error=oauth_failed');
        }

        $email = strtolower(trim((string) $googleUser->getEmail()));

        // Prefer google_id lookup so subsequent logins skip email scanning.
        $user = User::where('google_id', $googleUser->getId())->first()
            ?? User::where('email', $email)->whereNotNull('tenant_id')->first();

        if (! $user) {
            return redirect($callbackBase . '?error=no_account');
        }

        if (! $user->is_active) {
            return redirect($callbackBase . '?error=account_deactivated');
        }

        // Link google_id on first Google sign-in.
        if (! $user->google_id) {
            $user->update(['google_id' => $googleUser->getId()]);
        }

        // Single-session: revoke all existing tokens before issuing a new one.
        $user->tokens()->delete();
        $newToken   = $user->createToken('auth_token');
        $plainToken = $newToken->plainTextToken;

        $security = $user->securityState ?? $user->securityState()->create(['failed_login_attempts' => 0]);
        $security->update(['active_token_id' => $newToken->accessToken->id]);
        $user->update(['last_login_at' => now()]);

        $user->loadMissing('role');
        AuditLog::record('auth.login.google', 'users', (string) $user->id, null, [
            'role'      => $user->role?->name,
            'tenant_id' => $user->tenant_id,
        ]);

        return redirect($callbackBase . '?token=' . urlencode($plainToken));
    }
}

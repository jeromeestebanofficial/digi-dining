<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Mail\TwoFactorRecoveryLinkMail;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\TwoFactorRecoveryToken;
use App\Models\User;
use App\Models\UserSecurityState;
use App\Services\TwoFactorRecoveryService;
use App\Support\EmailMask;
use App\Support\BranchSubdomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES     = 15;

    public function __construct(
        private readonly TwoFactorRecoveryService $recoveryService,
    ) {}

    /**
     * POST /v1/auth/login
     *
     * Single-session policy: all existing tokens for the user are revoked before
     * a new one is issued. The new token ID is stored in user_security_state so
     * that CheckAuthSecurity can reject stale sessions on every subsequent request.
     *
     * Returns user + branches so the frontend can hydrate immediately without a
     * separate GET /session call.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'    => ['required', 'email:rfc'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($validated['email']));

        // Single query: user + role + tenant + security state (securityState included so
        // userPayload() can embed timeout settings without an extra query).
        $user = User::with(['role', 'tenant', 'branch', 'securityState'])
            ->where('email', $email)
            ->first();

        if (! $user) {
            $this->recordLoginAttempt($request, $email, false, 'user_not_found');
            return response()->json(['message' => 'Invalid email or password.'], 422);
        }

        // Use already-loaded relation; create lazily only if missing.
        $security = $user->securityState;
        if (! $security) {
            $security = $user->securityState()->create(['failed_login_attempts' => 0]);
        }

        if ($security->isLocked()) {
            $this->recordLoginAttempt($request, $email, false, 'account_locked');
            AuditLog::record('auth.lockout.triggered', 'users', (string) $user->id, null, [
                'locked_until' => $security->locked_until?->toIso8601String(),
            ]);
            return response()->json([
                'message'      => 'Account temporarily locked due to multiple failed login attempts.',
                'locked_until' => $security->locked_until?->toIso8601String(),
            ], 423);
        }

        if (! Hash::check($validated['password'], (string) $user->password)) {
            $attempts = ((int) $security->failed_login_attempts) + 1;
            $security->failed_login_attempts = $attempts;
            $security->last_failed_at        = now();

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $security->locked_until = now()->addMinutes(self::LOCKOUT_MINUTES);
            }
            $security->save();

            $this->recordLoginAttempt($request, $email, false, 'wrong_password');
            AuditLog::record('auth.login.failed', 'users', (string) $user->id, null, [
                'reason'            => 'wrong_password',
                'attempts'          => $attempts,
                'locked'            => $attempts >= self::MAX_FAILED_ATTEMPTS,
            ]);

            return response()->json([
                'message'           => 'Invalid email or password.',
                'attempts_remaining' => max(0, self::MAX_FAILED_ATTEMPTS - $attempts),
            ], 422);
        }

        if (! $user->is_active) {
            $this->recordLoginAttempt($request, $email, false, 'account_inactive');
            AuditLog::record('auth.login.failed', 'users', (string) $user->id, null, [
                'reason' => 'account_inactive',
            ]);
            return response()->json([
                'message'    => 'Your account is deactivated. Please contact support.',
                'error_code' => 'account_deactivated',
            ], 403);
        }

        // Reset failed-attempt counters on successful credential check.
        if ($security->failed_login_attempts > 0 || $security->locked_until !== null) {
            $security->fill([
                'failed_login_attempts' => 0,
                'locked_until'          => null,
                'last_failed_at'        => null,
            ]);
            $security->save();
        }

        // ── 2FA challenge ─────────────────────────────────────────────────
        if ((bool) ($security->totp_enabled ?? false)) {
            $challengeToken = Str::random(64);
            Cache::put("2fa_challenge:{$challengeToken}", $user->id, now()->addMinutes(5));

            $this->recordLoginAttempt($request, $email, true, null);

            return response()->json([
                'two_factor_required' => true,
                'challenge_token'     => $challengeToken,
                'message'             => 'Please enter your authenticator code to continue.',
            ]);
        }

        // ── Single-session: revoke ALL existing tokens before issuing a new one ──
        $user->tokens()->delete();

        // Create the single authorised token.
        $newToken    = $user->createToken('auth_token');
        $plainToken  = $newToken->plainTextToken;
        $newTokenId  = $newToken->accessToken->id;

        // Persist active_token_id and last_login_at in one update.
        $security->fill([
            'active_token_id' => $newTokenId,
        ]);
        $security->save();

        $user->update(['last_login_at' => now()]);

        $this->recordLoginAttempt($request, $email, true, null);
        AuditLog::record('auth.login.success', 'users', (string) $user->id, null, [
            'role'       => $user->role?->name,
            'tenant_id'  => $user->tenant_id,
            'token_id'   => $newTokenId,
        ]);

        $branches = $this->branchesForUser($user);

        return response()->json([
            'message'  => 'Login successful.',
            'token'    => $plainToken,
            'user'     => $this->userPayload($user),
            'branches' => $branches,
        ]);
    }

    /**
     * POST /v1/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        $user  = $request->user();
        $token = $user?->currentAccessToken();

        if ($token) {
            $bearer = $request->bearerToken();
            if ($bearer) {
                Cache::forget('sanctum_user:' . hash('sha256', $bearer));
            }
            $token->delete();
        }

        // Clear the active token record so any cached copies are rejected too.
        if ($user) {
            $user->securityState()->update(['active_token_id' => null]);
            AuditLog::record('auth.logout', 'users', (string) $user->id);
        }

        return response()->json(['message' => 'Logged out successfully.']);
    }

    /**
     * POST /v1/auth/2fa/challenge
     *
     * Second step of login when 2FA is enabled.
     * Accepts the challenge_token issued by login() plus the TOTP code.
     */
    public function twoFactorChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string'],
            'totp_code' => ['nullable', 'string'],
            'recovery_code' => ['nullable', 'string'],
        ]);

        if (empty($validated['totp_code']) && empty($validated['recovery_code'])) {
            return response()->json(['message' => 'Provide an authenticator code or a recovery code.'], 422);
        }

        $cacheKey = "2fa_challenge:{$validated['challenge_token']}";
        $userId   = Cache::get($cacheKey);

        if (! $userId) {
            return response()->json([
                'message'    => 'Challenge expired or invalid. Please sign in again.',
                'error_code' => 'challenge_expired',
            ], 422);
        }

        $user = User::with(['role', 'tenant', 'branch', 'securityState'])
            ->find($userId);

        if (! $user || ! $user->is_active) {
            Cache::forget($cacheKey);
            return response()->json(['message' => 'Account not found or has been deactivated.'], 422);
        }

        $security = $user->securityState;

        if (! $security?->totp_secret) {
            Cache::forget($cacheKey);
            return response()->json([
                'message'    => '2FA is not configured for this account. Please contact support.',
                'error_code' => 'totp_not_configured',
            ], 422);
        }

        $attemptKey = "2fa_challenge_attempts:{$validated['challenge_token']}";
        $attempts = (int) Cache::get($attemptKey, 0);
        if ($attempts >= 5) {
            AuditLog::record('auth.2fa.challenge_failed', 'users', (string) $user->id, null, null, ['reason' => 'too_many_attempts']);
            return response()->json(['message' => 'Too many failed attempts. Please sign in again.'], 429);
        }

        $isValidChallenge = false;
        $via = 'totp';
        if (! empty($validated['totp_code'])) {
            if (! class_exists(\PragmaRX\Google2FA\Google2FA::class)) {
                return response()->json(['message' => '2FA library not available.'], 503);
            }
            $totpCode = preg_replace('/\D/', '', (string) $validated['totp_code']);
            if (strlen($totpCode) !== 6) {
                return response()->json(['message' => 'Authentication code must be exactly 6 digits.'], 422);
            }

            $google2fa = new \PragmaRX\Google2FA\Google2FA();
            $google2fa->setWindow(4);
            $isValidChallenge = $google2fa->verifyKey((string) $security->totp_secret, $totpCode);
        } else {
            $via = 'recovery_code';
            $isValidChallenge = $this->recoveryService->consumeCode(
                TwoFactorRecoveryService::OWNER_USER,
                (string) $user->id,
                (string) $validated['recovery_code'],
            );
        }

        if (! $isValidChallenge) {
            Cache::put($attemptKey, $attempts + 1, now()->addMinutes(5));
            AuditLog::record('auth.2fa.challenge_failed', 'users', (string) $user->id, null, null, ['via' => $via]);
            return response()->json([
                'message' => $via === 'recovery_code'
                    ? 'Invalid recovery code. Please try again.'
                    : 'Invalid authentication code. Please try again.',
                'error_code' => $via === 'recovery_code' ? 'recovery_code_invalid' : 'totp_invalid',
            ], 422);
        }

        Cache::forget($cacheKey);
        Cache::forget($attemptKey);

        // Issue session token (single-session policy).
        $user->tokens()->delete();
        $newToken   = $user->createToken('auth_token');
        $plainToken = $newToken->plainTextToken;
        $newTokenId = $newToken->accessToken->id;

        $security?->fill(['active_token_id' => $newTokenId])?->save();
        $user->update(['last_login_at' => now()]);

        AuditLog::record('auth.login.success', 'users', (string) $user->id, null, [
            'role'      => $user->role?->name,
            'tenant_id' => $user->tenant_id,
            'token_id'  => $newTokenId,
            'via'       => $via,
        ]);

        return response()->json([
            'message'  => 'Login successful.',
            'token'    => $plainToken,
            'user'     => $this->userPayload($user),
            'branches' => $this->branchesForUser($user),
        ]);
    }

    public function requestTwoFactorRecoveryEmail(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email:rfc']]);
        $email = strtolower(trim((string) $validated['email']));

        $user = User::with('securityState')->where('email', $email)->first();
        if (! $user || ! $user->securityState?->totp_enabled) {
            return response()->json(['message' => 'If an eligible account exists, a recovery email has been sent.']);
        }

        $plainToken = $this->recoveryService->createEmailToken(
            TwoFactorRecoveryService::OWNER_USER,
            (string) $user->id,
            $request->ip(),
            $request->userAgent(),
        );
        $frontendUrl = rtrim((string) config('app.frontend_url', ''), '/');
        $link = $frontendUrl !== ''
            ? "{$frontendUrl}/login?recovery_token={$plainToken}"
            : "{$request->getSchemeAndHttpHost()}/login?recovery_token={$plainToken}";

        Mail::to($user->email)->send(new TwoFactorRecoveryLinkMail($link));
        AuditLog::record('auth.2fa.recovery_email.requested', 'users', (string) $user->id);

        return response()->json([
            'message' => 'If an eligible account exists, a recovery email has been sent.',
            'masked_email' => EmailMask::mask($user->email),
        ]);
    }

    public function completeTwoFactorRecoveryEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recovery_token' => ['required', 'string', 'min:24'],
        ]);

        $token = $this->recoveryService->consumeEmailToken(
            TwoFactorRecoveryService::OWNER_USER,
            (string) $validated['recovery_token'],
        );
        if (! $token) {
            return response()->json(['message' => 'Recovery token is invalid or expired.'], 422);
        }

        $user = User::with('securityState')->find($token->recoverable_id);
        if (! $user) {
            return response()->json(['message' => 'Account no longer exists.'], 422);
        }

        $this->recoveryService->resetUserTwoFactor($user, 'email_fallback');
        TwoFactorRecoveryToken::where('recoverable_type', TwoFactorRecoveryService::OWNER_USER)
            ->where('recoverable_id', (string) $user->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        return response()->json([
            'message' => 'Two-factor settings were reset. Please sign in and configure 2FA again.',
        ]);
    }

    /**
     * GET /v1/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing(['role', 'tenant', 'branch', 'securityState']);

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * GET /v1/auth/session
     *
     * Queries: 1 SELECT role (loadMissing) + 1 SELECT branches = 2 queries.
     */
    public function session(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing(['role', 'tenant', 'branch', 'securityState']);

        return response()->json([
            'user' => $this->userPayload($user),
            'data' => $this->branchesForUser($user),
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        $security = $user->relationLoaded('securityState') ? $user->securityState : null;

        return [
            'id'                      => $user->id,
            'name'                    => $user->name,
            'email'                   => $user->email,
            'tenant_id'               => $user->tenant_id,
            'tenant_subdomain'        => $user->relationLoaded('tenant') ? $user->tenant?->subdomain : null,
            'branch_subdomain'        => ($user->relationLoaded('branch') && $user->branch)
                ? (string) ($user->branch->storefront_slug ?: BranchSubdomain::fromBranch($user->branch))
                : null,
            'branch_id'               => $user->branch_id,
            'role'                    => $user->relationLoaded('role') ? $user->role?->name : null,
            'email_verified_at'       => $user->email_verified_at,
            'is_active'               => (bool) $user->is_active,
            'permissions'             => $user->resolvedPermissions(),
            // Session timeout settings — used by the frontend inactivity timer.
            'session_timeout_enabled' => (bool) ($security?->session_timeout_enabled ?? false),
            'session_timeout_minutes' => (int) ($security?->session_timeout_minutes ?? 30),
        ];
    }

    private function branchesForUser(User $user): \Illuminate\Support\Collection
    {
        if (! $user->tenant_id) {
            return collect();
        }

        // Login runs without an authenticated Sanctum user, so BelongsToTenant global scope
        // does NOT apply — must scope explicitly by the logging-in user's tenant.
        $user->loadMissing('role');

        $query = Branch::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $user->tenant_id)
            ->orderBy('name');

        // Owners: all branches in tenant. Others: assigned branch only (PRD).
        if (! empty($user->branch_id) && $user->role?->name !== 'owner') {
            $query->where('id', $user->branch_id);
        }

        return $query->get()->map(function (Branch $branch) {
            $branch->setAttribute('subdomain', BranchSubdomain::fromBranch($branch));
            return $branch;
        });
    }

    /**
     * Append a row to the login_attempts table (append-only, no FK).
     */
    private function recordLoginAttempt(
        Request $request,
        string $email,
        bool $success,
        ?string $failureReason,
    ): void {
        DB::table('login_attempts')->insert([
            'email'          => $email,
            'ip_address'     => $request->ip(),
            'user_agent'     => substr((string) $request->userAgent(), 0, 500),
            'success'        => $success ? 1 : 0,
            'failure_reason' => $failureReason,
            'created_at'     => now(),
        ]);
    }
}

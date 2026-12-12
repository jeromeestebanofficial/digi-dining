<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserSecurityState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PinController extends Controller
{
    private const MAX_FAILED = 5;

    private const LOCKOUT_MINUTES = 15;

    public const DEFAULT_PIN = '999999';

    /**
     * GET /auth/security/pin
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $security = $this->getOrCreate($user);

        return response()->json([
            'data' => [
                'pin_set' => $security->pin_hash !== null,
                'pin_must_change' => (bool) $security->pin_must_change,
                'pin_locked' => $security->isPinLocked(),
                'pin_locked_until' => $security->pin_locked_until?->toIso8601String(),
            ],
        ]);
    }

    /**
     * POST /auth/security/pin/change
     *
     * Requires the current PIN (or default 999999 if never set) plus the new PIN.
     */
    public function change(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_pin' => ['required', 'string', 'digits:6'],
            'new_pin' => ['required', 'string', 'digits:6'],
        ]);

        $user = $request->user();
        $security = $this->getOrCreate($user);

        if ($security->isPinLocked()) {
            return response()->json([
                'message' => 'PIN is temporarily locked due to too many failed attempts.',
                'locked_until' => $security->pin_locked_until?->toIso8601String(),
            ], 423);
        }

        $stored = $security->pin_hash ?? Hash::make(self::DEFAULT_PIN);
        if (! Hash::check($validated['current_pin'], $stored)) {
            $this->trackPinFailure($security);

            return response()->json(['message' => 'Current PIN is incorrect.'], 422);
        }

        if ($validated['new_pin'] === self::DEFAULT_PIN) {
            return response()->json(['message' => 'PIN cannot be the default value. Please choose a different 6-digit PIN.'], 422);
        }

        $security->fill([
            'pin_hash' => Hash::make($validated['new_pin']),
            'pin_must_change' => false,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        AuditLog::record('auth.pin.changed', 'users', (string) $user->id);

        return response()->json(['message' => 'PIN updated successfully.']);
    }

    /**
     * POST /auth/security/pin/reset
     *
     * Resets the PIN back to the default (999999) and forces a change on next use.
     * Only for the currently authenticated user on their own account.
     */
    public function resetToDefault(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($request->input('current_password'), (string) $user->password)) {
            return response()->json(['message' => 'Password confirmation failed.'], 422);
        }

        $security = $this->getOrCreate($user);
        $security->fill([
            'pin_hash' => null,
            'pin_must_change' => true,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        AuditLog::record('auth.pin.reset', 'users', (string) $user->id);

        return response()->json(['message' => 'PIN has been reset to the default (999999). Please change it on next use.']);
    }

    /**
     * GET /auth/security/pin/verify-material
     *
     * Returns the verification material (bcrypt `pin_hash` + flags) required
     * to replay PinController::verifyForAction() locally while the device is
     * offline. Only `owner` and `manager` receive a hash — staff/cashier get a
     * 403 so we never distribute PIN material to accounts that cannot use it
     * anyway. The hash is Laravel-standard bcrypt (`$2y$` prefix, same cost as
     * the server), so the client can use the bcryptjs library to compare
     * entered PINs with identical semantics.
     *
     * Threat model / caveats (documented in frontend verifier too):
     *   - Six-digit PINs have a tiny search space (~1e6). An attacker who
     *     extracts the hash from IndexedDB can brute-force it offline with no
     *     rate limit. We mitigate by (a) only serving to authorised roles,
     *     (b) per-origin cache clear on logout/tenant switch, (c) replaying
     *     lockout on the client, and (d) keeping the server authoritative on
     *     replay (wrong PIN still fails at sync).
     *   - `pin_must_change` forces the user online — offline PIN-gated
     *     actions are blocked in that state to match server behaviour.
     *
     * Returns 410 Gone if PIN has not been set (forces online default-PIN path).
     */
    public function verifyMaterial(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing(['role', 'securityState']);

        $allowedRoles = ['owner', 'manager'];
        if (! in_array($user->role?->name, $allowedRoles, true)) {
            return response()->json([
                'message' => 'Your role is not authorised to retrieve PIN verification material.',
                'error_code' => 'pin_material_forbidden',
            ], 403);
        }

        $security = $this->getOrCreate($user);

        if ($security->pin_hash === null) {
            // Default PIN branch — never expose the default's hash; the client
            // should push the user online to change it before enabling offline
            // gated actions.
            return response()->json([
                'message' => 'PIN has never been set. Please change your default PIN before using this device offline.',
                'error_code' => 'pin_not_set',
            ], 410);
        }

        AuditLog::record('auth.pin.verify_material_issued', 'users', (string) $user->id, null, [
            'role' => $user->role?->name,
        ]);

        return response()->json([
            'data' => [
                // Laravel bcrypt hash — starts with `$2y$<cost>$...`. Client MUST
                // treat this as opaque and compare via a bcrypt implementation
                // (bcryptjs) that supports $2y$ / $2a$ / $2b$ interchangeably.
                'pin_hash' => $security->pin_hash,
                'pin_must_change' => (bool) $security->pin_must_change,
                'pin_locked' => $security->isPinLocked(),
                'pin_locked_until' => $security->pin_locked_until?->toIso8601String(),
                // Invalidation metadata — the client stores this and refreshes
                // its cache when the user changes PIN online (or after N days).
                'hash_updated_at' => $security->updated_at?->toIso8601String(),
                'max_failed' => self::MAX_FAILED,
                'lockout_minutes' => self::LOCKOUT_MINUTES,
                'issued_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * GET /auth/security/pin/verify-material/managers
     *
     * Small bundle of bcrypt hashes for every tenant owner/manager who has set a
     * non-default PIN. Authorised for sessions that may PIN-gate refunds or voids
     * so a cashier tablet can verify a walking manager without swapping logins.
     *
     * Users still using the implicit default PIN are omitted — those approvals
     * must occur online (matching verify-material single-user behaviour).
     */
    public function managerVerifyMaterialBundle(Request $request): JsonResponse
    {
        $actor = $request->user();

        if (! $actor->hasPermission('payments.refund') && ! $actor->hasPermission('orders.void')) {
            return response()->json([
                'message' => 'You are not authorised to retrieve manager PIN verification material.',
                'error_code' => 'pin_material_forbidden',
            ], 403);
        }

        $rows = [];

        $tenantUsers = User::query()
            ->where('tenant_id', $actor->tenant_id)
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('name', ['owner', 'manager']))
            ->with('securityState')
            ->get();

        foreach ($tenantUsers as $u) {
            $security = $u->securityState;
            if (! $security || $security->pin_hash === null) {
                continue;
            }

            $rows[] = [
                'user_id' => $u->id,
                'name' => $u->name,
                'pin_hash' => $security->pin_hash,
                'pin_must_change' => (bool) $security->pin_must_change,
                'pin_locked' => $security->isPinLocked(),
                'pin_locked_until' => $security->pin_locked_until?->toIso8601String(),
            ];
        }

        AuditLog::record('auth.pin.manager_bundle_issued', 'users', (string) $actor->id, null, [
            'row_count' => count($rows),
        ]);

        return response()->json([
            'data' => [
                'users' => $rows,
                'max_failed' => self::MAX_FAILED,
                'lockout_minutes' => self::LOCKOUT_MINUTES,
                'issued_at' => now()->toIso8601String(),
            ],
        ]);
    }

    // ── Static helper used by OrderController / PaymentController ────────

    /**
     * Verify a PIN for a sensitive action.
     *
     * Returns null on success, or a string error message on failure.
     * Role restriction: only owners and managers may authorise these actions.
     */
    public static function verifyForAction(User $user, string $pin): ?string
    {
        $user->loadMissing(['role', 'securityState']);

        $allowedRoles = ['owner', 'manager'];
        if (! in_array($user->role?->name, $allowedRoles, true)) {
            return 'Your role is not authorised to perform this action.';
        }

        $security = $user->securityState;
        if (! $security) {
            return 'Security profile not found. Please contact support.';
        }

        if ($security->isPinLocked()) {
            return 'PIN is temporarily locked due to too many failed attempts. Try again later.';
        }

        // Lazily treat default PIN when pin_hash has never been set.
        if ($security->pin_hash === null) {
            if ($pin !== self::DEFAULT_PIN) {
                return 'Incorrect PIN. (Hint: the default PIN is 999999.)';
            }
            // Correct default — force change for next time.
            $security->fill(['pin_must_change' => true])->save();

            return null;
        }

        if ($security->pin_must_change) {
            return 'You must change your default PIN in Security Settings before performing this action.';
        }

        if (! Hash::check($pin, (string) $security->pin_hash)) {
            // Track failures
            $attempts = ((int) $security->pin_failed_attempts) + 1;
            $update = ['pin_failed_attempts' => $attempts];
            if ($attempts >= self::MAX_FAILED) {
                $update['pin_locked_until'] = now()->addMinutes(self::LOCKOUT_MINUTES);
                AuditLog::record('auth.pin.locked', 'users', (string) $user->id, null, [
                    'attempts' => $attempts,
                ]);
            }
            $security->fill($update)->save();

            return 'Incorrect PIN.';
        }

        // Reset counter on success.
        if ((int) $security->pin_failed_attempts > 0) {
            $security->fill(['pin_failed_attempts' => 0, 'pin_locked_until' => null])->save();
        }

        return null;
    }

    // ── Private helpers ──────────────────────────────────────────────────

    private function getOrCreate(User $user): UserSecurityState
    {
        return $user->securityState ?? $user->securityState()->create(['failed_login_attempts' => 0]);
    }

    private function trackPinFailure(UserSecurityState $security): void
    {
        $attempts = ((int) $security->pin_failed_attempts) + 1;
        $update = ['pin_failed_attempts' => $attempts];
        if ($attempts >= self::MAX_FAILED) {
            $update['pin_locked_until'] = now()->addMinutes(self::LOCKOUT_MINUTES);
        }
        $security->fill($update)->save();
    }
}

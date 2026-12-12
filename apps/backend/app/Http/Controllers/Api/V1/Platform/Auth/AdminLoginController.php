<?php

namespace App\Http\Controllers\Api\V1\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\AdminLoginRequest;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Services\TwoFactorRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class AdminLoginController extends Controller
{
    private const TOKEN_TTL_HOURS = 8;
    public function __construct(
        private readonly TwoFactorRecoveryService $recoveryService,
    ) {}

    public function login(AdminLoginRequest $request): JsonResponse
    {
        $maxAttempts    = (int) config('platform.login_max_attempts', 5);
        $lockoutMinutes = (int) config('platform.login_lockout_minutes', 15);
        $email = strtolower(trim((string) $request->input('email')));

        $admin = Admin::where('email', $email)->first();

        // Lockout check (must happen before credentials check to prevent timing oracle).
        if ($admin && $admin->isLocked()) {
            AuditLog::create([
                'tenant_id'     => null,
                'actor_type'    => 'system',
                'actor_id'      => null,
                'action'        => 'platform.login.locked',
                'resource_type' => 'admins',
                'resource_id'   => $admin->id,
                'ip_address'    => $request->ip(),
                'user_agent'    => $request->userAgent(),
                'metadata'      => ['email' => $email, 'retry_after' => $admin->locked_until->toIso8601String()],
                'created_at'    => now(),
            ]);

            return response()->json([
                'message'     => 'Account temporarily locked due to too many failed attempts. Please try again later.',
                'error_code'  => 'account_locked',
                'retry_after' => $admin->locked_until->toIso8601String(),
            ], 429);
        }

        // Credential validation.
        if (! $admin || ! Hash::check((string) $request->input('password'), (string) $admin->password)) {
            if ($admin) {
                $attempts = $admin->failed_login_attempts + 1;
                $update   = ['failed_login_attempts' => $attempts];
                if ($attempts >= $maxAttempts) {
                    $update['locked_until'] = now()->addMinutes($lockoutMinutes);
                }
                $admin->forceFill($update)->save();
            }

            AuditLog::create([
                'tenant_id'     => null,
                'actor_type'    => 'system',
                'actor_id'      => null,
                'action'        => 'platform.login.failed',
                'resource_type' => 'admins',
                'resource_id'   => $admin?->id,
                'ip_address'    => $request->ip(),
                'user_agent'    => $request->userAgent(),
                'metadata'      => [
                    'email'    => $email,
                    'reason'   => $admin ? 'wrong_password' : 'unknown_email',
                    'attempts' => $admin?->failed_login_attempts ?? 0,
                ],
                'created_at'    => now(),
            ]);

            $remaining = $admin
                ? max(0, $maxAttempts - $admin->failed_login_attempts)
                : null;

            return response()->json([
                'message'            => 'Invalid email or password.',
                'attempts_remaining' => $remaining,
            ], 422);
        }

        // Account active check.
        if (! $admin->is_active) {
            AuditLog::create([
                'tenant_id'     => null,
                'actor_type'    => 'system',
                'actor_id'      => null,
                'action'        => 'platform.login.failed',
                'resource_type' => 'admins',
                'resource_id'   => $admin->id,
                'ip_address'    => $request->ip(),
                'user_agent'    => $request->userAgent(),
                'metadata'      => ['reason' => 'account_inactive'],
                'created_at'    => now(),
            ]);

            return response()->json([
                'message'    => 'Your account is deactivated.',
                'error_code' => 'account_deactivated',
            ], 403);
        }

        // 2FA check if enabled.
        if ($admin->totp_enabled) {
            $totpCode = (string) $request->input('totp_code', '');
            $recoveryCode = (string) $request->input('recovery_code', '');

            if (! $totpCode && ! $recoveryCode) {
                return response()->json([
                    'message'    => 'Two-factor authentication code or recovery code required.',
                    'error_code' => 'totp_required',
                ], 422);
            }

            $valid = false;
            $via = 'totp';
            if ($totpCode !== '') {
                $valid = $this->verifyTotp((string) $admin->totp_secret, $totpCode);
            } else {
                $via = 'recovery_code';
                $valid = $this->recoveryService->consumeCode(
                    TwoFactorRecoveryService::OWNER_ADMIN,
                    (string) $admin->id,
                    $recoveryCode,
                );
            }

            if (! $valid) {
                AuditLog::create([
                    'tenant_id'     => null,
                    'actor_type'    => 'system',
                    'actor_id'      => null,
                    'action'        => 'platform.login.totp_failed',
                    'resource_type' => 'admins',
                    'resource_id'   => $admin->id,
                    'ip_address'    => $request->ip(),
                    'user_agent'    => $request->userAgent(),
                    'metadata'      => ['reason' => $via === 'recovery_code' ? 'invalid_recovery_code' : 'invalid_totp_code'],
                    'created_at'    => now(),
                ]);

                return response()->json([
                    'message'    => $via === 'recovery_code' ? 'Invalid recovery code.' : 'Invalid two-factor authentication code.',
                    'error_code' => $via === 'recovery_code' ? 'recovery_code_invalid' : 'totp_invalid',
                ], 422);
            }
        }

        // Success — reset lockout state.
        $admin->forceFill([
            'failed_login_attempts' => 0,
            'locked_until'          => null,
        ])->save();

        // Single-session for admins: revoke prior tokens.
        $admin->tokens()->delete();

        $expiresAt = now()->addHours(self::TOKEN_TTL_HOURS);
        $newToken  = $admin->createToken('platform_token', ['*'], $expiresAt);

        $admin->forceFill(['last_login_at' => now()])->save();

        auth('admin')->setUser($admin);

        AuditLog::record('platform.login.success', 'admins', (string) $admin->id);

        return response()->json([
            'token'      => $newToken->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'admin'      => [
                'id'           => $admin->id,
                'name'         => $admin->name,
                'email'        => $admin->email,
                'totp_enabled' => $admin->totp_enabled,
            ],
        ]);
    }

    private function verifyTotp(string $secret, string $code): bool
    {
        if (! class_exists(\PragmaRX\Google2FA\Google2FA::class)) {
            return false;
        }
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        return (bool) $google2fa->verifyKey($secret, $code);
    }
}

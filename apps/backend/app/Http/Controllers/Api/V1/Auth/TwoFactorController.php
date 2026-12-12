<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\TwoFactorRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorRecoveryService $recoveryService,
    ) {}

    /**
     * GET /auth/security/2fa/setup
     *
     * Generates a TOTP secret and QR code URI for the authenticated user.
     * The secret is temporarily stored but 2FA is NOT yet enabled until
     * the user confirms with a valid OTP code via /enable.
     */
    public function setup(Request $request): JsonResponse
    {
        if (! $this->libraryAvailable()) {
            return response()->json(['message' => '2FA library not available. Run: composer require pragmarx/google2fa'], 503);
        }

        $user      = $request->user();
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $secret    = $google2fa->generateSecretKey();

        $security = $user->securityState ?? $user->securityState()->create(['failed_login_attempts' => 0]);
        $security->fill(['totp_secret' => $secret])->save();

        $qrCodeUri = $google2fa->getQRCodeUrl(
            config('app.name', 'DigiDining'),
            $user->email,
            $secret,
        );

        return response()->json([
            'secret'      => $secret,
            'qr_code_uri' => $qrCodeUri,
            'message'     => 'Scan the QR code with your authenticator app, then confirm with the 6-digit code.',
        ]);
    }

    /**
     * POST /auth/security/2fa/enable
     *
     * Verifies the OTP and enables 2FA for the user.
     */
    public function enable(Request $request): JsonResponse
    {
        if (! $this->libraryAvailable()) {
            return response()->json(['message' => '2FA library not available.'], 503);
        }

        $request->validate([
            'totp_code' => ['required', 'string', 'digits:6'],
            'recovery_codes_acknowledged' => ['required', 'boolean', 'accepted'],
        ]);

        $user     = $request->user();
        $security = $user->securityState;

        if (! $security?->totp_secret) {
            return response()->json(['message' => 'Call /auth/security/2fa/setup first to generate a secret.'], 422);
        }

        if ($security->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is already enabled.'], 422);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $google2fa->setWindow(1);

        if (! $google2fa->verifyKey((string) $security->totp_secret, (string) $request->input('totp_code'))) {
            return response()->json(['message' => 'Invalid authentication code. Please try again.'], 422);
        }

        $security->fill([
            'totp_enabled'    => true,
            'totp_enabled_at' => now(),
        ])->save();

        $recoveryCodes = $this->recoveryService->regenerateCodes(
            TwoFactorRecoveryService::OWNER_USER,
            (string) $user->id,
        );

        AuditLog::record('auth.2fa.enabled', 'users', (string) $user->id);
        AuditLog::record('auth.2fa.recovery_codes.generated', 'users', (string) $user->id, null, null, [
            'count' => count($recoveryCodes),
        ]);

        return response()->json([
            'message' => 'Two-factor authentication has been enabled.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    /**
     * POST /auth/security/2fa/disable
     *
     * Requires current password confirmation + a valid OTP to disable 2FA.
     */
    public function disable(Request $request): JsonResponse
    {
        if (! $this->libraryAvailable()) {
            return response()->json(['message' => '2FA library not available.'], 503);
        }

        $request->validate([
            'totp_code'       => ['required', 'string', 'digits:6'],
            'current_password'=> ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($request->input('current_password'), (string) $user->password)) {
            return response()->json(['message' => 'Password confirmation failed.'], 422);
        }

        $security = $user->securityState;

        if (! $security?->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $google2fa->setWindow(1);

        if (! $google2fa->verifyKey((string) $security->totp_secret, (string) $request->input('totp_code'))) {
            return response()->json(['message' => 'Invalid authentication code.'], 422);
        }

        $security->fill([
            'totp_enabled'    => false,
            'totp_secret'     => null,
            'totp_enabled_at' => null,
        ])->save();
        $this->recoveryService->regenerateCodes(TwoFactorRecoveryService::OWNER_USER, (string) $user->id, 0);

        AuditLog::record('auth.2fa.disabled', 'users', (string) $user->id);

        return response()->json(['message' => 'Two-factor authentication has been disabled.']);
    }

    public function regenerateCodes(Request $request): JsonResponse
    {
        $request->validate([
            'totp_code' => ['required', 'string', 'digits:6'],
            'current_password' => ['required', 'string'],
        ]);

        $user = $request->user();
        if (! Hash::check((string) $request->input('current_password'), (string) $user->password)) {
            return response()->json(['message' => 'Password confirmation failed.'], 422);
        }

        $security = $user->securityState;
        if (! $security?->totp_enabled || ! $security->totp_secret) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $google2fa->setWindow(1);
        if (! $google2fa->verifyKey((string) $security->totp_secret, (string) $request->input('totp_code'))) {
            return response()->json(['message' => 'Invalid authentication code.'], 422);
        }

        $codes = $this->recoveryService->regenerateCodes(
            TwoFactorRecoveryService::OWNER_USER,
            (string) $user->id,
        );

        AuditLog::record('auth.2fa.recovery_codes.regenerated', 'users', (string) $user->id, null, null, [
            'count' => count($codes),
        ]);

        return response()->json([
            'message' => 'Recovery codes regenerated.',
            'recovery_codes' => $codes,
        ]);
    }

    private function libraryAvailable(): bool
    {
        return class_exists(\PragmaRX\Google2FA\Google2FA::class);
    }
}

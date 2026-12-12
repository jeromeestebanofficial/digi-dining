<?php

namespace App\Http\Controllers\Api\V1\Platform\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\TwoFactorRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class Admin2FAController extends Controller
{
    public function __construct(
        private readonly TwoFactorRecoveryService $recoveryService,
    ) {}

    public function setup(Request $request): JsonResponse
    {
        if (! $this->google2faAvailable()) {
            return response()->json(['message' => 'TOTP library not installed. Run: composer require pragmarx/google2fa'], 503);
        }

        $admin     = $request->user();
        $google2fa = new \PragmaRX\Google2FA\Google2FA();

        // Generate a new secret (not saved until confirmed via enable).
        $secret = $google2fa->generateSecretKey();

        // Temporarily store the pending secret (overwritten on each setup call).
        $admin->forceFill(['totp_secret' => $secret])->save();

        $qrCodeUri = $google2fa->getQRCodeUrl(
            config('app.name', 'DigiDining Platform'),
            $admin->email,
            $secret,
        );

        return response()->json([
            'secret'      => $secret,
            'qr_code_uri' => $qrCodeUri,
            'message'     => 'Scan the QR code with your authenticator app, then call /2fa/enable with the 6-digit code.',
        ]);
    }

    public function enable(Request $request): JsonResponse
    {
        if (! $this->google2faAvailable()) {
            return response()->json(['message' => 'TOTP library not installed.'], 503);
        }

        $request->validate([
            'totp_code' => ['required', 'string', 'digits:6'],
            'recovery_codes_acknowledged' => ['required', 'boolean', 'accepted'],
        ]);

        $admin = $request->user();

        if (! $admin->totp_secret) {
            return response()->json(['message' => 'Call /platform/2fa/setup first.'], 422);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();

        if (! $google2fa->verifyKey($admin->totp_secret, (string) $request->input('totp_code'))) {
            return response()->json(['message' => 'Invalid authentication code. Please try again.'], 422);
        }

        $admin->forceFill([
            'totp_enabled'    => true,
            'totp_enabled_at' => now(),
        ])->save();
        $recoveryCodes = $this->recoveryService->regenerateCodes(
            TwoFactorRecoveryService::OWNER_ADMIN,
            (string) $admin->id,
        );

        AuditLog::record('platform.2fa.enabled', 'admins', (string) $admin->id);
        AuditLog::record('platform.2fa.recovery_codes.generated', 'admins', (string) $admin->id);

        return response()->json([
            'message' => 'Two-factor authentication has been enabled.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        if (! $this->google2faAvailable()) {
            return response()->json(['message' => 'TOTP library not installed.'], 503);
        }

        $request->validate(['totp_code' => ['required', 'string', 'digits:6']]);

        $admin = $request->user();

        if (! $admin->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();

        if (! $google2fa->verifyKey((string) $admin->totp_secret, (string) $request->input('totp_code'))) {
            return response()->json(['message' => 'Invalid authentication code.'], 422);
        }

        $admin->forceFill([
            'totp_enabled'    => false,
            'totp_secret'     => null,
            'totp_enabled_at' => null,
        ])->save();
        $this->recoveryService->regenerateCodes(TwoFactorRecoveryService::OWNER_ADMIN, (string) $admin->id, 0);

        AuditLog::record('platform.2fa.disabled', 'admins', (string) $admin->id);

        return response()->json(['message' => 'Two-factor authentication has been disabled.']);
    }

    public function regenerateCodes(Request $request): JsonResponse
    {
        $request->validate(['totp_code' => ['required', 'string', 'digits:6']]);
        $admin = $request->user();

        if (! $admin->totp_enabled || ! $admin->totp_secret) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        if (! $google2fa->verifyKey((string) $admin->totp_secret, (string) $request->input('totp_code'))) {
            return response()->json(['message' => 'Invalid authentication code.'], 422);
        }

        $codes = $this->recoveryService->regenerateCodes(
            TwoFactorRecoveryService::OWNER_ADMIN,
            (string) $admin->id,
        );
        AuditLog::record('platform.2fa.recovery_codes.regenerated', 'admins', (string) $admin->id);

        return response()->json([
            'message' => 'Recovery codes regenerated.',
            'recovery_codes' => $codes,
        ]);
    }

    private function google2faAvailable(): bool
    {
        return class_exists(\PragmaRX\Google2FA\Google2FA::class);
    }
}

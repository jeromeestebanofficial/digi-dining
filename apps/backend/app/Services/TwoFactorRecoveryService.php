<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\TwoFactorRecoveryCode;
use App\Models\TwoFactorRecoveryToken;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TwoFactorRecoveryService
{
    public const OWNER_USER = 'user';
    public const OWNER_ADMIN = 'admin';

    /**
     * @return array<int, string>
     */
    public function regenerateCodes(string $ownerType, string $ownerId, int $count = 10): array
    {
        TwoFactorRecoveryCode::where('recoverable_type', $ownerType)
            ->where('recoverable_id', $ownerId)
            ->delete();

        $plainCodes = [];
        for ($i = 0; $i < $count; $i++) {
            $plain = strtoupper(Str::random(4) . '-' . Str::random(4));
            $plainCodes[] = $plain;
            TwoFactorRecoveryCode::create([
                'recoverable_type' => $ownerType,
                'recoverable_id' => $ownerId,
                'code_hash' => Hash::make($plain),
                'used_at' => null,
            ]);
        }

        return $plainCodes;
    }

    public function consumeCode(string $ownerType, string $ownerId, string $code): bool
    {
        $normalized = strtoupper(trim($code));
        $codes = TwoFactorRecoveryCode::where('recoverable_type', $ownerType)
            ->where('recoverable_id', $ownerId)
            ->whereNull('used_at')
            ->get();

        foreach ($codes as $entry) {
            if (Hash::check($normalized, $entry->code_hash)) {
                $entry->forceFill(['used_at' => now()])->save();
                return true;
            }
        }

        return false;
    }

    public function createEmailToken(string $ownerType, string $ownerId, ?string $ip = null, ?string $userAgent = null): string
    {
        $plainToken = Str::random(64);

        TwoFactorRecoveryToken::where('recoverable_type', $ownerType)
            ->where('recoverable_id', $ownerId)
            ->where('purpose', 'email_fallback')
            ->whereNull('used_at')
            ->delete();

        TwoFactorRecoveryToken::create([
            'recoverable_type' => $ownerType,
            'recoverable_id' => $ownerId,
            'purpose' => 'email_fallback',
            'token_hash' => Hash::make($plainToken),
            'expires_at' => now()->addMinutes(20),
            'requested_ip' => $ip,
            'requested_user_agent' => $userAgent ? substr($userAgent, 0, 1000) : null,
        ]);

        return $plainToken;
    }

    public function consumeEmailToken(string $ownerType, string $plainToken): ?TwoFactorRecoveryToken
    {
        $tokens = TwoFactorRecoveryToken::where('recoverable_type', $ownerType)
            ->where('purpose', 'email_fallback')
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->get();

        foreach ($tokens as $token) {
            if (Hash::check($plainToken, $token->token_hash)) {
                $token->forceFill([
                    'verified_at' => now(),
                    'used_at' => now(),
                ])->save();

                return $token;
            }
        }

        return null;
    }

    public function resetUserTwoFactor(User $user, ?string $actor = null): void
    {
        $security = $user->securityState;
        if ($security) {
            $security->forceFill([
                'totp_enabled' => false,
                'totp_secret' => null,
                'totp_enabled_at' => null,
                'active_token_id' => null,
            ])->save();
        }

        $this->regenerateCodes(self::OWNER_USER, (string) $user->id);
        $user->tokens()->delete();

        AuditLog::record('auth.2fa.recovery.completed', 'users', (string) $user->id, null, null, [
            'actor' => $actor ?? 'system',
        ]);
    }

    public function resetAdminTwoFactor(Admin $admin, ?string $actor = null): void
    {
        $admin->forceFill([
            'totp_enabled' => false,
            'totp_secret' => null,
            'totp_enabled_at' => null,
        ])->save();

        $this->regenerateCodes(self::OWNER_ADMIN, (string) $admin->id);
        $admin->tokens()->delete();

        AuditLog::record('platform.2fa.recovery.completed', 'admins', (string) $admin->id, null, null, [
            'actor' => $actor ?? 'system',
        ]);
    }
}

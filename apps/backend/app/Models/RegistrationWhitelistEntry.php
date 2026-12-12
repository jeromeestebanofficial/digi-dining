<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class RegistrationWhitelistEntry extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const BRANCH_BANDS = ['1', '2_5', '5_plus'];

    public const PAIN_POINTS = [
        'manual_inventory',
        'slow_pos',
        'high_waste',
        'staffing',
        'reporting',
        'other',
    ];

    protected $fillable = [
        'email',
        'job_title',
        'branch_band',
        'pain_point',
        'status',
        'invite_token_hash',
        'invite_expires_at',
        'invite_sent_at',
        'used_at',
        'reviewed_at',
        'reviewed_by_platform_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'invite_expires_at' => 'datetime',
            'invite_sent_at' => 'datetime',
            'used_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public static function hashInviteToken(string $plainToken): string
    {
        return hash_hmac('sha256', $plainToken, (string) config('app.key'));
    }

    public static function verifyInviteToken(string $plainToken, string $storedHash): bool
    {
        return hash_equals($storedHash, self::hashInviteToken($plainToken));
    }

    /**
     * New opaque random invite token (store hash only; return plain once for email).
     */
    public static function generatePlainInviteToken(): string
    {
        return Str::random(64);
    }

    public static function registrationWhitelistRequired(): bool
    {
        return (bool) config('digidining.registration_whitelist_enabled');
    }

    /**
     * Returns null if the invite is valid for the given email; otherwise a user-facing error message.
     */
    public static function whitelistInviteRequestError(?string $submittedEmail, string $plainToken): ?string
    {
        if (! self::registrationWhitelistRequired()) {
            return null;
        }

        $plainToken = trim($plainToken);
        if ($plainToken === '') {
            return 'A registration invitation token is required.';
        }

        $submittedEmail = strtolower(trim((string) $submittedEmail));
        if ($submittedEmail === '') {
            return null;
        }

        $hash = self::hashInviteToken($plainToken);

        $entry = self::query()
            ->where('invite_token_hash', $hash)
            ->where('status', self::STATUS_APPROVED)
            ->whereNull('used_at')
            ->where('invite_expires_at', '>', now())
            ->first();

        if (! $entry) {
            return 'This registration invitation is invalid or has expired.';
        }

        if ($submittedEmail !== strtolower($entry->email)) {
            return 'This invitation can only be used with the email address it was sent to ('.$entry->email.').';
        }

        return null;
    }

    /**
     * Whether this email may use send-otp / verify-otp / register with the given plain invite token.
     */
    public static function inviteValidForEmail(string $email, string $plainToken): bool
    {
        return self::whitelistInviteRequestError($email, $plainToken) === null;
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_platform_admin_id');
    }
}

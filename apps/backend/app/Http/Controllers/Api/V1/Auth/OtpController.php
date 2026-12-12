<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Mail\OtpVerificationMail;
use App\Models\RegistrationOtp;
use App\Models\RegistrationWhitelistEntry;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class OtpController extends Controller
{
    private const TTL_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    private function hashCode(string $email, string $code): string
    {
        return hash_hmac('sha256', strtolower(trim($email)).'|'.$code, (string) config('app.key'));
    }

    /**
     * POST /api/v1/auth/send-otp
     * Generates a 6-digit code, stores it in the database, and emails it.
     */
    public function send(Request $request): JsonResponse
    {
        $rules = [
            'email' => ['required', 'email:rfc'],
        ];
        if (RegistrationWhitelistEntry::registrationWhitelistRequired()) {
            $rules['invite_token'] = ['required', 'string', 'min:32', 'max:128'];
        }
        $request->validate($rules);

        $email = strtolower(trim($request->email));
        if (RegistrationWhitelistEntry::registrationWhitelistRequired()) {
            $plainInvite = (string) $request->input('invite_token');
            $inviteErr = RegistrationWhitelistEntry::whitelistInviteRequestError($email, $plainInvite);
            if ($inviteErr !== null) {
                return response()->json(['message' => $inviteErr], 422);
            }
        }

        if (User::where('email', $email)->exists()) {
            return response()->json([
                'message' => 'An account with this email already exists.',
            ], 422);
        }

        // Prevent spam — rate limit to 1 send per 60 seconds
        $rateLimitKey = "otp_rate:{$email}";
        if (Cache::has($rateLimitKey)) {
            $rateUntil = (int) Cache::get("otp_rate_until:{$email}", now()->timestamp + 60);

            return response()->json([
                'message' => 'Please wait 60 seconds before requesting another code.',
                'retry_after' => max(1, $rateUntil - now()->timestamp),
            ], 429);
        }

        // Generate and store the code (10 min TTL) in the database.
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        RegistrationOtp::query()->updateOrCreate(
            ['email' => $email],
            [
                'code_hash' => $this->hashCode($email, $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            ]
        );
        Cache::put($rateLimitKey, true, now()->addSeconds(60));
        Cache::put("otp_rate_until:{$email}", now()->addSeconds(60)->timestamp, now()->addSeconds(60));

        // Queue email so the API response is not blocked by SMTP latency.
        try {
            Mail::to($email)->queue(new OtpVerificationMail($code, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Failed to send email. Please try again.'], 500);
        }

        return response()->json([
            'message' => 'Verification code sent.',
            'expires_in' => self::TTL_MINUTES * 60,
        ]);
    }

    /**
     * POST /api/v1/auth/verify-otp
     * Verifies the submitted code against the database record.
     */
    public function verify(Request $request): JsonResponse
    {
        $rules = [
            'email' => ['required', 'email:rfc'],
            'code' => ['required', 'string', 'size:6'],
        ];
        if (RegistrationWhitelistEntry::registrationWhitelistRequired()) {
            $rules['invite_token'] = ['required', 'string', 'min:32', 'max:128'];
        }
        $request->validate($rules);

        $email = strtolower(trim($request->email));
        $code = trim($request->code);

        if (RegistrationWhitelistEntry::registrationWhitelistRequired()) {
            $plainInvite = (string) $request->input('invite_token');
            $inviteErr = RegistrationWhitelistEntry::whitelistInviteRequestError($email, $plainInvite);
            if ($inviteErr !== null) {
                return response()->json(['message' => $inviteErr], 422);
            }
        }

        if (User::where('email', $email)->exists()) {
            return response()->json([
                'message' => 'An account with this email already exists.',
            ], 422);
        }

        $row = RegistrationOtp::query()->where('email', $email)->first();

        // Code missing or expired
        if (! $row || $row->expires_at->isPast()) {
            if ($row) {
                $row->delete();
            }

            return response()->json(['message' => 'Code has expired. Please request a new one.'], 410);
        }

        $attempts = (int) $row->attempts;

        // Too many wrong attempts — invalidate
        if ($attempts >= self::MAX_ATTEMPTS) {
            $row->delete();

            return response()->json(['message' => 'Too many attempts. Please request a new code.'], 429);
        }

        $expectedHash = $this->hashCode($email, $code);
        if (! hash_equals($row->code_hash, $expectedHash)) {
            $row->increment('attempts');
            $newAttempts = (int) $row->fresh()->attempts;
            $remaining = self::MAX_ATTEMPTS - $newAttempts;

            return response()->json([
                'message' => 'Incorrect code.',
                'attempts_remaining' => max(0, $remaining),
            ], 422);
        }

        // ✓ Valid — remove pending OTP
        $row->delete();

        // Issue a short-lived "email verified" token the frontend sends with the register payload
        $verifiedToken = hash('sha256', $email.now()->timestamp.config('app.key'));
        Cache::put("otp_verified:{$email}", $verifiedToken, now()->addMinutes(30));

        return response()->json([
            'message' => 'Email verified.',
            'verified_token' => $verifiedToken,
        ]);
    }
}

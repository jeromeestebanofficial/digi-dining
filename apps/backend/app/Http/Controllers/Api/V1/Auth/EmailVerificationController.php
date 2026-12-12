<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EmailVerificationToken;
use App\Models\User;
use App\Mail\EmailVerificationMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Mail;

class EmailVerificationController extends Controller
{
    /**
     * GET /api/v1/auth/verify-email/{token}
     */
    public function verify(string $token): JsonResponse|RedirectResponse
    {
        $record = EmailVerificationToken::where('token', $token)->first();

        if (! $record) {
            return response()->json(['message' => 'Invalid verification link.'], 404);
        }

        if ($record->isUsed()) {
            return response()->json(['message' => 'This link has already been used.'], 409);
        }

        if ($record->isExpired()) {
            return response()->json(['message' => 'This verification link has expired. Please request a new one.'], 410);
        }

        $record->update(['used_at' => now()]);
        $record->user->update(['email_verified_at' => now()]);

        AuditLog::record('auth.email.verified', 'users', (string) $record->user_id, null, [
            'email' => $record->user->email,
        ]);

        $frontendUrl = config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5173'));

        return redirect("{$frontendUrl}/login?verified=1");
    }

    /**
     * POST /api/v1/auth/resend-verification
     */
    public function resend(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email', 'exists:users,email']]);

        $user = User::where('email', $request->email)->firstOrFail();

        if ($user->isEmailVerified()) {
            return response()->json(['message' => 'Email is already verified.'], 409);
        }

        // Invalidate old tokens.
        $user->emailVerificationTokens()->whereNull('used_at')->update(['used_at' => now()]);

        $verificationToken = EmailVerificationToken::create([
            'user_id'    => $user->id,
            'token'      => Str::random(64),
            'expires_at' => now()->addHours(48),
            'created_at' => now(),
        ]);

        Mail::to($user->email)->send(new EmailVerificationMail($user, $verificationToken->token));

        AuditLog::record('auth.email.verification.sent', 'users', (string) $user->id, null, [
            'email' => $user->email,
        ]);

        return response()->json(['message' => 'Verification email resent.']);
    }
}

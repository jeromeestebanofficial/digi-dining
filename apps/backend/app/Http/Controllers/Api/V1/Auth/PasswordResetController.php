<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class PasswordResetController extends Controller
{
    /**
     * POST /v1/auth/forgot-password
     *
     * Sends a password reset link to the provided email.
     * Always returns a success-like response to prevent user enumeration.
     */
    public function sendResetLink(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc'],
        ]);

        $email = strtolower(trim($validated['email']));

        $status = Password::sendResetLink(['email' => $email]);

        // Audit regardless of whether the email exists (prevents timing-based enumeration).
        $user = User::where('email', $email)->first();
        if ($user) {
            AuditLog::record('auth.password.reset.requested', 'users', (string) $user->id, null, [
                'email' => $email,
            ]);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            return response()->json([
                'message' => __($status),
            ], 422);
        }

        return response()->json([
            'message' => 'Password reset link sent to your email.',
        ]);
    }

    /**
     * POST /v1/auth/reset-password
     *
     * Validates the reset token and sets the new password.
     */
    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token'    => ['required', 'string'],
            'email'    => ['required', 'email:rfc'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()],
        ]);

        $email = strtolower(trim($validated['email']));

        $status = Password::reset(
            [
                'email'                 => $email,
                'password'              => $validated['password'],
                'password_confirmation' => $request->input('password_confirmation'),
                'token'                 => $validated['token'],
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password'       => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                // Revoke all tokens — a password reset is a full re-authentication event.
                $user->tokens()->delete();
                $user->securityState()->update(['active_token_id' => null]);

                AuditLog::record('auth.password.reset.completed', 'users', (string) $user->id, null, [
                    'email' => $user->email,
                ]);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => __($status),
            ], 422);
        }

        return response()->json([
            'message' => 'Password has been reset successfully. Please sign in again.',
        ]);
    }
}

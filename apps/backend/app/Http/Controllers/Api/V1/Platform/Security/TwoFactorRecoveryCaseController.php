<?php

namespace App\Http\Controllers\Api\V1\Platform\Security;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TwoFactorRecoveryCase;
use App\Models\User;
use App\Services\TwoFactorRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TwoFactorRecoveryCaseController extends Controller
{
    public function __construct(
        private readonly TwoFactorRecoveryService $recoveryService,
    ) {}

    public function open(Request $request, string $tenantId, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
            'verification_notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $user = User::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $userId)
            ->firstOrFail();

        $case = TwoFactorRecoveryCase::create([
            'recoverable_type' => TwoFactorRecoveryService::OWNER_USER,
            'recoverable_id' => (string) $user->id,
            'opened_by_admin_id' => (string) $request->user('admin')->id,
            'status' => 'opened',
            'reason' => $validated['reason'] ?? null,
            'verification_notes' => $validated['verification_notes'] ?? null,
        ]);

        AuditLog::record('platform.2fa.recovery_case.opened', 'two_factor_recovery_cases', (string) $case->id);
        return response()->json(['message' => 'Recovery case opened.', 'data' => $case], 201);
    }

    public function startCooldown(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'verification_notes' => ['required', 'string', 'max:4000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $case = TwoFactorRecoveryCase::findOrFail($id);
        if ($case->status !== 'opened') {
            return response()->json(['message' => 'Case cannot enter cooling-off from current status.'], 422);
        }

        $case->forceFill([
            'status' => 'cooling_off',
            'verification_notes' => $validated['verification_notes'],
            'reason' => $validated['reason'] ?? $case->reason,
            'decided_by_admin_id' => (string) $request->user('admin')->id,
            'decided_at' => now(),
            'cooldown_ends_at' => now()->addHours(24),
        ])->save();

        AuditLog::record('platform.2fa.recovery_case.cooling_off_started', 'two_factor_recovery_cases', (string) $case->id);
        return response()->json(['message' => 'Cooling-off started.', 'data' => $case]);
    }

    public function finalize(Request $request, string $id): JsonResponse
    {
        $case = TwoFactorRecoveryCase::findOrFail($id);
        if ($case->status !== 'cooling_off') {
            return response()->json(['message' => 'Case is not in cooling-off state.'], 422);
        }
        if (! $case->cooldown_ends_at || $case->cooldown_ends_at->isFuture()) {
            return response()->json([
                'message' => 'Cooling-off period has not elapsed.',
                'cooldown_ends_at' => $case->cooldown_ends_at?->toIso8601String(),
            ], 422);
        }

        $user = User::findOrFail((int) $case->recoverable_id);
        $this->recoveryService->resetUserTwoFactor($user, 'manual_ops');

        $case->forceFill([
            'status' => 'completed',
            'completed_at' => now(),
            'decided_by_admin_id' => (string) $request->user('admin')->id,
        ])->save();

        AuditLog::record('platform.2fa.recovery_case.completed', 'two_factor_recovery_cases', (string) $case->id);
        return response()->json(['message' => '2FA reset completed.', 'data' => $case]);
    }
}

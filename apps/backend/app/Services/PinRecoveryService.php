<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\Auth\PinController;
use App\Mail\PinRecoveryOtpMail;
use App\Models\AuditLog;
use App\Models\PinRecoveryOtp;
use App\Models\PinResetRequest;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\EmailMask;
use App\Support\UserNotificationTypes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class PinRecoveryService
{
    private const OTP_TTL_MINUTES = 12;

    private const RECOVERY_TICKET_TTL_MINUTES = 15;

    private const MAX_OTP_SENDS_PER_HOUR = 5;

    private const CACHE_RATE_PREFIX = 'pin_recovery_otp_hour:';

    private const CACHE_TICKET_PREFIX = 'pin_recovery_ticket:';

    public function sendEmailOtp(User $user): array
    {
        $user->loadMissing('role');
        if (! in_array($user->role?->name, ['owner', 'manager'], true)) {
            abort(403, 'PIN recovery by email is only available for owner and manager accounts.');
        }

        $rateKey = self::CACHE_RATE_PREFIX.$user->id;
        $sends = (int) Cache::get($rateKey, 0);
        if ($sends >= self::MAX_OTP_SENDS_PER_HOUR) {
            throw ValidationException::withMessages([
                'email' => ['Too many recovery codes sent. Try again in about an hour.'],
            ]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($user, $code): void {
            PinRecoveryOtp::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            PinRecoveryOtp::query()->create([
                'user_id' => $user->id,
                'otp_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
                'created_at' => now(),
            ]);
        });

        Cache::put($rateKey, $sends + 1, now()->addHour());

        $mailable = new PinRecoveryOtpMail($code, self::OTP_TTL_MINUTES);
        Mail::to($user->email)->send($mailable);

        AuditLog::record('auth.pin.recovery_otp_sent', 'users', (string) $user->id, null, [
            'method' => 'email_otp',
        ]);

        return [
            'masked_email' => EmailMask::mask((string) $user->email),
            'expires_in_seconds' => self::OTP_TTL_MINUTES * 60,
        ];
    }

    public function verifyEmailOtp(User $user, string $otp): array
    {
        $user->loadMissing('role');
        if (! in_array($user->role?->name, ['owner', 'manager'], true)) {
            abort(403, 'PIN recovery by email is only available for owner and manager accounts.');
        }

        if (! preg_match('/^\d{6}$/', $otp)) {
            throw ValidationException::withMessages([
                'otp' => ['Enter the 6-digit code from your email.'],
            ]);
        }

        $row = PinRecoveryOtp::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();

        if (! $row || ! Hash::check($otp, $row->otp_hash)) {
            throw ValidationException::withMessages([
                'otp' => ['That code is incorrect or has expired. Request a new code if needed.'],
            ]);
        }

        $row->update(['consumed_at' => now()]);

        $token = Str::random(64);
        $cacheKey = self::CACHE_TICKET_PREFIX.hash('sha256', $token);
        Cache::put($cacheKey, [
            'user_id' => $user->id,
            'purpose' => 'pin_recovery_email',
        ], now()->addMinutes(self::RECOVERY_TICKET_TTL_MINUTES));

        return [
            'recovery_token' => $token,
            'expires_in_seconds' => self::RECOVERY_TICKET_TTL_MINUTES * 60,
        ];
    }

    public function completeEmailRecovery(User $user, string $recoveryToken, string $newPin, string $confirmPin): void
    {
        if ($newPin !== $confirmPin) {
            throw ValidationException::withMessages([
                'new_pin' => ['New PIN and confirmation do not match.'],
            ]);
        }

        if ($newPin === PinController::DEFAULT_PIN) {
            throw ValidationException::withMessages([
                'new_pin' => ['PIN cannot be the default value. Choose a different 6-digit PIN.'],
            ]);
        }

        if (! preg_match('/^\d{6}$/', $newPin)) {
            throw ValidationException::withMessages([
                'new_pin' => ['PIN must be exactly 6 digits.'],
            ]);
        }

        $cacheKey = self::CACHE_TICKET_PREFIX.hash('sha256', $recoveryToken);
        $payload = Cache::get($cacheKey);
        if (! is_array($payload)
            || (int) ($payload['user_id'] ?? 0) !== (int) $user->id
            || ($payload['purpose'] ?? '') !== 'pin_recovery_email') {
            throw ValidationException::withMessages([
                'recovery_token' => ['This recovery session has expired. Verify your code again.'],
            ]);
        }

        Cache::forget($cacheKey);

        $security = $user->securityState ?? $user->securityState()->create(['failed_login_attempts' => 0]);
        $security->fill([
            'pin_hash' => Hash::make($newPin),
            'pin_must_change' => false,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        AuditLog::record('auth.pin.recovery_completed', 'users', (string) $user->id, null, null, [
            'method' => 'email_otp',
        ]);
    }

    public function createManagerResetRequest(User $requestor): PinResetRequest
    {
        $requestor->loadMissing('role', 'branch');
        if (($requestor->role?->name ?? '') !== 'staff') {
            abort(403, 'Only staff accounts can request PIN reset through a manager.');
        }

        if ($requestor->branch_id === null || $requestor->branch_id === '') {
            abort(422, 'Your account has no branch assignment. Contact an owner.');
        }

        $existing = PinResetRequest::query()
            ->where('requestor_user_id', $requestor->id)
            ->where('status', 'pending')
            ->first();

        if ($existing) {
            return $existing;
        }

        $req = PinResetRequest::query()->create([
            'id' => Uuid::uuid4()->toString(),
            'tenant_id' => $requestor->tenant_id,
            'branch_id' => $requestor->branch_id,
            'requestor_user_id' => $requestor->id,
            'status' => 'pending',
            'reviewer_user_id' => null,
            'resolved_at' => null,
            'created_at' => now(),
        ]);

        $this->notifyManagersOfRequest($req);

        AuditLog::record(
            'auth.pin.recovery_requested',
            'users',
            (string) $requestor->id,
            null,
            null,
            [
                'pin_reset_request_id' => $req->id,
                'branch_id' => $req->branch_id,
            ],
        );

        return $req;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, PinResetRequest>
     */
    public function listPendingForReviewer(User $reviewer, ?string $branchIdQuery): \Illuminate\Database\Eloquent\Collection
    {
        $reviewer->loadMissing('role');
        $role = $reviewer->role?->name ?? 'staff';
        if (! in_array($role, ['owner', 'manager'], true)) {
            abort(403, 'Only managers and owners can view PIN reset requests.');
        }

        $branchId = BranchAccess::isOwner($reviewer)
            ? ($branchIdQuery !== null && $branchIdQuery !== '' ? trim($branchIdQuery) : null)
            : (string) $reviewer->branch_id;

        if (! BranchAccess::isOwner($reviewer) && ($branchId === '' || $branchId === null)) {
            abort(403, 'No branch assignment for this account.');
        }

        $q = PinResetRequest::query()
            ->with(['requestor.role', 'requestor.branch', 'branch'])
            ->where('tenant_id', $reviewer->tenant_id)
            ->where('status', 'pending');

        if ($branchId !== null && $branchId !== '') {
            $q->where('branch_id', $branchId);
        }

        return $q->orderByDesc('created_at')->get();
    }

    public function getRequestForReviewer(User $reviewer, string $id): PinResetRequest
    {
        $req = PinResetRequest::query()
            ->with(['requestor.role', 'requestor.branch', 'branch'])
            ->where('tenant_id', $reviewer->tenant_id)
            ->where('id', $id)
            ->firstOrFail();

        BranchAccess::assertResourceBranch($reviewer, $req->branch_id);

        return $req;
    }

    /**
     * @return array{0: PinResetRequest, 1: bool} Second value: true if this call transitioned the request from pending.
     */
    public function approveRequest(User $reviewer, string $requestId, string $authorizerPin): array
    {
        $err = PinController::verifyForAction($reviewer, $authorizerPin);
        if ($err !== null) {
            throw ValidationException::withMessages(['authorizer_pin' => [$err]]);
        }

        return DB::transaction(function () use ($reviewer, $requestId): array {
            $req = PinResetRequest::query()
                ->where('tenant_id', $reviewer->tenant_id)
                ->where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            BranchAccess::assertResourceBranch($reviewer, $req->branch_id);

            if ($req->status !== 'pending') {
                return [$req->fresh(['requestor.role', 'requestor.branch', 'branch']), false];
            }

            $target = User::query()
                ->where('tenant_id', $reviewer->tenant_id)
                ->where('id', $req->requestor_user_id)
                ->firstOrFail();

            $this->applyDefaultPinReset($target, $reviewer, 'manager_approved', [
                'pin_reset_request_id' => $req->id,
            ]);

            $req->update([
                'status' => 'approved',
                'reviewer_user_id' => $reviewer->id,
                'resolved_at' => now(),
            ]);

            $this->notifyRequestorOutcome($target, true, $reviewer);

            return [$req->fresh(['requestor.role', 'requestor.branch', 'branch']), true];
        });
    }

    /**
     * @return array{0: PinResetRequest, 1: bool}
     */
    public function rejectRequest(User $reviewer, string $requestId, string $authorizerPin): array
    {
        $err = PinController::verifyForAction($reviewer, $authorizerPin);
        if ($err !== null) {
            throw ValidationException::withMessages(['authorizer_pin' => [$err]]);
        }

        return DB::transaction(function () use ($reviewer, $requestId): array {
            $req = PinResetRequest::query()
                ->where('tenant_id', $reviewer->tenant_id)
                ->where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            BranchAccess::assertResourceBranch($reviewer, $req->branch_id);

            if ($req->status !== 'pending') {
                return [$req->fresh(['requestor.role', 'requestor.branch', 'branch']), false];
            }

            $target = User::query()
                ->where('tenant_id', $reviewer->tenant_id)
                ->where('id', $req->requestor_user_id)
                ->firstOrFail();

            $req->update([
                'status' => 'rejected',
                'reviewer_user_id' => $reviewer->id,
                'resolved_at' => now(),
            ]);

            AuditLog::record('auth.pin.recovery_manager_rejected', 'users', (string) $target->id, null, null, [
                'reviewer_id' => $reviewer->id,
                'reviewer_name' => $reviewer->name,
                'pin_reset_request_id' => $req->id,
            ]);

            $this->notifyRequestorOutcome($target, false, $reviewer);

            return [$req->fresh(['requestor.role', 'requestor.branch', 'branch']), true];
        });
    }

    /**
     * Reset target user to default PIN state (null hash, must change). Used by manager approval and direct staff reset.
     */
    public function applyDefaultPinReset(User $target, User $actor, string $method, array $metadata = []): void
    {
        $security = $target->securityState ?? $target->securityState()->create(['failed_login_attempts' => 0]);
        $security->fill([
            'pin_hash' => null,
            'pin_must_change' => true,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
        ])->save();

        $meta = array_merge([
            'method' => $method,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'target_id' => $target->id,
            'target_name' => $target->name,
            'branch_id' => $target->branch_id,
        ], $metadata);

        $action = match ($method) {
            'manager_approved' => 'auth.pin.recovery_manager_approved',
            'manager_direct' => 'auth.pin.recovery_manager_direct',
            default => 'auth.pin.recovery_reset',
        };

        AuditLog::record($action, 'users', (string) $target->id, null, null, $meta);
    }

    private function notifyManagersOfRequest(PinResetRequest $req): void
    {
        $req->loadMissing('requestor');
        $recipients = $this->managersAndOwnersForBranch($req->tenant_id, $req->branch_id);

        $delivery = app(UserNotificationDeliveryService::class);
        $name = $req->requestor?->name ?? 'Staff member';
        $deepLink = '/staff/pin-requests/'.$req->id;

        foreach ($recipients as $user) {
            if ((int) $user->id === (int) $req->requestor_user_id) {
                continue;
            }
            $delivery->notify(
                $user,
                UserNotificationTypes::SECURITY_PIN_RESET_REQUEST,
                'PIN reset requested',
                "{$name} requested a PIN reset at your branch.",
                [
                    'pin_reset_request_id' => $req->id,
                    'deep_link' => $deepLink,
                    'branch_id' => $req->branch_id,
                ],
            );
        }
    }

    private function notifyRequestorOutcome(User $target, bool $approved, User $reviewer): void
    {
        $delivery = app(UserNotificationDeliveryService::class);
        if ($approved) {
            $delivery->notify(
                $target,
                UserNotificationTypes::SECURITY_PIN_RESET_RESULT,
                'PIN reset approved',
                "{$reviewer->name} approved your PIN reset. Your PIN is now the default (999999) until you set a new one in Security.",
                [
                    'approved' => true,
                    'reviewer_id' => $reviewer->id,
                ],
            );
        } else {
            $delivery->notify(
                $target,
                UserNotificationTypes::SECURITY_PIN_RESET_RESULT,
                'PIN reset declined',
                "{$reviewer->name} did not approve your PIN reset request. Contact them if you still need help.",
                [
                    'approved' => false,
                    'reviewer_id' => $reviewer->id,
                ],
            );
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function managersAndOwnersForBranch(string $tenantId, string $branchId): Collection
    {
        return User::query()
            ->with('role')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get()
            ->filter(function (User $u) use ($branchId) {
                $name = $u->role?->name;
                if ($name === 'owner') {
                    return BranchAccess::userMayAccessBranch($u, $branchId);
                }
                if ($name === 'manager') {
                    return (string) $u->branch_id === (string) $branchId;
                }

                return false;
            })
            ->values();
    }
}

<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\Auth\PinController;
use App\Mail\StaffInvitationMail;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Invitation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\BranchSubdomain;
use App\Support\UserNotificationTypes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffService
{
    private function assertActorMayTargetStaff(User $actor, User $target): void
    {
        if (BranchAccess::isOwner($actor)) {
            return;
        }

        if ($target->branch_id === null || $target->branch_id === '') {
            abort(403, 'You cannot manage this user.');
        }

        if ((string) $actor->branch_id !== (string) $target->branch_id) {
            abort(403, 'You cannot manage staff outside your branch.');
        }
    }

    private function assertOwner(User $actor): void
    {
        if (($actor->role?->name ?? 'staff') !== 'owner') {
            throw new AuthorizationException('Only owners can manage role permissions.');
        }
    }

    /**
     * Dispatch invitation mail with delivery metadata.
     * - queue default != sync => queued
     * - queue default == sync => sent immediately
     */
    private function dispatchInvitationMail(Invitation $invitation, string $rawToken, User $actor): string
    {
        $mailable = new StaffInvitationMail($invitation, $rawToken, $actor);
        $queueConnection = (string) config('queue.default', 'sync');

        if ($queueConnection === 'sync') {
            Mail::to($invitation->email)->send($mailable);

            return 'sent';
        }

        Mail::to($invitation->email)->queue($mailable);

        return 'queued';
    }

    /**
     * Manager/owner resets a staff member's action PIN to the default (999999) with must-change,
     * after verifying the actor's own PIN.
     */
    public function resetStaffPin(User $actor, int $targetUserId, string $authorizerPin): void
    {
        $err = PinController::verifyForAction($actor, $authorizerPin);
        if ($err !== null) {
            throw ValidationException::withMessages(['authorizer_pin' => [$err]]);
        }

        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $targetUserId)
            ->with('role')
            ->firstOrFail();

        if (($target->role?->name ?? '') !== 'staff') {
            abort(422, 'PIN reset from Staff Management applies to staff accounts only.');
        }

        $this->assertActorMayTargetStaff($actor, $target);
        $this->enforceHierarchy($actor, 'staff', 'reset PIN for');

        app(PinRecoveryService::class)->applyDefaultPinReset($target, $actor, 'manager_direct', [
            'source' => 'staff_management',
        ]);
    }

    /**
     * List staff visible to the actor.
     * Owner: all staff in tenant. Manager: only staff in their branch.
     */
    public function list(User $actor, ?string $branchId = null): Collection
    {
        $query = User::with(['role', 'branch'])
            ->where('tenant_id', $actor->tenant_id);

        // Non-owner users can only see their own branch.
        $roleName = $actor->role?->name;
        if ($roleName !== 'owner') {
            $query->where('branch_id', $actor->branch_id);
        } elseif ($branchId) {
            $query->where(function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)
                    ->orWhereNull('branch_id'); // owners have no branch
            });
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Send a staff invitation.
     *
     * Hierarchy enforcement:
     *   - Owner can invite manager or staff
     *   - Manager can invite staff only
     */
    public function invite(User $actor, array $data): Invitation
    {
        $targetRole = Role::withoutGlobalScopes()
            ->where('id', $data['role_id'])
            ->where('tenant_id', $actor->tenant_id)
            ->firstOrFail();

        $this->enforceHierarchy($actor, $targetRole->name, 'invite');

        $targetBranch = Branch::where('id', $data['branch_id'])
            ->where('tenant_id', $actor->tenant_id)
            ->firstOrFail();

        if (! BranchAccess::isOwner($actor) && (string) $targetBranch->id !== (string) $actor->branch_id) {
            abort(403, 'You can only invite staff to your assigned branch.');
        }

        // Prevent duplicate active invitations.
        $existing = Invitation::where('tenant_id', $actor->tenant_id)
            ->where('email', strtolower($data['email']))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();

        if ($existing) {
            throw ValidationException::withMessages([
                'email' => ['An active invitation already exists for this email.'],
            ]);
        }

        // Prevent inviting existing users.
        $existingUser = User::withoutGlobalScopes()
            ->where('email', strtolower($data['email']))
            ->where('tenant_id', $actor->tenant_id)
            ->first();

        if ($existingUser) {
            throw ValidationException::withMessages([
                'email' => ['A user with this email already exists in your organization.'],
            ]);
        }

        $token = Str::random(64);

        $invitation = Invitation::create([
            'tenant_id' => $actor->tenant_id,
            'branch_id' => $targetBranch->id,
            'role_id' => $data['role_id'],
            'invited_by' => $actor->id,
            'email' => strtolower($data['email']),
            'token' => hash('sha256', $token),
            'status' => 'pending',
            'expires_at' => now()->addHours(48),
        ]);

        $deliveryMode = $this->dispatchInvitationMail($invitation, $token, $actor);
        $invitation->setAttribute('delivery_mode', $deliveryMode);

        AuditLog::record('staff.invited', 'invitations', $invitation->id, null, [
            'email' => $data['email'],
            'role' => $targetRole->name,
            'branch' => $targetBranch->id,
        ]);

        return $invitation;
    }

    /**
     * Accept an invitation and create the user account.
     */
    public function acceptInvitation(string $rawToken, array $data): array
    {
        $hashedToken = hash('sha256', $rawToken);
        $invitation = Invitation::withoutGlobalScope('tenant')
            ->where(function ($query) use ($hashedToken, $rawToken) {
                // Support both hashed (current) and legacy plain tokens.
                $query->where('token', $hashedToken)
                    ->orWhere('token', $rawToken);
            })
            ->first();

        if (! $invitation) {
            throw ValidationException::withMessages([
                'token' => ['Invalid invitation token. Please request a new invitation link.'],
            ]);
        }

        if ($invitation->status !== 'pending') {
            throw ValidationException::withMessages([
                'token' => ['This invitation is no longer valid. Please request a new invitation link.'],
            ]);
        }

        if ($invitation->isExpired()) {
            $invitation->update(['status' => 'expired']);
            throw ValidationException::withMessages([
                'token' => ['This invitation has expired.'],
            ]);
        }

        // Create user.
        $user = User::create([
            'name' => $data['name'],
            'email' => $invitation->email,
            'password' => $data['password'],
            'tenant_id' => $invitation->tenant_id,
            'branch_id' => $invitation->branch_id,
            'role_id' => $invitation->role_id,
            'is_active' => true,
            'must_change_password' => true,
            'email_verified_at' => now(), // invited users are pre-verified
        ]);
        $user->loadMissing(['role', 'tenant', 'branch']);

        $invitation->update([
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        $newToken = $user->createToken('auth_token');
        $apiToken = $newToken->plainTextToken;
        $newTokenId = $newToken->accessToken->id;

        // Record active token for single-session enforcement.
        $user->securityState()->create([
            'failed_login_attempts' => 0,
            'active_token_id' => $newTokenId,
        ]);

        AuditLog::record('auth.invitation.accepted', 'users', (string) $user->id, null, [
            'invitation_id' => $invitation->id,
            'role_id' => $invitation->role_id,
            'branch_id' => $invitation->branch_id,
        ]);

        // Notify the user who sent the invitation.
        if ($invitation->invited_by) {
            $inviter = User::find($invitation->invited_by);
            if ($inviter) {
                app(UserNotificationDeliveryService::class)->notify(
                    $inviter,
                    UserNotificationTypes::STAFF_ACCEPTED,
                    "{$user->name} accepted your invitation",
                    "{$user->name} joined as {$user->role?->name} at " . ($user->branch?->name ?? 'your organisation') . '.',
                    ['user_id' => $user->id, 'deep_link' => '/staff'],
                );
            }
        }

        return [
            'token' => $apiToken,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'tenant_id' => $user->tenant_id,
                'tenant_subdomain' => $user->tenant?->subdomain,
                'branch_subdomain' => $user->branch
                    ? (string) ($user->branch->storefront_slug ?: BranchSubdomain::fromBranch($user->branch))
                    : null,
                'branch_id' => $user->branch_id,
                'role_id' => $user->role_id,
                'role' => $user->role?->name,
                'must_change_password' => true,
            ],
        ];
    }

    /**
     * Resend an existing invitation with a fresh token.
     */
    public function resendInvitation(User $actor, string $invitationId): Invitation
    {
        $invitation = Invitation::where('id', $invitationId)
            ->where('tenant_id', $actor->tenant_id)
            ->whereIn('status', ['pending', 'expired'])
            ->firstOrFail();

        $newToken = Str::random(64);

        $invitation->update([
            'token' => hash('sha256', $newToken),
            'status' => 'pending',
            'expires_at' => now()->addHours(48),
            'resend_count' => $invitation->resend_count + 1,
        ]);

        $deliveryMode = $this->dispatchInvitationMail($invitation, $newToken, $actor);
        $invitation->setAttribute('delivery_mode', $deliveryMode);

        return $invitation;
    }

    /**
     * Deactivate a staff member (soft delete + revoke tokens).
     */
    public function deactivate(User $actor, int $userId): void
    {
        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $userId)
            ->firstOrFail();

        $this->assertActorMayTargetStaff($actor, $target);

        $targetRole = $target->role?->name ?? 'staff';
        $this->enforceHierarchy($actor, $targetRole, 'deactivate');

        $before = ['is_active' => true];

        $target->update(['is_active' => false]);
        $target->tokens()->delete();
        $target->clearPermissionCache();

        AuditLog::record('staff.deactivated', 'users', (string) $userId, $before, [
            'is_active' => false,
        ]);
    }

    /**
     * Reactivate a staff member after verifying the actor's PIN.
     */
    public function activate(User $actor, int $userId, string $authorizerPin): User
    {
        $err = PinController::verifyForAction($actor, $authorizerPin);
        if ($err !== null) {
            throw ValidationException::withMessages(['authorizer_pin' => [$err]]);
        }

        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $userId)
            ->firstOrFail();

        $this->assertActorMayTargetStaff($actor, $target);

        $targetRole = $target->role?->name ?? 'staff';
        $this->enforceHierarchy($actor, $targetRole, 'activate');

        if ($target->is_active) {
            return $target->fresh(['role', 'branch']);
        }

        $before = ['is_active' => false];

        $target->update(['is_active' => true]);
        $target->clearPermissionCache();

        AuditLog::record('staff.activated', 'users', (string) $userId, $before, [
            'is_active' => true,
        ]);

        return $target->fresh(['role', 'branch']);
    }

    /**
     * Transfer a staff member to a different branch.
     */
    public function transferBranch(User $actor, int $userId, string $newBranchId): User
    {
        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $userId)
            ->firstOrFail();

        $this->assertActorMayTargetStaff($actor, $target);

        // Verify the branch belongs to the same tenant.
        $newBranch = Branch::where('id', $newBranchId)
            ->where('tenant_id', $actor->tenant_id)
            ->firstOrFail();

        $this->enforceHierarchy($actor, $target->role?->name ?? 'staff', 'transfer');

        $before = ['branch_id' => $target->branch_id];

        $target->update(['branch_id' => $newBranchId]);
        $target->clearPermissionCache();

        AuditLog::record('staff.transferred', 'users', (string) $userId, $before, [
            'branch_id' => $newBranchId,
        ]);

        return $target->fresh(['role', 'branch']);
    }

    /**
     * Change a staff member's role.
     */
    public function updateRole(User $actor, int $userId, string $roleId): User
    {
        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $userId)
            ->firstOrFail();

        $this->assertActorMayTargetStaff($actor, $target);

        $newRole = Role::withoutGlobalScopes()
            ->where('id', $roleId)
            ->where('tenant_id', $actor->tenant_id)
            ->firstOrFail();

        // Enforce hierarchy for the target role being assigned.
        $this->enforceHierarchy($actor, $newRole->name, 'assign');

        $before = ['role_id' => $target->role_id];

        $target->update(['role_id' => $roleId]);
        $target->clearPermissionCache();

        AuditLog::record('staff.role_changed', 'users', (string) $userId, $before, [
            'role_id' => $roleId,
            'role' => $newRole->name,
        ]);

        // Notify the affected user of their role change.
        $fresh = $target->fresh(['role', 'branch']);
        app(UserNotificationDeliveryService::class)->notify(
            $fresh,
            UserNotificationTypes::STAFF_ROLE_CHANGED,
            'Your role has been updated',
            "Your account role was changed to {$newRole->name} by {$actor->name}.",
            ['deep_link' => '/settings/security'],
        );

        return $fresh;
    }

    /**
     * List pending/expired invitations for the tenant.
     */
    public function listInvitations(User $actor): Collection
    {
        return Invitation::with(['role', 'branch', 'inviter'])
            ->where('tenant_id', $actor->tenant_id)
            ->whereIn('status', ['pending', 'expired'])
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Return the full permission state for a staff member.
     *
     * @return array{user: array, role_permissions: string[], overrides: array, all_permissions: array}
     */
    public function getPermissions(User $actor, int $userId): array
    {
        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $userId)
            ->with('role')
            ->firstOrFail();

        $this->assertActorMayTargetStaff($actor, $target);

        $rolePerms = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $target->role_id)
            ->where('role_permissions.tenant_id', $target->tenant_id)
            ->pluck('permissions.name')
            ->toArray();

        $overrides = DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', $target->id)
            ->where('user_permissions.tenant_id', $target->tenant_id)
            ->select('permissions.name', 'user_permissions.granted')
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'granted' => (int) $r->granted])
            ->values()
            ->toArray();

        $allPerms = DB::table('permissions')
            ->select('name', 'group', 'description')
            ->orderBy('group')
            ->orderBy('name')
            ->get()
            ->toArray();

        return [
            'user' => ['id' => $target->id, 'name' => $target->name, 'role' => $target->role?->name],
            'role_permissions' => $rolePerms,
            'overrides' => $overrides,
            'all_permissions' => $allPerms,
        ];
    }

    /**
     * Replace all permission overrides for a staff member and clear permission cache.
     *
     * @param  array<int, array{name: string, granted: int}>  $overrides
     * @return array same shape as getPermissions()
     */
    public function updatePermissions(User $actor, int $userId, array $overrides): array
    {
        $target = User::where('tenant_id', $actor->tenant_id)
            ->where('id', $userId)
            ->with('role')
            ->firstOrFail();

        $this->assertActorMayTargetStaff($actor, $target);

        $this->enforceHierarchy($actor, $target->role?->name ?? 'staff', 'update permissions for');

        // Resolve permission IDs by name in one query.
        $names = array_column($overrides, 'name');
        $permMap = $names
            ? DB::table('permissions')->whereIn('name', $names)->pluck('id', 'name')->toArray()
            : [];

        // Snapshot before for audit.
        $before = DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', $target->id)
            ->where('user_permissions.tenant_id', $target->tenant_id)
            ->select('permissions.name', 'user_permissions.granted')
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'granted' => (int) $r->granted])
            ->values()
            ->toArray();

        // Replace all overrides atomically.
        DB::transaction(function () use ($target, $overrides, $permMap) {
            DB::table('user_permissions')
                ->where('user_id', $target->id)
                ->where('tenant_id', $target->tenant_id)
                ->delete();

            $now = now();
            foreach ($overrides as $override) {
                $permId = $permMap[$override['name']] ?? null;
                if (! $permId) {
                    continue;
                }
                DB::table('user_permissions')->insert([
                    'id' => Str::uuid()->toString(),
                    'tenant_id' => $target->tenant_id,
                    'user_id' => $target->id,
                    'permission_id' => $permId,
                    'granted' => (int) $override['granted'],
                    'created_at' => $now,
                ]);
            }
        });

        $target->clearPermissionCache();

        $after = array_values(array_map(
            fn ($o) => ['name' => $o['name'], 'granted' => (int) $o['granted']],
            $overrides,
        ));

        AuditLog::record(
            'staff.permissions_updated',
            'users',
            (string) $userId,
            ['overrides' => $before],
            ['overrides' => $after],
        );

        return $this->getPermissions($actor, $userId);
    }

    /**
     * Return all system roles with their effective role_permissions.
     *
     * @return array{roles: array<int, array{id: string, name: string, display_name: string, permissions: array<int, string>}>, all_permissions: array<int, array{name: string, group: string, description: string}>}
     */
    public function getRolePermissions(User $actor): array
    {
        $this->assertOwner($actor);

        $roles = Role::withoutGlobalScopes()
            ->where('tenant_id', $actor->tenant_id)
            ->where('is_system', true)
            ->orderByRaw("FIELD(name, 'owner', 'manager', 'staff')")
            ->get(['id', 'name', 'display_name']);

        $rows = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.tenant_id', $actor->tenant_id)
            ->whereIn('role_permissions.role_id', $roles->pluck('id')->all())
            ->select('role_permissions.role_id', 'permissions.name')
            ->get();

        $rolePerms = [];
        foreach ($rows as $row) {
            $rolePerms[$row->role_id][] = $row->name;
        }

        $allPerms = DB::table('permissions')
            ->select('name', 'group', 'description')
            ->orderBy('group')
            ->orderBy('name')
            ->get()
            ->map(fn ($p) => ['name' => $p->name, 'group' => $p->group, 'description' => $p->description])
            ->values()
            ->toArray();

        return [
            'roles' => $roles->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
                'display_name' => $role->display_name,
                'permissions' => array_values(array_unique($rolePerms[$role->id] ?? [])),
            ])->values()->toArray(),
            'all_permissions' => $allPerms,
        ];
    }

    /**
     * Replace role_permissions for a specific role.
     *
     * @param  array<int, string>  $permissions
     * @return array{id: string, name: string, display_name: string, permissions: array<int, string>}
     */
    public function updateRolePermissions(User $actor, string $roleId, array $permissions): array
    {
        $this->assertOwner($actor);

        $role = Role::withoutGlobalScopes()
            ->where('tenant_id', $actor->tenant_id)
            ->where('is_system', true)
            ->where('id', $roleId)
            ->firstOrFail();

        if ($role->name === 'owner') {
            throw new AuthorizationException('Owner role permissions cannot be modified.');
        }

        $requestedNames = array_values(array_unique($permissions));
        $permMap = empty($requestedNames)
            ? []
            : Permission::query()
                ->whereIn('name', $requestedNames)
                ->pluck('id', 'name')
                ->toArray();

        DB::transaction(function () use ($actor, $role, $requestedNames, $permMap) {
            DB::table('role_permissions')
                ->where('tenant_id', $actor->tenant_id)
                ->where('role_id', $role->id)
                ->delete();

            if (empty($requestedNames)) {
                return;
            }

            $now = now();
            $rows = [];
            foreach ($requestedNames as $permissionName) {
                $permissionId = $permMap[$permissionName] ?? null;
                if (! $permissionId) {
                    continue;
                }
                $rows[] = [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $actor->tenant_id,
                    'role_id' => $role->id,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                ];
            }

            if (! empty($rows)) {
                DB::table('role_permissions')->insert($rows);
            }
        });

        $affectedUsers = User::withoutGlobalScopes()
            ->where('tenant_id', $actor->tenant_id)
            ->where('role_id', $role->id)
            ->get(['id']);
        foreach ($affectedUsers as $user) {
            Cache::forget("user_permissions:{$user->id}");
        }

        AuditLog::record(
            'role.permissions_updated',
            'roles',
            (string) $role->id,
            null,
            ['role' => $role->name, 'permissions' => $requestedNames],
        );

        return [
            'id' => $role->id,
            'name' => $role->name,
            'display_name' => $role->display_name,
            'permissions' => $requestedNames,
        ];
    }

    /**
     * Enforce role hierarchy.
     *
     * - Owner can manage anyone (manager, staff)
     * - Manager can only manage staff
     * - Staff cannot manage anyone
     */
    private function enforceHierarchy(User $actor, string $targetRoleName, string $verb): void
    {
        $actorRole = $actor->role?->name ?? 'staff';

        $hierarchy = ['owner' => 3, 'manager' => 2, 'staff' => 1];

        $actorLevel = $hierarchy[$actorRole] ?? 0;
        $targetLevel = $hierarchy[$targetRoleName] ?? 0;

        if ($actorLevel <= $targetLevel) {
            throw ValidationException::withMessages([
                'role' => ["You cannot {$verb} a {$targetRoleName} with your current role."],
            ]);
        }
    }
}

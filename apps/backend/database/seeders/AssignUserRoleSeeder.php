<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use App\Services\RolePermissionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

class AssignUserRoleSeeder extends Seeder
{
    /**
     * Ensure users have a valid role so permission middleware can work.
     *
     * Behavior:
     * - Assigns the tenant's `owner` role to users with null role_id.
     * - Optional: SEED_ROLE_EMAIL can target one specific user email.
     * - Optional: SEED_ROLE_NAME can override role name (default: owner).
     *
     * Idempotent and safe to run multiple times.
     */
    public function run(): void
    {
        $targetEmail = trim((string) env('SEED_ROLE_EMAIL', ''));
        $targetRoleName = trim((string) env('SEED_ROLE_NAME', 'owner')) ?: 'owner';

        if ($targetEmail !== '') {
            $this->assignRoleToTargetEmail($targetEmail, $targetRoleName);
            return;
        }

        // Default mode: fix only users with missing role assignment.
        $users = User::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereNull('role_id')
            ->whereNotNull('tenant_id')
            ->get(['id', 'tenant_id', 'email']);

        foreach ($users as $user) {
            $this->assignRoleByName($user->id, (string) $user->tenant_id, 'owner');
        }
    }

    private function assignRoleToTargetEmail(string $email, string $roleName): void
    {
        $user = User::withoutGlobalScopes()
            ->where('email', $email)
            ->first(['id', 'tenant_id', 'email']);

        if (!$user || !$user->tenant_id) {
            $this->command?->warn("AssignUserRoleSeeder: user not found for email {$email}.");
            return;
        }

        $this->assignRoleByName($user->id, (string) $user->tenant_id, $roleName);
    }

    private function assignRoleByName(int|string $userId, string $tenantId, string $roleName): void
    {
        // Ensure role/permission mappings exist for this tenant.
        (new RolePermissionService())->seedForTenant($tenantId);

        $role = Role::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', $roleName)
            ->first(['id']);

        if (!$role) {
            $this->command?->warn("AssignUserRoleSeeder: role {$roleName} not found for tenant {$tenantId}.");
            return;
        }

        User::withoutGlobalScopes()
            ->where('id', $userId)
            ->update(['role_id' => $role->id]);

        Cache::forget("user_permissions:{$userId}");
    }
}


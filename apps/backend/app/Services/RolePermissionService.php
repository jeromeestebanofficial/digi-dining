<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class RolePermissionService
{
    /**
     * Seed role_permissions for a tenant's system roles.
     *
     * Called once during registration (inside the DB transaction).
     * Uses a single bulk INSERT for all rows (~30 rows total).
     */
    public function seedForTenant(string $tenantId): void
    {
        // Load all permission IDs keyed by name.
        $permissionMap = Permission::pluck('id', 'name')->toArray();

        if (empty($permissionMap)) {
            throw new \RuntimeException('Permissions table is empty. Run php artisan db:seed --class=PermissionSeeder before registering tenants.');
        }

        $allPermissionNames = array_keys($permissionMap);

        // Load tenant's system roles.
        $roles = Role::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_system', true)
            ->get(['id', 'name']);

        $now = now();
        $rows = [];

        foreach ($roles as $role) {
            $defaults = Permission::ROLE_DEFAULTS[$role->name] ?? [];

            // '*' means all permissions.
            $grantedNames = ($defaults === '*') ? $allPermissionNames : $defaults;

            foreach ($grantedNames as $permName) {
                if (!isset($permissionMap[$permName])) {
                    continue;
                }

                $rows[] = [
                    'id'            => Uuid::uuid4()->toString(),
                    'tenant_id'     => $tenantId,
                    'role_id'       => $role->id,
                    'permission_id' => $permissionMap[$permName],
                    'created_at'    => $now,
                ];
            }
        }

        if (!empty($rows)) {
            // Bulk insert in chunks of 100 to stay within MySQL packet limits.
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('role_permissions')->insert($chunk);
            }
        }
    }

    /**
     * Clear all cached permissions for users of a tenant.
     */
    public function clearTenantPermissionCache(string $tenantId): void
    {
        $userIds = \App\Models\User::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('id');

        foreach ($userIds as $userId) {
            \Illuminate\Support\Facades\Cache::forget("user_permissions:{$userId}");
        }
    }
}

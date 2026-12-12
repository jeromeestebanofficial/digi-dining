<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class SyncRolePermissionsSeeder extends Seeder
{
    /**
     * Backfill missing role_permissions rows for all tenants.
     *
     * When new permissions are added to Permission::MATRIX (e.g. the
     * inventory group), existing tenants' owner/manager/staff roles
     * won't have them yet. This seeder compares each system role's
     * expected permissions (from ROLE_DEFAULTS) against what already
     * exists in role_permissions and inserts only the missing rows.
     *
     * Idempotent — safe to run on every deploy.
     */
    public function run(): void
    {
        $permissionMap = Permission::pluck('id', 'name')->toArray();

        if (empty($permissionMap)) {
            $this->command?->warn('SyncRolePermissionsSeeder: permissions table is empty. Run PermissionSeeder first.');
            return;
        }

        $allPermissionNames = array_keys($permissionMap);

        $roles = Role::withoutGlobalScopes()
            ->where('is_system', true)
            ->get(['id', 'tenant_id', 'name']);

        $existingKeys = DB::table('role_permissions')
            ->select(['role_id', 'permission_id'])
            ->get()
            ->map(fn ($row) => $row->role_id . '|' . $row->permission_id)
            ->flip()
            ->toArray();

        $now   = now();
        $rows  = [];
        $affected = 0;

        foreach ($roles as $role) {
            $defaults = Permission::ROLE_DEFAULTS[$role->name] ?? [];

            if (empty($defaults)) {
                continue;
            }

            $grantedNames = ($defaults === '*') ? $allPermissionNames : $defaults;

            foreach ($grantedNames as $permName) {
                if (!isset($permissionMap[$permName])) {
                    continue;
                }

                $permId = $permissionMap[$permName];
                $key = $role->id . '|' . $permId;

                if (isset($existingKeys[$key])) {
                    continue;
                }

                $rows[] = [
                    'id'            => Uuid::uuid4()->toString(),
                    'tenant_id'     => $role->tenant_id,
                    'role_id'       => $role->id,
                    'permission_id' => $permId,
                    'created_at'    => $now,
                ];
                $affected++;
            }
        }

        if (!empty($rows)) {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('role_permissions')->insertOrIgnore($chunk);
            }
        }

        // Clear permission caches for affected tenants.
        $tenantIds = $roles->pluck('tenant_id')->unique();
        foreach ($tenantIds as $tenantId) {
            $userIds = \App\Models\User::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('id');

            foreach ($userIds as $userId) {
                Cache::forget("user_permissions:{$userId}");
            }
        }

        $this->command?->info("SyncRolePermissionsSeeder: inserted {$affected} missing role-permission rows across {$tenantIds->count()} tenant(s).");
    }
}

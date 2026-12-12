<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Ensures the `payments.refund` permission exists and grants it to every system
 * role that should have it per {@see Permission::ROLE_DEFAULTS} (owner via `*`,
 * manager explicitly — staff does not receive it).
 *
 * Idempotent. Use after deploys or when fixing tenants missing this pivot:
 * `php artisan db:seed --class=PaymentsRefundPermissionSeeder`
 *
 * Full `db:seed` already runs {@see PermissionSeeder} and {@see SyncRolePermissionsSeeder};
 * this seeder overlaps for `payments.refund` only and is safe to run additionally.
 */
class PaymentsRefundPermissionSeeder extends Seeder
{
    private const PERMISSION_NAME = 'payments.refund';

    public function run(): void
    {
        if (! isset(Permission::MATRIX['payments'][self::PERMISSION_NAME])) {
            $this->command?->error('payments.refund is not defined in Permission::MATRIX.');

            return;
        }

        $now = now();

        $permission = Permission::updateOrCreate(
            ['name' => self::PERMISSION_NAME],
            [
                'group' => 'payments',
                'description' => Permission::MATRIX['payments'][self::PERMISSION_NAME],
                'created_at' => $now,
            ],
        );

        $permissionId = $permission->id;

        $roles = Role::withoutGlobalScopes()
            ->where('is_system', true)
            ->get(['id', 'tenant_id', 'name']);

        $rows = [];

        foreach ($roles as $role) {
            $defaults = Permission::ROLE_DEFAULTS[$role->name] ?? [];

            $grant = ($defaults === '*')
                || (is_array($defaults) && in_array(self::PERMISSION_NAME, $defaults, true));

            if (! $grant) {
                continue;
            }

            $rows[] = [
                'id' => Uuid::uuid4()->toString(),
                'tenant_id' => $role->tenant_id,
                'role_id' => $role->id,
                'permission_id' => $permissionId,
                'created_at' => $now,
            ];
        }

        if ($rows !== []) {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('role_permissions')->insertOrIgnore($chunk);
            }
        }

        $tenantIds = $roles->pluck('tenant_id')->unique();
        foreach ($tenantIds as $tenantId) {
            User::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('id')
                ->each(fn (string $userId) => Cache::forget("user_permissions:{$userId}"));
        }

        $this->command?->info('PaymentsRefundPermissionSeeder: payments.refund synced for eligible roles.');
    }
}

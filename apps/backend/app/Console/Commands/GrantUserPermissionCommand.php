<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Grant a permission override to a user via user_permissions (granted=1).
 *
 * Usage:
 *   php artisan user:grant-permission user@example.com payments.refund
 */
class GrantUserPermissionCommand extends Command
{
    protected $signature = 'user:grant-permission
                            {email : User email address}
                            {permission : Permission name (e.g. payments.refund)}';

    protected $description = 'Grant a permission override to a user (adds user_permissions row with granted=1).';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $permissionName = (string) $this->argument('permission');

        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $this->error("No user found with email: {$email}");

            return self::FAILURE;
        }

        if ($user->tenant_id === null) {
            $this->error('User has no tenant_id; permission overrides are tenant-scoped.');

            return self::FAILURE;
        }

        $permission = Permission::query()->where('name', $permissionName)->first();
        if ($permission === null) {
            $this->error("Unknown permission: {$permissionName}. Run PermissionSeeder or check Permission::MATRIX.");

            return self::FAILURE;
        }

        $existing = DB::table('user_permissions')
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('permission_id', $permission->id)
            ->first();

        if ($existing !== null) {
            if ((int) $existing->granted === 1) {
                $this->info("User already has override grant for {$permissionName}.");

                return self::SUCCESS;
            }
            DB::table('user_permissions')
                ->where('id', $existing->id)
                ->update(['granted' => 1]);
            $this->info("Updated override to granted=1 for {$permissionName}.");
        } else {
            DB::table('user_permissions')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'permission_id' => $permission->id,
                'granted' => 1,
                'created_at' => now(),
            ]);
            $this->info("Granted {$permissionName} to {$email} (user_permissions).");
        }

        $user->clearPermissionCache();

        return self::SUCCESS;
    }
}

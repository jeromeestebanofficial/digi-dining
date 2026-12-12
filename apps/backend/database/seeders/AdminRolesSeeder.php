<?php

namespace Database\Seeders;

use App\Models\AdminPermission;
use App\Models\AdminRole;
use Illuminate\Database\Seeder;

class AdminRolesSeeder extends Seeder
{
    private const PERMISSIONS = [
        'dashboard' => [
            'platform.dashboard.view'   => 'View platform analytics dashboard',
        ],
        'tenants' => [
            'platform.tenants.view'     => 'View tenant list and details',
            'platform.tenants.manage'   => 'Activate / deactivate tenants',
        ],
        'users' => [
            'platform.users.view'       => 'View tenant users',
            'platform.users.manage'     => 'Block / unblock tenant users',
        ],
        'plans' => [
            'platform.plans.view'       => 'View billing plans',
            'platform.plans.manage'     => 'Create / update billing plans',
        ],
        'subscriptions' => [
            'platform.subscriptions.view'   => 'View subscription details',
            'platform.subscriptions.manage' => 'Override subscription state',
        ],
        'impersonation' => [
            'platform.impersonation.start'  => 'Start impersonation sessions',
            'platform.impersonation.view'   => 'View impersonation logs',
        ],
        'audit' => [
            'platform.audit.view'       => 'View audit logs',
            'platform.audit.export'     => 'Export audit logs',
        ],
        'feedback' => [
            'platform.feedback.view'    => 'View feedback reports',
        ],
        'metrics' => [
            'platform.metrics.view'     => 'View platform metrics',
        ],
        'whitelist' => [
            'platform.whitelist.manage' => 'Manage registration whitelist (beta invites)',
        ],
    ];

    public function run(): void
    {
        // Upsert all permissions.
        $permissionMap = [];
        foreach (self::PERMISSIONS as $group => $keys) {
            foreach ($keys as $key => $description) {
                $p = AdminPermission::firstOrCreate(
                    ['key' => $key],
                    ['description' => $description, 'group' => $group],
                );
                $permissionMap[$key] = $p->id;
            }
        }

        // Super Admin — all permissions.
        $superAdmin = AdminRole::firstOrCreate(
            ['slug' => 'super-admin'],
            ['name' => 'Super Admin', 'description' => 'Full platform access', 'is_system' => true],
        );
        $superAdmin->permissions()->sync(array_values($permissionMap));

        // Read-only Analyst — view-only permissions.
        $readOnly = AdminRole::firstOrCreate(
            ['slug' => 'analyst'],
            ['name' => 'Analyst', 'description' => 'Read-only platform access', 'is_system' => true],
        );
        $viewOnly = array_filter($permissionMap, fn ($_, $key) => str_contains($key, '.view'), ARRAY_FILTER_USE_BOTH);
        $readOnly->permissions()->sync(array_values($viewOnly));

        // Support — tenants/users view + manage, feedback view.
        $support = AdminRole::firstOrCreate(
            ['slug' => 'support'],
            ['name' => 'Support', 'description' => 'Tenant and user support access', 'is_system' => true],
        );
        $supportKeys = [
            'platform.dashboard.view',
            'platform.tenants.view',
            'platform.tenants.manage',
            'platform.users.view',
            'platform.users.manage',
            'platform.feedback.view',
            'platform.metrics.view',
        ];
        $support->permissions()->sync(
            array_values(array_filter($permissionMap, fn ($_, $k) => in_array($k, $supportKeys, true), ARRAY_FILTER_USE_BOTH))
        );
    }
}

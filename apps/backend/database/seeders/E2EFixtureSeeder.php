<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RolePermissionService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Minimal tenant + owner for Playwright full-stack (real Laravel API) tests.
 *
 * Run after base seeders (permissions, plans):
 *   php artisan db:seed --class=Database\\Seeders\\E2EFixtureSeeder
 *
 * Credentials (override via .env):
 *   E2E_OWNER_EMAIL    default owner@e2e-local.test
 *   E2E_OWNER_PASSWORD default Password12345!
 */
class E2EFixtureSeeder extends Seeder
{
    public function run(): void
    {
        $email = strtolower(trim((string) env('E2E_OWNER_EMAIL', 'owner@e2e-local.test')));
        $plainPassword = (string) env('E2E_OWNER_PASSWORD', 'Password12345!');
        $now = Carbon::now();

        $tenant = Tenant::withoutGlobalScopes()->firstOrCreate(
            ['slug' => 'e2e-local'],
            [
                'name' => 'E2E Test Restaurant',
                'subdomain' => 'main',
                'email' => $email,
                'phone' => '+1 202-555-0100',
                'country' => 'PH',
                'timezone' => 'Asia/Manila',
                'currency' => 'PHP',
                'is_active' => true,
                'onboarding_completed_at' => $now,
            ]
        );

        $roleService = new RolePermissionService();

        $roleCount = Role::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count();
        if ($roleCount === 0) {
            foreach (['owner' => 'Owner', 'manager' => 'Manager', 'staff' => 'Staff'] as $name => $display) {
                DB::table('roles')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'name' => $name,
                    'display_name' => $display,
                    'is_system' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $roleService->seedForTenant((string) $tenant->id);
        }

        if (! DB::table('onboarding_checklist')->where('tenant_id', $tenant->id)->exists()) {
            DB::table('onboarding_checklist')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'menu_added' => 1,
                'table_added' => 1,
                'staff_invited' => 1,
                'payment_configured' => 1,
                'test_order_placed' => 1,
                'completed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $hours = [
            'monday' => ['open' => '09:00', 'close' => '22:00'],
            'tuesday' => ['open' => '09:00', 'close' => '22:00'],
            'wednesday' => ['open' => '09:00', 'close' => '22:00'],
            'thursday' => ['open' => '09:00', 'close' => '22:00'],
            'friday' => ['open' => '09:00', 'close' => '23:00'],
            'saturday' => ['open' => '09:00', 'close' => '23:00'],
            'sunday' => ['open' => '09:00', 'close' => '22:00'],
        ];

        $branch = Branch::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'name' => 'E2E Branch',
            ],
            [
                'address' => '100 Fictional Plaza',
                'city' => 'Manila',
                'country' => 'PH',
                'timezone' => 'Asia/Manila',
                'currency' => 'PHP',
                'phone' => '+1 202-555-0100',
                'email' => 'branch@e2e-local.test',
                'is_active' => true,
                'operating_hours' => $hours,
            ]
        );

        $cashExists = DB::table('branch_payment_methods')
            ->where('branch_id', $branch->id)
            ->where('method', 'cash')
            ->exists();
        if (! $cashExists) {
            DB::table('branch_payment_methods')->insert([
                [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'branch_id' => $branch->id,
                    'method' => 'cash',
                    'is_active' => 1,
                    'is_default' => 1,
                    'config' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        $ownerRole = Role::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'owner')
            ->firstOrFail();

        User::withoutGlobalScopes()->updateOrCreate(
            ['email' => $email],
            [
                'tenant_id' => $tenant->id,
                'branch_id' => null,
                'role_id' => $ownerRole->id,
                'name' => 'E2E Owner',
                'password' => $plainPassword,
                'email_verified_at' => $now,
                'must_change_password' => false,
                'is_active' => true,
            ]
        );

        $this->command?->info('E2E fixture ready: '.$email.' / (see E2E_OWNER_PASSWORD)');
    }
}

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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Seeds two demo restaurant tenants with 30 days of realistic transactional data.
 *
 * Provision demo accounts only in a development database.
 */
class DemoDataSeeder extends Seeder
{
    private RolePermissionService $roleService;

    private Carbon $now;

    private string $passwordHash;

    public function __construct()
    {
        $this->roleService = new RolePermissionService;
        $this->now = Carbon::now();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ENTRY POINT
    // ─────────────────────────────────────────────────────────────────────────

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Demo data can only be seeded in a local or testing environment.');
        }

        $password = (string) env('DEMO_SEED_PASSWORD');

        if ($password === '') {
            throw new \RuntimeException('Set DEMO_SEED_PASSWORD before seeding demo accounts.');
        }

        $this->passwordHash = Hash::make($password);

        $this->command->info('Seeding demo restaurant data.');

        Schema::withoutForeignKeyConstraints(function (): void {
            $this->purgeExistingDemoData();

            $burgerPalace = $this->makeTenant('Burger Palace', 'burger-palace', 'burgerpalace');
            $sushiWorld = $this->makeTenant('Sushi World', 'sushi-world', 'sushiworld');

            $this->seedTenant($burgerPalace, 'burger');
            $this->seedTenant($sushiWorld, 'sushi');
        });

        $this->command->info('Demo restaurant data seeded.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // CLEANUP (idempotent)
    // ─────────────────────────────────────────────────────────────────────────

    private function purgeExistingDemoData(): void
    {
        $slugs = ['burger-palace', 'sushi-world'];
        $tenantIds = Tenant::withoutGlobalScopes()
            ->whereIn('slug', $slugs)
            ->pluck('id')
            ->toArray();

        if (empty($tenantIds)) {
            return;
        }

        $this->command->info('  Purging existing demo data...');
        $ids = implode("','", $tenantIds);

        $tables = [
            'stock_alerts', 'stock_movements', 'inventory_items',
            'order_item_modifiers', 'order_item_variants', 'order_items',
            'order_status_history', 'order_taxes', 'payments', 'orders',
            'daily_summary_items', 'daily_summaries',
            'table_sessions', 'qr_codes', 'tables',
            'menu_item_modifier_groups', 'modifiers', 'modifier_groups',
            'menu_item_variants', 'menu_items', 'menu_categories',
            'menu_versions', 'tax_rates', 'branch_payment_methods',
            'branch_settings', 'role_permissions', 'user_permissions',
            'onboarding_checklist', 'tenant_settings',
        ];

        foreach ($tables as $table) {
            try {
                DB::statement("DELETE FROM `{$table}` WHERE tenant_id IN ('{$ids}')");
            } catch (\Exception) {
            }
        }

        // Users & user_security_state (users.id is bigint, security_state.user_id is bigint)
        $userIds = DB::table('users')->whereIn('tenant_id', $tenantIds)->pluck('id')->toArray();
        if (! empty($userIds)) {
            $uids = implode(',', $userIds);
            DB::statement("DELETE FROM `user_security_state` WHERE user_id IN ({$uids})");
        }
        DB::table('users')->whereIn('tenant_id', $tenantIds)->delete();
        DB::table('roles')->whereIn('tenant_id', $tenantIds)->delete();
        DB::table('branches')->whereIn('tenant_id', $tenantIds)->delete();
        DB::table('subscriptions')->whereIn('tenant_id', $tenantIds)->delete();
        DB::table('tenants')->whereIn('id', $tenantIds)->delete();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // TENANT + ONBOARDING
    // ─────────────────────────────────────────────────────────────────────────

    private function makeTenant(string $name, string $slug, string $subdomain): Tenant
    {
        $tenant = Tenant::create([
            'name' => $name,
            'slug' => $slug,
            'subdomain' => $subdomain,
            'email' => "hello@{$slug}.example.com",
            'phone' => '+12025550100',
            'country' => 'MY',
            'timezone' => 'Asia/Kuala_Lumpur',
            'currency' => 'MYR',
            'is_active' => true,
            'onboarding_completed_at' => $this->now->copy()->subDays(25),
        ]);

        DB::table('onboarding_checklist')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'menu_added' => 1,
            'table_added' => 1,
            'staff_invited' => 1,
            'payment_configured' => 1,
            'test_order_placed' => 1,
            'completed_at' => $this->now->copy()->subDays(25),
            'created_at' => $this->now->copy()->subDays(29),
            'updated_at' => $this->now->copy()->subDays(25),
        ]);

        return $tenant;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // FULL TENANT SEED
    // ─────────────────────────────────────────────────────────────────────────

    private function seedTenant(Tenant $tenant, string $type): void
    {
        $this->command->info("  Seeding tenant: {$tenant->name}");

        // 1. Roles & permissions
        $this->seedRoles($tenant->id);

        // 2. Branches
        [$branchA, $branchB] = $this->makeBranches($tenant, $type);

        // 3. Users (owner + managers + staff)
        $owner = $this->makeOwner($tenant);
        $mgrA = $this->makeManager($tenant, $branchA, 'Demo Manager A');
        $mgrB = $this->makeManager($tenant, $branchB, 'Demo Manager B');
        $staffA = $this->makeStaffPair($tenant, $branchA, ['Demo Crew 1', 'crew1'], ['Demo Crew 2', 'crew2']);
        $staffB = $this->makeStaffPair($tenant, $branchB, ['Demo Crew 3', 'crew3'], ['Demo Crew 4', 'crew4']);

        // 4. Menu
        [$menuItemsA, $taxRateA] = $this->makeMenu($tenant, $branchA, $owner, $type);
        [$menuItemsB, $taxRateB] = $this->makeMenu($tenant, $branchB, $owner, $type);

        // 5. Tables & QR codes
        $tablesA = $this->makeTables($tenant, $branchA, $owner, 12);
        $tablesB = $this->makeTables($tenant, $branchB, $owner, 8);

        // 6. Orders — 30 days of history
        $this->command->info("    Generating orders for {$branchA->name}...");
        $this->generateOrders($tenant, $branchA, $tablesA, $menuItemsA, $staffA, 18, 28);

        $this->command->info("    Generating orders for {$branchB->name}...");
        $this->generateOrders($tenant, $branchB, $tablesB, $menuItemsB, $staffB, 10, 18);

        // 7. Inventory
        $this->makeInventory($tenant, $branchA, $menuItemsA);
        $this->makeInventory($tenant, $branchB, $menuItemsB);

        // 8. Daily summaries (computed from inserted orders)
        $this->buildDailySummaries($tenant->id, $branchA->id);
        $this->buildDailySummaries($tenant->id, $branchB->id);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ROLES
    // ─────────────────────────────────────────────────────────────────────────

    private function seedRoles(string $tenantId): void
    {
        $now = $this->now;
        $roleMap = [
            'owner' => 'Owner',
            'manager' => 'Manager',
            'staff' => 'Staff',
        ];

        foreach ($roleMap as $name => $displayName) {
            DB::table('roles')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'name' => $name,
                'display_name' => $displayName,
                'is_system' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->roleService->seedForTenant($tenantId);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // BRANCHES
    // ─────────────────────────────────────────────────────────────────────────

    private function makeBranches(Tenant $tenant, string $type): array
    {
        $configs = $type === 'burger'
            ? [
                ['Downtown',     'Demo Branch 1',          'Kuala Lumpur'],
                ['Mont Kiara',   'Demo Branch 2',             'Kuala Lumpur'],
            ]
            : [
                ['City Center',  'Demo Branch 3', 'Kuala Lumpur'],
                ['Bangsar',      'Demo Branch 4',             'Kuala Lumpur'],
            ];

        $hours = [
            'monday' => ['open' => '10:00', 'close' => '22:00'],
            'tuesday' => ['open' => '10:00', 'close' => '22:00'],
            'wednesday' => ['open' => '10:00', 'close' => '22:00'],
            'thursday' => ['open' => '10:00', 'close' => '22:00'],
            'friday' => ['open' => '10:00', 'close' => '23:00'],
            'saturday' => ['open' => '09:00', 'close' => '23:00'],
            'sunday' => ['open' => '09:00', 'close' => '22:00'],
        ];

        $branches = [];
        foreach ($configs as $cfg) {
            $branch = Branch::create([
                'tenant_id' => $tenant->id,
                'name' => "{$tenant->name} — {$cfg[0]}",
                'address' => $cfg[1],
                'city' => $cfg[2],
                'country' => 'MY',
                'timezone' => 'Asia/Kuala_Lumpur',
                'currency' => 'MYR',
                'phone' => '+12025550100',
                'email' => strtolower(str_replace(' ', '', $cfg[0])).'@'.$tenant->slug.'.example.com',
                'is_active' => true,
                'operating_hours' => $hours,
            ]);

            DB::table('branch_payment_methods')->insert([
                ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'method' => 'cash',         'is_active' => 1, 'is_default' => 1, 'config' => null, 'created_at' => $this->now, 'updated_at' => $this->now],
                ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'method' => 'bank_transfer', 'is_active' => 1, 'is_default' => 0, 'config' => null, 'created_at' => $this->now, 'updated_at' => $this->now],
            ]);

            $branches[] = $branch;
        }

        return $branches;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // USERS  (users.id is bigint auto_increment — NOT uuid)
    // ─────────────────────────────────────────────────────────────────────────

    private function makeOwner(Tenant $tenant): User
    {
        $slug = $tenant->slug;
        $role = Role::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'owner')
            ->first();

        $user = User::create([
            'tenant_id' => $tenant->id,
            'branch_id' => null,
            'role_id' => $role->id,
            'name' => 'Restaurant Owner',
            'email' => "owner@{$slug}.example.com",
            'password' => $this->passwordHash,
            'email_verified_at' => $this->now->copy()->subDays(30),
            'must_change_password' => false,
            'is_active' => true,
            'last_login_at' => $this->now->copy()->subMinutes(rand(5, 120)),
        ]);

        $this->makeSecurityState((int) $user->id);

        return $user;
    }

    private function makeManager(Tenant $tenant, Branch $branch, string $name): User
    {
        $role = Role::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'manager')
            ->first();
        $email = strtolower(str_replace(' ', '.', $name)).'@'.$tenant->slug.'.example.com';

        $user = User::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'name' => $name,
            'email' => $email,
            'password' => $this->passwordHash,
            'email_verified_at' => $this->now->copy()->subDays(28),
            'must_change_password' => false,
            'is_active' => true,
            'last_login_at' => $this->now->copy()->subHours(rand(1, 8)),
        ]);

        $this->makeSecurityState((int) $user->id);

        return $user;
    }

    private function makeStaffPair(Tenant $tenant, Branch $branch, array $staffA, array $staffB): array
    {
        $role = Role::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'staff')
            ->first();

        $staff = [];
        foreach ([$staffA, $staffB] as [$name, $emailPrefix]) {
            $user = User::create([
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'role_id' => $role->id,
                'name' => $name,
                'email' => "{$emailPrefix}@{$tenant->slug}.com",
                'password' => $this->passwordHash,
                'email_verified_at' => $this->now->copy()->subDays(25),
                'must_change_password' => false,
                'is_active' => true,
                'last_login_at' => $this->now->copy()->subHours(rand(0, 4)),
            ]);
            $this->makeSecurityState((int) $user->id);
            $staff[] = $user;
        }

        return $staff;
    }

    private function makeSecurityState(int $userId): void
    {
        DB::table('user_security_state')->insert([
            'user_id' => $userId,
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'last_failed_at' => null,
            'active_token_id' => null,
            'session_timeout_enabled' => 0,
            'session_timeout_minutes' => 30,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // MENU
    // ─────────────────────────────────────────────────────────────────────────

    private function makeMenu(Tenant $tenant, Branch $branch, User $owner, string $type): array
    {
        $menuDef = $type === 'burger' ? $this->burgerMenu() : $this->sushiMenu();

        // Tax rate
        $taxRateId = (string) Str::uuid();
        DB::table('tax_rates')->insert([
            'id' => $taxRateId,
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'name' => 'SST 6%',
            'rate' => 0.0600,
            'type' => 'exclusive',
            'is_active' => 1,
            'sort_order' => 1,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);

        // Menu version — created_by is bigint (user id)
        DB::table('menu_versions')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'hash' => Str::random(64),
            'published_at' => $this->now->copy()->subDays(25),
            'created_by' => (int) $owner->id,
            'created_at' => $this->now->copy()->subDays(25),
        ]);

        $menuItems = [];
        $sortOrder = 1;

        foreach ($menuDef as $categoryData) {
            $categoryId = (string) Str::uuid();
            DB::table('menu_categories')->insert([
                'id' => $categoryId,
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'name' => $categoryData['name'],
                'description' => $categoryData['description'] ?? null,
                'sort_order' => $sortOrder++,
                'is_active' => 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);

            foreach ($categoryData['items'] as $idx => $itemData) {
                $itemId = (string) Str::uuid();
                DB::table('menu_items')->insert([
                    'id' => $itemId,
                    'tenant_id' => $tenant->id,
                    'branch_id' => $branch->id,
                    'category_id' => $categoryId,
                    'name' => $itemData['name'],
                    'description' => $itemData['description'] ?? null,
                    'base_price' => $itemData['price'],
                    'sku' => strtoupper(Str::slug($itemData['name'], '_')).'_'.rand(1000, 9999),
                    'is_active' => 1,
                    'is_out_of_stock' => 0,
                    'sort_order' => $idx + 1,
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ]);

                if (! empty($itemData['variants'])) {
                    $basePrice = (float) $itemData['price'];
                    foreach ($itemData['variants'] as $vi => $variant) {
                        $abs = (float) $variant['price'];
                        $adj = round($abs - $basePrice, 2);
                        DB::table('menu_item_variants')->insert([
                            'id' => (string) Str::uuid(),
                            'tenant_id' => $tenant->id,
                            'branch_id' => $branch->id,
                            'menu_item_id' => $itemId,
                            'name' => $variant['name'],
                            'price' => number_format($abs, 2, '.', ''),
                            'price_adjustment' => number_format($adj, 2, '.', ''),
                            'is_active' => 1,
                            'sort_order' => $vi + 1,
                            'created_at' => $this->now,
                            'updated_at' => $this->now,
                        ]);
                    }
                }

                $menuItems[] = [
                    'id' => $itemId,
                    'name' => $itemData['name'],
                    'price' => $itemData['price'],
                ];
            }
        }

        // Modifier group
        $modGroupId = (string) Str::uuid();
        DB::table('modifier_groups')->insert([
            'id' => $modGroupId,
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'name' => $type === 'burger' ? 'Extras' : 'Add-ons',
            'is_required' => 0,
            'min_selections' => 0,
            'max_selections' => 3,
            'sort_order' => 1,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);

        $modifiers = $type === 'burger'
            ? [['Add Cheese', 1.50], ['Add Bacon', 2.00], ['Add Egg', 1.00], ['Extra Sauce', 0.50]]
            : [['Extra Wasabi', 0.50], ['Extra Soy Sauce', 0.50], ['Add Avocado', 2.00], ['Extra Ginger', 0.50]];

        foreach ($modifiers as $mi => $mod) {
            DB::table('modifiers')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'modifier_group_id' => $modGroupId,
                'name' => $mod[0],
                'price_adjustment' => $mod[1],
                'is_active' => 1,
                'sort_order' => $mi + 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);
        }

        foreach (array_slice($menuItems, 0, min(5, count($menuItems))) as $item) {
            DB::table('menu_item_modifier_groups')->insert([
                'id' => (string) Str::uuid(),
                'menu_item_id' => $item['id'],
                'modifier_group_id' => $modGroupId,
                'sort_order' => 1,
                'created_at' => $this->now,
            ]);
        }

        return [$menuItems, $taxRateId];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // TABLES & QR CODES  (generated_by is bigint user id)
    // ─────────────────────────────────────────────────────────────────────────

    private function makeTables(Tenant $tenant, Branch $branch, User $owner, int $count): array
    {
        $tableIds = [];

        for ($i = 1; $i <= $count; $i++) {
            $tableId = (string) Str::uuid();
            DB::table('tables')->insert([
                'id' => $tableId,
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'name' => "Table {$i}",
                'capacity' => ($i % 3 === 0) ? 6 : (($i % 2 === 0) ? 4 : 2),
                'is_active' => 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);

            DB::table('qr_codes')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'table_id' => $tableId,
                'token' => Str::random(64),
                'is_active' => 1,
                'generated_by' => (int) $owner->id,
                'expires_at' => $this->now->copy()->addYear(),
                'invalidated_at' => null,
                'created_at' => $this->now->copy()->subDays(25),
            ]);

            $tableIds[] = $tableId;
        }

        return $tableIds;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ORDER GENERATION  (30 days of history)
    // ─────────────────────────────────────────────────────────────────────────

    private function generateOrders(
        Tenant $tenant,
        Branch $branch,
        array $tableIds,
        array $menuItems,
        array $staff,
        int $minPerDay,
        int $maxPerDay
    ): void {
        // staff[].id is bigint
        $staffIds = array_map(fn (User $u) => (int) $u->id, $staff);
        $orderRows = [];
        $itemRows = [];
        $payRows = [];
        $histRows = [];
        $orderCounter = 1;

        for ($daysAgo = 30; $daysAgo >= 0; $daysAgo--) {
            $date = $this->now->copy()->subDays($daysAgo)->startOfDay();
            $dailyCount = ($daysAgo === 0) ? rand(4, 10) : rand($minPerDay, $maxPerDay);

            for ($o = 0; $o < $dailyCount; $o++) {
                $orderId = (string) Str::uuid();
                $orderNumber = str_pad((string) $orderCounter++, 5, '0', STR_PAD_LEFT);

                // Random time within 10:00–22:00
                $minutesOffset = rand(600, 1320);
                $orderTime = $date->copy()->addMinutes($minutesOffset);

                $isDineIn = rand(0, 100) < 65;
                $isQr = $isDineIn && rand(0, 100) < 40;
                $tableId = $isDineIn ? $tableIds[array_rand($tableIds)] : null;
                $staffId = $staffIds[array_rand($staffIds)];
                $source = $isQr ? 'qr_customer' : 'pos';
                $status = $this->pickOrderStatus($daysAgo);

                // Pick 2–4 menu items
                $shuffled = $menuItems;
                shuffle($shuffled);
                $pickedItems = [];

                foreach (array_slice($shuffled, 0, rand(2, 4)) as $mi) {
                    $qty = rand(1, 3);
                    $unitPrice = (float) $mi['price'];
                    $pickedItems[] = [
                        'id' => (string) Str::uuid(),
                        'menu_item_id' => $mi['id'],
                        'name' => $mi['name'],
                        'unit_price' => $unitPrice,
                        'quantity' => $qty,
                        'line_total' => round($unitPrice * $qty, 2),
                    ];
                }

                $subtotal = round(array_sum(array_column($pickedItems, 'line_total')), 2);
                $taxAmount = round($subtotal * 0.06, 2);
                $totalAmount = round($subtotal + $taxAmount, 2);

                $kitchenAt = in_array($status, ['preparing', 'ready', 'served'])
                    ? $orderTime->copy()->addMinutes(rand(1, 3))
                    : null;

                $orderRows[] = [
                    'id' => $orderId,
                    'tenant_id' => $tenant->id,
                    'branch_id' => $branch->id,
                    'table_id' => $tableId,
                    'session_id' => null,
                    'created_by' => $isQr ? null : $staffId,
                    'order_number' => $orderNumber,
                    'type' => $isDineIn ? 'dine_in' : 'takeout',
                    'status' => $status,
                    'source' => $source,
                    'subtotal' => $subtotal,
                    'tax_amount' => $taxAmount,
                    'discount_amount' => 0.00,
                    'total_amount' => $totalAmount,
                    'note' => null,
                    'idempotency_key' => 'demo_'.$orderId,
                    'recalculated_at' => $orderTime,
                    'kitchen_accepted_at' => $kitchenAt,
                    'created_at' => $orderTime,
                    'updated_at' => $orderTime->copy()->addMinutes(rand(5, 45)),
                ];

                foreach ($pickedItems as $oi) {
                    $itemRows[] = [
                        'id' => $oi['id'],
                        'tenant_id' => $tenant->id,
                        'branch_id' => $branch->id,
                        'order_id' => $orderId,
                        'menu_item_id' => $oi['menu_item_id'],
                        'name' => $oi['name'],
                        'unit_price' => $oi['unit_price'],
                        'quantity' => $oi['quantity'],
                        'line_total' => $oi['line_total'],
                        'note' => null,
                        'status' => $this->itemStatus($status),
                        'created_at' => $orderTime,
                        'updated_at' => $orderTime,
                    ];
                }

                // Payment for completed orders
                if (in_array($status, ['served', 'ready'])) {
                    $paidAt = $orderTime->copy()->addMinutes(rand(15, 60));
                    $payRows[] = [
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $tenant->id,
                        'branch_id' => $branch->id,
                        'order_id' => $orderId,
                        'customer_profile_id' => null,
                        'method' => rand(0, 100) < 70 ? 'cash' : 'bank_transfer',
                        'status' => 'paid',
                        'amount' => $totalAmount,
                        'currency' => 'MYR',
                        'stripe_payment_intent_id' => null,
                        'stripe_charge_id' => null,
                        'idempotency_key' => 'pay_demo_'.$orderId,
                        'receipt_sent' => 0,
                        'receipt_email' => null,
                        'paid_at' => $paidAt,
                        'created_at' => $orderTime,
                        'updated_at' => $paidAt,
                    ];
                }

                // Status history — changed_by is bigint user id
                $histRows[] = [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'order_id' => $orderId,
                    'from_status' => null,
                    'to_status' => 'received',
                    'changed_by' => $isQr ? null : $staffId,
                    'reason' => null,
                    'created_at' => $orderTime,
                ];
            }
        }

        $this->command->info('      Inserting '.count($orderRows).' orders...');

        foreach (array_chunk($orderRows, 200) as $chunk) {
            DB::table('orders')->insert($chunk);
        }
        foreach (array_chunk($itemRows, 500) as $chunk) {
            DB::table('order_items')->insert($chunk);
        }
        foreach (array_chunk($payRows, 200) as $chunk) {
            DB::table('payments')->insert($chunk);
        }
        foreach (array_chunk($histRows, 500) as $chunk) {
            DB::table('order_status_history')->insert($chunk);
        }
    }

    private function pickOrderStatus(int $daysAgo): string
    {
        if ($daysAgo === 0) {
            $r = rand(0, 100);
            if ($r < 15) {
                return 'received';
            }
            if ($r < 35) {
                return 'preparing';
            }
            if ($r < 50) {
                return 'ready';
            }

            return 'served';
        }

        $r = rand(0, 100);
        if ($r < 88) {
            return 'served';
        }
        if ($r < 94) {
            return 'canceled';
        }

        return 'voided';
    }

    private function itemStatus(string $orderStatus): string
    {
        return match ($orderStatus) {
            'received' => 'pending',
            'preparing' => 'preparing',
            'ready' => 'ready',
            'served' => 'served',
            default => 'voided',
        };
    }

    // ─────────────────────────────────────────────────────────────────────────
    // INVENTORY
    // ─────────────────────────────────────────────────────────────────────────

    private function makeInventory(Tenant $tenant, Branch $branch, array $menuItems): void
    {
        $invRows = [];
        $movRows = [];

        foreach ($menuItems as $item) {
            $invId = (string) Str::uuid();
            $quantity = rand(20, 200);
            $low = rand(5, 15);

            $invRows[] = [
                'id' => $invId,
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'menu_item_id' => $item['id'],
                'catalog_item_id' => null,
                'quantity' => $quantity,
                'unit' => 'pcs',
                'low_stock_threshold' => $low,
                'reorder_point' => $low + 5,
                'last_restocked_at' => $this->now->copy()->subDays(rand(1, 7)),
                'yield_percentage' => 100.00,
                'portion_size' => 1.000,
                'portion_unit' => 'pcs',
                'sort_order' => 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ];

            $movRows[] = [
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'inventory_item_id' => $invId,
                'type' => 'restock',
                'quantity_change' => $quantity,
                'quantity_after' => $quantity,
                'actor_type' => 'system',
                'actor_id' => null,
                'reference_type' => null,
                'reference_id' => null,
                'note' => 'Initial stock (demo)',
                'created_at' => $this->now->copy()->subDays(25),
            ];
        }

        foreach (array_chunk($invRows, 200) as $chunk) {
            DB::table('inventory_items')->insert($chunk);
        }
        foreach (array_chunk($movRows, 200) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DAILY SUMMARIES  (computed from inserted orders)
    // ─────────────────────────────────────────────────────────────────────────

    private function buildDailySummaries(string $tenantId, string $branchId): void
    {
        $this->command->info('      Building daily summaries...');

        $summaryRows = [];
        $summaryItemRows = [];

        for ($daysAgo = 30; $daysAgo >= 1; $daysAgo--) {
            $date = $this->now->copy()->subDays($daysAgo)->toDateString();

            $orders = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereDate('created_at', $date)
                ->whereIn('status', ['served', 'ready'])
                ->select('id', 'total_amount', 'tax_amount')
                ->get();

            if ($orders->isEmpty()) {
                continue;
            }

            $summaryId = (string) Str::uuid();
            $voids = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereDate('created_at', $date)
                ->whereIn('status', ['voided'])
                ->count();

            $computedAt = $this->now->copy()->subDays($daysAgo - 1)->setTime(0, 5, 0);

            $summaryRows[] = [
                'id' => $summaryId,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'summary_date' => $date,
                'total_orders' => $orders->count(),
                'total_revenue' => round($orders->sum('total_amount'), 2),
                'total_tax' => round($orders->sum('tax_amount'), 2),
                'total_refunds' => 0.00,
                'total_voids' => $voids,
                'total_transactions' => $orders->count(),
                'created_at' => $computedAt,
                'updated_at' => $computedAt,
            ];

            $orderIds = $orders->pluck('id')->toArray();
            $topItems = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->select('menu_item_id', 'name', DB::raw('SUM(quantity) as qty_sold'), DB::raw('SUM(line_total) as revenue'))
                ->groupBy('menu_item_id', 'name')
                ->orderByDesc('qty_sold')
                ->limit(5)
                ->get();

            foreach ($topItems as $ti) {
                $summaryItemRows[] = [
                    'id' => (string) Str::uuid(),
                    'summary_id' => $summaryId,
                    'menu_item_id' => $ti->menu_item_id,
                    'item_name' => $ti->name,
                    'quantity_sold' => (int) $ti->qty_sold,
                    'revenue' => round((float) $ti->revenue, 2),
                    'created_at' => $computedAt,
                ];
            }
        }

        foreach (array_chunk($summaryRows, 50) as $chunk) {
            DB::table('daily_summaries')->insert($chunk);
        }
        foreach (array_chunk($summaryItemRows, 200) as $chunk) {
            DB::table('daily_summary_items')->insert($chunk);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // MENU DEFINITIONS
    // ─────────────────────────────────────────────────────────────────────────

    private function burgerMenu(): array
    {
        return [
            [
                'name' => 'Burgers',
                'description' => 'Handcrafted burgers made with 100% premium beef',
                'items' => [
                    ['name' => 'Classic Smash Burger',   'price' => 18.90, 'description' => 'Double smash patty, American cheese, pickles, special sauce'],
                    ['name' => 'BBQ Bacon Burger',        'price' => 22.90, 'description' => 'Beef patty, crispy bacon, caramelised onions, BBQ sauce'],
                    ['name' => 'Mushroom Swiss Burger',   'price' => 21.90, 'description' => 'Beef patty, sautéed mushrooms, Swiss cheese, garlic aioli'],
                    ['name' => 'Spicy Jalapeño Burger',   'price' => 20.90, 'description' => 'Beef patty, jalapeños, pepper jack cheese, chipotle mayo'],
                    ['name' => 'Veggie Beyond Burger',    'price' => 19.90, 'description' => 'Beyond Meat patty, avocado, tomato, lettuce, vegan mayo'],
                    ['name' => 'Double Smash Deluxe',     'price' => 26.90, 'description' => 'Two smash patties, double cheese, lettuce, tomato, special sauce'],
                ],
            ],
            [
                'name' => 'Chicken',
                'description' => 'Crispy or grilled chicken options',
                'items' => [
                    ['name' => 'Crispy Chicken Sandwich', 'price' => 17.90, 'description' => 'Crispy fried chicken thigh, coleslaw, sriracha mayo'],
                    ['name' => 'Grilled Chicken Burger',  'price' => 16.90, 'description' => 'Grilled chicken breast, honey mustard, lettuce, tomato'],
                    ['name' => 'Buffalo Wings (6 pcs)',   'price' => 19.90, 'description' => 'Crispy wings tossed in buffalo sauce, ranch dip'],
                    ['name' => 'Chicken Tenders (5 pcs)', 'price' => 16.90, 'description' => 'Crispy chicken tenders with choice of dipping sauce'],
                    ['name' => 'Honey Garlic Wings',      'price' => 19.90, 'description' => '6 pcs wings in honey garlic glaze, sesame seeds'],
                ],
            ],
            [
                'name' => 'Sides',
                'description' => 'The perfect accompaniments',
                'items' => [
                    ['name' => 'Shoestring Fries',        'price' => 7.90,  'description' => 'Thin cut crispy fries, sea salt'],
                    ['name' => 'Loaded Cheese Fries',     'price' => 12.90, 'description' => 'Fries topped with cheddar cheese sauce, jalapeños'],
                    ['name' => 'Onion Rings (8 pcs)',     'price' => 9.90,  'description' => 'Beer-battered golden onion rings, chipotle dip'],
                    ['name' => 'Coleslaw',                'price' => 5.90,  'description' => 'Creamy homemade coleslaw'],
                    ['name' => 'Mac & Cheese',            'price' => 10.90, 'description' => 'Creamy baked macaroni and cheese'],
                    ['name' => 'Sweet Potato Fries',      'price' => 9.90,  'description' => 'Crispy sweet potato fries, sriracha mayo'],
                ],
            ],
            [
                'name' => 'Drinks',
                'description' => 'Cold beverages to quench your thirst',
                'items' => [
                    ['name' => 'Craft Milkshake',         'price' => 14.90, 'description' => 'Vanilla, Chocolate, or Strawberry — thick and creamy'],
                    ['name' => 'Fresh Lemonade',          'price' => 8.90,  'description' => 'Freshly squeezed lemonade, mint'],
                    ['name' => 'Iced Cola Float',         'price' => 7.90,  'description' => 'Pepsi with a scoop of vanilla ice cream'],
                    ['name' => 'Iced Latte',              'price' => 10.90, 'description' => 'Double shot espresso with fresh milk over ice'],
                    ['name' => 'Coconut Water',           'price' => 7.90,  'description' => 'Fresh young coconut water'],
                ],
            ],
            [
                'name' => 'Desserts',
                'description' => 'Sweet finishers',
                'items' => [
                    ['name' => 'Chocolate Lava Cake',     'price' => 13.90, 'description' => 'Warm chocolate cake, molten centre, vanilla ice cream'],
                    ['name' => 'NY Cheesecake',           'price' => 12.90, 'description' => 'Classic New York style cheesecake, berry compote'],
                    ['name' => 'Brownie Sundae',          'price' => 14.90, 'description' => 'Warm fudge brownie, vanilla ice cream, chocolate drizzle'],
                    ['name' => 'Apple Crumble',           'price' => 11.90, 'description' => 'Warm cinnamon apple crumble, custard'],
                ],
            ],
        ];
    }

    private function sushiMenu(): array
    {
        return [
            [
                'name' => 'Sushi Rolls',
                'description' => 'Freshly handcrafted maki and specialty rolls',
                'items' => [
                    ['name' => 'California Roll (8 pcs)',    'price' => 18.90, 'description' => 'Crab meat, cucumber, avocado, tobiko'],
                    ['name' => 'Dragon Roll (8 pcs)',        'price' => 26.90, 'description' => 'Shrimp tempura inside, avocado on top, eel sauce'],
                    ['name' => 'Rainbow Roll (8 pcs)',       'price' => 28.90, 'description' => 'California roll topped with assorted sashimi'],
                    ['name' => 'Spicy Tuna Roll (8 pcs)',    'price' => 22.90, 'description' => 'Fresh tuna, cucumber, spicy mayo, sriracha'],
                    ['name' => 'Salmon Avocado Roll (8 pcs)', 'price' => 24.90, 'description' => 'Fresh salmon, avocado, sesame seeds'],
                    ['name' => 'Volcano Roll (8 pcs)',       'price' => 29.90, 'description' => 'Crab inside, baked spicy scallop and mayo on top'],
                    ['name' => 'Tiger Roll (8 pcs)',         'price' => 27.90, 'description' => 'Prawn tempura, mango, avocado, tiger sauce'],
                ],
            ],
            [
                'name' => 'Sashimi',
                'description' => 'Premium quality sashimi, served fresh',
                'items' => [
                    ['name' => 'Salmon Sashimi (5 pcs)',      'price' => 26.90, 'description' => 'Premium fresh Atlantic salmon'],
                    ['name' => 'Tuna Sashimi (5 pcs)',        'price' => 29.90, 'description' => 'Premium bluefin tuna'],
                    ['name' => 'Yellowtail Sashimi (5 pcs)',  'price' => 28.90, 'description' => 'Fresh yellowtail (hamachi)'],
                    ['name' => 'Mixed Sashimi (10 pcs)',      'price' => 48.90, 'description' => "Chef's selection of seasonal sashimi"],
                    ['name' => 'Scallop Sashimi (5 pcs)',     'price' => 32.90, 'description' => 'Fresh hokkaido scallop'],
                ],
            ],
            [
                'name' => 'Starters',
                'description' => 'Light bites to begin your meal',
                'items' => [
                    ['name' => 'Edamame',                 'price' => 7.90,  'description' => 'Steamed salted edamame pods'],
                    ['name' => 'Gyoza (6 pcs)',           'price' => 13.90, 'description' => 'Pan-fried pork and cabbage dumplings'],
                    ['name' => 'Takoyaki (6 pcs)',        'price' => 14.90, 'description' => 'Octopus balls, bonito flakes, takoyaki sauce, mayo'],
                    ['name' => 'Miso Soup',               'price' => 5.90,  'description' => 'Traditional dashi miso soup, tofu, wakame'],
                    ['name' => 'Ebi Karaage (5 pcs)',     'price' => 16.90, 'description' => 'Crispy fried prawns, Japanese mayo, lemon'],
                    ['name' => 'Agedashi Tofu',           'price' => 12.90, 'description' => 'Soft tofu in light dashi broth, bonito flakes'],
                ],
            ],
            [
                'name' => 'Rice & Noodles',
                'description' => 'Hearty mains',
                'items' => [
                    ['name' => 'Chicken Teriyaki Don',    'price' => 22.90, 'description' => 'Grilled chicken teriyaki on steamed rice'],
                    ['name' => 'Salmon Teriyaki Don',     'price' => 28.90, 'description' => 'Grilled salmon on steamed rice, teriyaki glaze'],
                    ['name' => 'Beef Yakiniku Don',       'price' => 29.90, 'description' => 'Thinly sliced beef over steamed rice'],
                    ['name' => 'Ebi Tempura Udon',        'price' => 24.90, 'description' => 'Prawn tempura udon in dashi broth'],
                    ['name' => 'Chicken Yakisoba',        'price' => 20.90, 'description' => 'Stir-fried yakisoba noodles with chicken'],
                    ['name' => 'Chirashi Bowl',           'price' => 38.90, 'description' => 'Assorted sashimi over seasoned sushi rice'],
                ],
            ],
            [
                'name' => 'Drinks',
                'description' => 'Japanese-inspired beverages',
                'items' => [
                    ['name' => 'Hot Green Tea',           'price' => 5.90,  'description' => 'Premium Gyokuro green tea'],
                    ['name' => 'Iced Matcha Latte',       'price' => 12.90, 'description' => 'Premium matcha with oat milk over ice'],
                    ['name' => 'Yuzu Lemonade',           'price' => 11.90, 'description' => 'Refreshing yuzu citrus with honey'],
                    ['name' => 'Ramune Soda',             'price' => 8.90,  'description' => 'Japanese Ramune soda'],
                    ['name' => 'Mango Smoothie',          'price' => 12.90, 'description' => 'Fresh mango blended with yogurt'],
                ],
            ],
        ];
    }
}

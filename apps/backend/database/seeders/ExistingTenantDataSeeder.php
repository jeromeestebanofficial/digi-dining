<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds realistic demo data into EVERY existing tenant that has branches
 * but no orders yet. Safe to run on your real dev accounts.
 *
 * Skips the 'burger-palace' and 'sushi-world' demo tenants.
 * Idempotent — re-running only seeds tenants still missing data.
 */
class ExistingTenantDataSeeder extends Seeder
{
    private Carbon $now;

    // Tenant slugs to never touch
    private const SKIP_SLUGS = ['burger-palace', 'sushi-world'];

    public function __construct()
    {
        $this->now = Carbon::now();
    }

    public function run(): void
    {
        $this->command->info('🍽  Seeding demo data into existing tenants...');

        $tenants = Tenant::withoutGlobalScopes()
            ->whereNotIn('slug', self::SKIP_SLUGS)
            ->get();

        foreach ($tenants as $tenant) {
            $branches = DB::table('branches')
                ->where('tenant_id', $tenant->id)
                ->whereNull('deleted_at')
                ->get();

            if ($branches->isEmpty()) {
                $this->command->warn("  {$tenant->name}: no branches — skipping");
                continue;
            }

            $existingOrders = DB::table('orders')
                ->where('tenant_id', $tenant->id)
                ->count();

            if ($existingOrders > 50) {
                $this->command->line("  {$tenant->name}: already has {$existingOrders} orders — skipping");
                continue;
            }

            $this->command->info("  Seeding: {$tenant->name} ({$branches->count()} branch(es))");

            // Get a user from this tenant to act as creator
            $owner = DB::table('users')
                ->where('tenant_id', $tenant->id)
                ->whereNull('deleted_at')
                ->first();

            if (!$owner) {
                $this->command->warn("    No users found — skipping");
                continue;
            }

            foreach ($branches as $branch) {
                $this->seedBranch($tenant, $branch, $owner);
            }
        }

        $this->command->info('✅ Existing tenant seeding complete!');
    }

    private function seedBranch(object $tenant, object $branch, object $owner): void
    {
        $this->command->line("    Branch: {$branch->name}");

        // 1. Ensure menu exists
        $menuItems = $this->ensureMenu($tenant, $branch, $owner);
        if (empty($menuItems)) {
            $this->command->warn("      No menu items — skipping orders");
            return;
        }

        // 2. Ensure tax rate exists
        $taxRateId = $this->ensureTaxRate($tenant, $branch);

        // 3. Ensure tables exist
        $tableIds = $this->ensureTables($tenant, $branch, $owner);

        // 4. Get staff user IDs
        $staffIds = DB::table('users')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->toArray();

        // 5. Seed 30 days of orders
        $this->command->line("      Generating 30 days of orders...");
        $this->generateOrders($tenant, $branch, $tableIds, $menuItems, $staffIds, 12, 22);

        // 6. Ensure inventory
        $this->ensureInventory($tenant, $branch, $menuItems);

        // 7. Daily summaries
        $this->buildDailySummaries($tenant->id, $branch->id);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // MENU
    // ─────────────────────────────────────────────────────────────────────────

    private function ensureMenu(object $tenant, object $branch, object $owner): array
    {
        // Return existing menu items if already present
        $existing = DB::table('menu_items')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->select('id', 'name', 'base_price as price')
            ->get()
            ->map(fn($r) => (array) $r)
            ->toArray();

        if (!empty($existing)) {
            $this->command->line("      Using " . count($existing) . " existing menu items");
            return $existing;
        }

        $this->command->line("      Creating menu...");

        // Detect restaurant type from name
        $name = strtolower($tenant->name);
        $isAsian = str_contains($name, 'sushi') || str_contains($name, 'ramen') ||
                   str_contains($name, 'noodle') || str_contains($name, 'pho') ||
                   str_contains($name, 'thai') || str_contains($name, 'chinese') ||
                   str_contains($name, 'japanese') || str_contains($name, 'korean');

        $isPizza = str_contains($name, 'pizza') || str_contains($name, 'italia');
        $menuDef = $isAsian ? $this->asianMenu() : ($isPizza ? $this->pizzaMenu() : $this->genericRestaurantMenu());

        $items = [];
        $sortOrder = 1;

        // Menu version
        DB::table('menu_versions')->insertOrIgnore([
            'id'           => (string) Str::uuid(),
            'tenant_id'    => $tenant->id,
            'branch_id'    => $branch->id,
            'hash'         => Str::random(64),
            'published_at' => $this->now->copy()->subDays(25),
            'created_by'   => $owner->id,
            'created_at'   => $this->now->copy()->subDays(25),
        ]);

        // Tax rate
        $this->ensureTaxRate($tenant, $branch);

        foreach ($menuDef as $cat) {
            $categoryId = (string) Str::uuid();
            DB::table('menu_categories')->insert([
                'id'          => $categoryId,
                'tenant_id'   => $tenant->id,
                'branch_id'   => $branch->id,
                'name'        => $cat['name'],
                'description' => $cat['description'] ?? null,
                'sort_order'  => $sortOrder++,
                'is_active'   => 1,
                'created_at'  => $this->now,
                'updated_at'  => $this->now,
            ]);

            foreach ($cat['items'] as $idx => $item) {
                $itemId = (string) Str::uuid();
                DB::table('menu_items')->insert([
                    'id'              => $itemId,
                    'tenant_id'       => $tenant->id,
                    'branch_id'       => $branch->id,
                    'category_id'     => $categoryId,
                    'name'            => $item['name'],
                    'description'     => $item['description'] ?? null,
                    'base_price'      => $item['price'],
                    'sku'             => strtoupper(Str::slug($item['name'], '_')) . '_' . rand(100, 999),
                    'is_active'       => 1,
                    'is_out_of_stock' => 0,
                    'sort_order'      => $idx + 1,
                    'created_at'      => $this->now,
                    'updated_at'      => $this->now,
                ]);

                $items[] = ['id' => $itemId, 'name' => $item['name'], 'price' => $item['price']];
            }
        }

        return $items;
    }

    private function ensureTaxRate(object $tenant, object $branch): string
    {
        $existing = DB::table('tax_rates')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('is_active', 1)
            ->value('id');

        if ($existing) return $existing;

        $id = (string) Str::uuid();
        DB::table('tax_rates')->insert([
            'id'         => $id,
            'tenant_id'  => $tenant->id,
            'branch_id'  => $branch->id,
            'name'       => 'SST 6%',
            'rate'       => 0.0600,
            'type'       => 'exclusive',
            'is_active'  => 1,
            'sort_order' => 1,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);
        return $id;
    }

    private function ensureTables(object $tenant, object $branch, object $owner): array
    {
        $existing = DB::table('tables')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->toArray();

        if (!empty($existing)) return $existing;

        $ids = [];
        for ($i = 1; $i <= 10; $i++) {
            $tableId = (string) Str::uuid();
            DB::table('tables')->insert([
                'id'         => $tableId,
                'tenant_id'  => $tenant->id,
                'branch_id'  => $branch->id,
                'name'       => "Table {$i}",
                'capacity'   => ($i % 3 === 0) ? 6 : (($i % 2 === 0) ? 4 : 2),
                'is_active'  => 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);

            DB::table('qr_codes')->insert([
                'id'             => (string) Str::uuid(),
                'tenant_id'      => $tenant->id,
                'branch_id'      => $branch->id,
                'table_id'       => $tableId,
                'token'          => Str::random(64),
                'is_active'      => 1,
                'generated_by'   => $owner->id,
                'expires_at'     => $this->now->copy()->addYear(),
                'invalidated_at' => null,
                'created_at'     => $this->now->copy()->subDays(20),
            ]);

            $ids[] = $tableId;
        }

        return $ids;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ORDERS
    // ─────────────────────────────────────────────────────────────────────────

    private function generateOrders(
        object $tenant,
        object $branch,
        array  $tableIds,
        array  $menuItems,
        array  $staffIds,
        int    $minPerDay,
        int    $maxPerDay
    ): void {
        $orderRows  = [];
        $itemRows   = [];
        $payRows    = [];
        $histRows   = [];
        $counter    = DB::table('orders')->where('branch_id', $branch->id)->count() + 1;

        for ($daysAgo = 30; $daysAgo >= 0; $daysAgo--) {
            $date       = $this->now->copy()->subDays($daysAgo)->startOfDay();
            $dailyCount = ($daysAgo === 0) ? rand(3, 8) : rand($minPerDay, $maxPerDay);

            for ($o = 0; $o < $dailyCount; $o++) {
                $orderId     = (string) Str::uuid();
                $orderNumber = str_pad((string) $counter++, 5, '0', STR_PAD_LEFT);
                $orderTime   = $date->copy()->addMinutes(rand(600, 1320));
                $isDineIn    = rand(0, 100) < 65;
                $isQr        = $isDineIn && rand(0, 100) < 35;
                $tableId     = $isDineIn && !empty($tableIds) ? $tableIds[array_rand($tableIds)] : null;
                $staffId     = !empty($staffIds) ? $staffIds[array_rand($staffIds)] : null;
                $source      = $isQr ? 'qr_customer' : 'pos';
                $status      = $this->pickStatus($daysAgo);

                $shuffled    = $menuItems;
                shuffle($shuffled);
                $picked = [];
                foreach (array_slice($shuffled, 0, rand(2, 4)) as $mi) {
                    $qty  = rand(1, 3);
                    $up   = (float) $mi['price'];
                    $picked[] = ['id' => (string) Str::uuid(), 'menu_item_id' => $mi['id'], 'name' => $mi['name'], 'unit_price' => $up, 'quantity' => $qty, 'line_total' => round($up * $qty, 2)];
                }

                $subtotal    = round(array_sum(array_column($picked, 'line_total')), 2);
                $tax         = round($subtotal * 0.06, 2);
                $total       = round($subtotal + $tax, 2);

                $orderRows[] = [
                    'id' => $orderId, 'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                    'table_id' => $tableId, 'session_id' => null,
                    'created_by' => $isQr ? null : $staffId,
                    'order_number' => $orderNumber, 'type' => $isDineIn ? 'dine_in' : 'takeout',
                    'status' => $status, 'source' => $source,
                    'subtotal' => $subtotal, 'tax_amount' => $tax, 'discount_amount' => 0,
                    'total_amount' => $total, 'note' => null,
                    'idempotency_key' => 'exist_demo_' . $orderId,
                    'recalculated_at' => $orderTime,
                    'kitchen_accepted_at' => in_array($status, ['preparing', 'ready', 'served']) ? $orderTime->copy()->addMinutes(2) : null,
                    'created_at' => $orderTime, 'updated_at' => $orderTime->copy()->addMinutes(rand(5, 40)),
                ];

                foreach ($picked as $oi) {
                    $itemRows[] = [
                        'id' => $oi['id'], 'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                        'order_id' => $orderId, 'menu_item_id' => $oi['menu_item_id'],
                        'name' => $oi['name'], 'unit_price' => $oi['unit_price'],
                        'quantity' => $oi['quantity'], 'line_total' => $oi['line_total'],
                        'note' => null, 'status' => $this->itemStatus($status),
                        'created_at' => $orderTime, 'updated_at' => $orderTime,
                    ];
                }

                if (in_array($status, ['served', 'ready'])) {
                    $paidAt = $orderTime->copy()->addMinutes(rand(15, 60));
                    $payRows[] = [
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                        'order_id' => $orderId, 'customer_profile_id' => null,
                        'method' => rand(0, 100) < 70 ? 'cash' : 'bank_transfer',
                        'status' => 'paid', 'amount' => $total, 'currency' => 'MYR',
                        'stripe_payment_intent_id' => null, 'stripe_charge_id' => null,
                        'idempotency_key' => 'pay_exist_' . $orderId,
                        'receipt_sent' => 0, 'receipt_email' => null,
                        'paid_at' => $paidAt, 'created_at' => $orderTime, 'updated_at' => $paidAt,
                    ];
                }

                $histRows[] = [
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
                    'order_id' => $orderId, 'from_status' => null, 'to_status' => 'received',
                    'changed_by' => $isQr ? null : $staffId, 'reason' => null, 'created_at' => $orderTime,
                ];
            }
        }

        $this->command->line("      Inserting " . count($orderRows) . " orders...");
        foreach (array_chunk($orderRows, 200) as $c) DB::table('orders')->insert($c);
        foreach (array_chunk($itemRows, 500) as $c) DB::table('order_items')->insert($c);
        foreach (array_chunk($payRows, 200) as $c) DB::table('payments')->insert($c);
        foreach (array_chunk($histRows, 500) as $c) DB::table('order_status_history')->insert($c);
    }

    private function pickStatus(int $daysAgo): string
    {
        if ($daysAgo === 0) {
            $r = rand(0, 100);
            if ($r < 15) return 'received';
            if ($r < 35) return 'preparing';
            if ($r < 50) return 'ready';
            return 'served';
        }
        $r = rand(0, 100);
        if ($r < 88) return 'served';
        if ($r < 94) return 'canceled';
        return 'voided';
    }

    private function itemStatus(string $o): string
    {
        return match ($o) { 'received' => 'pending', 'preparing' => 'preparing', 'ready' => 'ready', 'served' => 'served', default => 'voided' };
    }

    // ─────────────────────────────────────────────────────────────────────────
    // INVENTORY
    // ─────────────────────────────────────────────────────────────────────────

    private function ensureInventory(object $tenant, object $branch, array $menuItems): void
    {
        $existing = DB::table('inventory_items')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->count();

        if ($existing > 0) return;

        $invRows = [];
        $movRows = [];

        foreach ($menuItems as $item) {
            $invId = (string) Str::uuid();
            $qty   = rand(20, 200);
            $low   = rand(5, 15);

            $invRows[] = [
                'id' => $invId, 'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                'menu_item_id' => $item['id'], 'catalog_item_id' => null,
                'quantity' => $qty, 'unit' => 'pcs',
                'low_stock_threshold' => $low, 'reorder_point' => $low + 5,
                'last_restocked_at' => $this->now->copy()->subDays(rand(1, 7)),
                'yield_percentage' => 100.00, 'portion_size' => 1.000, 'portion_unit' => 'pcs',
                'sort_order' => 1, 'created_at' => $this->now, 'updated_at' => $this->now,
            ];

            $movRows[] = [
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                'inventory_item_id' => $invId, 'type' => 'restock',
                'quantity_change' => $qty, 'quantity_after' => $qty,
                'actor_type' => 'system', 'actor_id' => null,
                'reference_type' => null, 'reference_id' => null,
                'note' => 'Initial stock (demo)', 'created_at' => $this->now->copy()->subDays(25),
            ];
        }

        foreach (array_chunk($invRows, 200) as $c) DB::table('inventory_items')->insert($c);
        foreach (array_chunk($movRows, 200) as $c) DB::table('stock_movements')->insert($c);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DAILY SUMMARIES
    // ─────────────────────────────────────────────────────────────────────────

    private function buildDailySummaries(string $tenantId, string $branchId): void
    {
        $this->command->line("      Building daily summaries...");

        $summaryRows     = [];
        $summaryItemRows = [];

        for ($daysAgo = 30; $daysAgo >= 1; $daysAgo--) {
            $date = $this->now->copy()->subDays($daysAgo)->toDateString();

            $already = DB::table('daily_summaries')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('summary_date', $date)
                ->exists();

            if ($already) continue;

            $orders = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereDate('created_at', $date)
                ->whereIn('status', ['served', 'ready'])
                ->select('id', 'total_amount', 'tax_amount')
                ->get();

            if ($orders->isEmpty()) continue;

            $summaryId = (string) Str::uuid();
            $voids = DB::table('orders')
                ->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                ->whereDate('created_at', $date)->where('status', 'voided')->count();

            $computedAt = $this->now->copy()->subDays($daysAgo - 1)->setTime(0, 5, 0);

            $summaryRows[] = [
                'id' => $summaryId, 'tenant_id' => $tenantId, 'branch_id' => $branchId,
                'summary_date' => $date,
                'total_orders' => $orders->count(),
                'total_revenue' => round($orders->sum('total_amount'), 2),
                'total_tax' => round($orders->sum('tax_amount'), 2),
                'total_refunds' => 0.00, 'total_voids' => $voids,
                'total_transactions' => $orders->count(),
                'created_at' => $computedAt, 'updated_at' => $computedAt,
            ];

            $orderIds = $orders->pluck('id')->toArray();
            $topItems = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->select('menu_item_id', 'name', DB::raw('SUM(quantity) as qty_sold'), DB::raw('SUM(line_total) as revenue'))
                ->groupBy('menu_item_id', 'name')
                ->orderByDesc('qty_sold')->limit(5)->get();

            foreach ($topItems as $ti) {
                $summaryItemRows[] = [
                    'id' => (string) Str::uuid(), 'summary_id' => $summaryId,
                    'menu_item_id' => $ti->menu_item_id, 'item_name' => $ti->name,
                    'quantity_sold' => (int) $ti->qty_sold, 'revenue' => round((float) $ti->revenue, 2),
                    'created_at' => $computedAt,
                ];
            }
        }

        foreach (array_chunk($summaryRows, 50) as $c) DB::table('daily_summaries')->insert($c);
        foreach (array_chunk($summaryItemRows, 200) as $c) DB::table('daily_summary_items')->insert($c);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // MENU DEFINITIONS
    // ─────────────────────────────────────────────────────────────────────────

    private function genericRestaurantMenu(): array
    {
        return [
            [
                'name' => 'Signatures', 'description' => "Chef's signature creations",
                'items' => [
                    ['name' => 'Grilled Chicken Platter',  'price' => 24.90, 'description' => 'Herb-marinated chicken, garlic rice, grilled veggies'],
                    ['name' => 'Pan-Seared Salmon',        'price' => 32.90, 'description' => 'Atlantic salmon, lemon butter, seasonal greens'],
                    ['name' => 'Beef Rendang',             'price' => 28.90, 'description' => 'Slow-cooked beef in rich coconut rendang, steamed rice'],
                    ['name' => 'Nasi Lemak Special',       'price' => 18.90, 'description' => 'Coconut rice, sambal, anchovies, egg, cucumber'],
                    ['name' => 'Char Kway Teow',           'price' => 16.90, 'description' => 'Wok-fried flat noodles, prawns, egg, bean sprouts'],
                    ['name' => 'Ayam Percik',              'price' => 22.90, 'description' => 'Grilled chicken with spiced coconut sauce, rice'],
                ],
            ],
            [
                'name' => 'Appetisers', 'description' => 'Light starters',
                'items' => [
                    ['name' => 'Chicken Satay (5 pcs)',    'price' => 13.90, 'description' => 'Grilled chicken skewers, peanut sauce, cucumber relish'],
                    ['name' => 'Spring Rolls (4 pcs)',     'price' => 10.90, 'description' => 'Crispy vegetable spring rolls, sweet chilli dip'],
                    ['name' => 'Prawn Crackers',           'price' => 7.90,  'description' => 'Light crispy prawn crackers with sambal dip'],
                    ['name' => 'Tom Yam Soup',             'price' => 12.90, 'description' => 'Spicy and sour soup with prawns and mushrooms'],
                    ['name' => 'Caesar Salad',             'price' => 14.90, 'description' => 'Romaine, parmesan, croutons, house Caesar dressing'],
                ],
            ],
            [
                'name' => 'Rice & Noodles', 'description' => 'Hearty rice and noodle dishes',
                'items' => [
                    ['name' => 'Nasi Goreng Kampung',      'price' => 15.90, 'description' => 'Village-style fried rice with anchovies and egg'],
                    ['name' => 'Mee Goreng Mamak',         'price' => 14.90, 'description' => 'Yellow noodles stir-fried Mamak style'],
                    ['name' => 'Chicken Fried Rice',       'price' => 14.90, 'description' => 'Classic Chinese-style chicken fried rice'],
                    ['name' => 'Laksa Lemak',              'price' => 16.90, 'description' => 'Rich coconut curry laksa with prawns and tofu'],
                    ['name' => 'Bihun Sup',                'price' => 13.90, 'description' => 'Rice vermicelli in clear chicken broth'],
                ],
            ],
            [
                'name' => 'Drinks', 'description' => 'Refreshing beverages',
                'items' => [
                    ['name' => 'Teh Tarik',                'price' => 5.90,  'description' => 'Classic pulled milk tea, frothy and warm'],
                    ['name' => 'Iced Milo',                'price' => 6.90,  'description' => 'Chilled Milo with ice and condensed milk'],
                    ['name' => 'Fresh Lime Juice',         'price' => 7.90,  'description' => 'Freshly squeezed lime with or without soda'],
                    ['name' => 'Cendol',                   'price' => 8.90,  'description' => 'Pandan noodles, palm sugar, coconut milk, shaved ice'],
                    ['name' => 'Bandung',                  'price' => 6.90,  'description' => 'Rose syrup with evaporated milk'],
                    ['name' => 'Mineral Water',            'price' => 2.90,  'description' => '500ml chilled mineral water'],
                ],
            ],
            [
                'name' => 'Desserts', 'description' => 'Sweet endings',
                'items' => [
                    ['name' => 'Pengat Pisang',            'price' => 9.90,  'description' => 'Banana in warm coconut milk with pandan'],
                    ['name' => 'Ais Kacang',               'price' => 10.90, 'description' => 'Shaved ice, sweet corn, red beans, jelly, attap seeds'],
                    ['name' => 'Pisang Goreng (5 pcs)',     'price' => 8.90,  'description' => 'Crispy fried banana fritters, honey dip'],
                    ['name' => 'Kuih Lapis',               'price' => 7.90,  'description' => 'Colourful steamed layered cake'],
                ],
            ],
        ];
    }

    private function asianMenu(): array
    {
        return [
            [
                'name' => 'Noodle Bowls', 'description' => 'Handcrafted noodle dishes',
                'items' => [
                    ['name' => 'Tonkotsu Ramen',           'price' => 22.90],
                    ['name' => 'Shoyu Ramen',              'price' => 20.90],
                    ['name' => 'Miso Ramen',               'price' => 21.90],
                    ['name' => 'Spicy Miso Ramen',         'price' => 23.90],
                    ['name' => 'Chashu Pork Udon',         'price' => 24.90],
                    ['name' => 'Tempura Udon',             'price' => 22.90],
                ],
            ],
            [
                'name' => 'Appetisers', 'description' => 'Japanese starters',
                'items' => [
                    ['name' => 'Gyoza (6 pcs)',            'price' => 13.90],
                    ['name' => 'Edamame',                  'price' => 7.90],
                    ['name' => 'Takoyaki (6 pcs)',         'price' => 14.90],
                    ['name' => 'Karaage (5 pcs)',          'price' => 15.90],
                    ['name' => 'Miso Soup',                'price' => 5.90],
                ],
            ],
            [
                'name' => 'Rice Bowls', 'description' => 'Donburi and rice dishes',
                'items' => [
                    ['name' => 'Chicken Karaage Don',      'price' => 19.90],
                    ['name' => 'Gyudon (Beef Bowl)',       'price' => 22.90],
                    ['name' => 'Salmon Teriyaki Don',      'price' => 26.90],
                    ['name' => 'Oyakodon',                 'price' => 18.90],
                    ['name' => 'Katsudon',                 'price' => 21.90],
                ],
            ],
            [
                'name' => 'Drinks', 'description' => 'Japanese drinks',
                'items' => [
                    ['name' => 'Iced Green Tea',           'price' => 6.90],
                    ['name' => 'Iced Matcha Latte',        'price' => 12.90],
                    ['name' => 'Ramune Soda',              'price' => 8.90],
                    ['name' => 'Yuzu Lemonade',            'price' => 10.90],
                    ['name' => 'Sparkling Water',          'price' => 4.90],
                ],
            ],
        ];
    }

    private function pizzaMenu(): array
    {
        return [
            [
                'name' => 'Pizzas', 'description' => 'Stone-baked artisan pizzas',
                'items' => [
                    ['name' => 'Margherita',               'price' => 22.90],
                    ['name' => 'Pepperoni',                'price' => 26.90],
                    ['name' => 'BBQ Chicken',              'price' => 27.90],
                    ['name' => 'Hawaiian',                 'price' => 24.90],
                    ['name' => 'Truffle Mushroom',         'price' => 29.90],
                    ['name' => 'Meat Lovers',              'price' => 31.90],
                ],
            ],
            [
                'name' => 'Pasta', 'description' => 'Homemade pasta dishes',
                'items' => [
                    ['name' => 'Spaghetti Bolognese',      'price' => 21.90],
                    ['name' => 'Carbonara',                'price' => 22.90],
                    ['name' => 'Penne Arrabiata',          'price' => 19.90],
                    ['name' => 'Seafood Aglio Olio',       'price' => 24.90],
                ],
            ],
            [
                'name' => 'Starters', 'description' => 'Italian appetisers',
                'items' => [
                    ['name' => 'Garlic Bread',             'price' => 8.90],
                    ['name' => 'Bruschetta',               'price' => 12.90],
                    ['name' => 'Calamari Fritti',          'price' => 16.90],
                    ['name' => 'Caesar Salad',             'price' => 14.90],
                ],
            ],
            [
                'name' => 'Drinks', 'description' => 'Beverages',
                'items' => [
                    ['name' => 'San Pellegrino',           'price' => 8.90],
                    ['name' => 'Fresh-Squeezed OJ',        'price' => 10.90],
                    ['name' => 'Iced Lemon Tea',           'price' => 7.90],
                    ['name' => 'Espresso',                 'price' => 8.90],
                    ['name' => 'Cappuccino',               'price' => 12.90],
                ],
            ],
        ];
    }
}

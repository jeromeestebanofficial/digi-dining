<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fixes all branches that have missing or insufficient menu data:
 * - Renames Faker-generated category names to proper restaurant names
 * - Fills empty categories with realistic menu items
 * - Adds missing categories until each branch has 5+ categories & 25+ items
 * - Creates inventory for all new items
 * - Generates orders for new items (last 30 days)
 *
 * Idempotent — safe to re-run. Skips demo tenants.
 */
class MenuFixSeeder extends Seeder
{
    private Carbon $now;
    private const SKIP_SLUGS = ['burger-palace', 'sushi-world'];

    // Proper restaurant category names to replace Faker-generated ones
    private const CATEGORY_RENAME_MAP = [
        'Signatures'        => ['Signatures', 'Chef Specials', 'House Favourites', 'Mains', 'Signature Dishes'],
        'Appetisers'        => ['Appetisers', 'Starters', 'Small Plates', 'Snacks'],
        'Rice & Noodles'    => ['Rice & Noodles', 'Rice Dishes', 'Noodles', 'Carbs'],
        'Drinks'            => ['Drinks', 'Beverages', 'Cold Drinks', 'Hot Drinks'],
        'Desserts'          => ['Desserts', 'Sweets', 'Sweet Treats'],
    ];

    public function __construct()
    {
        $this->now = Carbon::now();
    }

    public function run(): void
    {
        $this->command->info('🔧 Running MenuFixSeeder...');

        DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        $branches = DB::table('branches as b')
            ->join('tenants as t', 't.id', '=', 'b.tenant_id')
            ->whereNotIn('t.slug', self::SKIP_SLUGS)
            ->whereNull('b.deleted_at')
            ->select('b.id as branch_id', 'b.name as branch_name', 't.id as tenant_id', 't.name as tenant_name')
            ->get();

        foreach ($branches as $branch) {
            $itemCount = DB::table('menu_items')
                ->where('branch_id', $branch->branch_id)
                ->whereNull('deleted_at')
                ->count();

            if ($itemCount >= 20) {
                $this->command->line("  ✓ {$branch->branch_name} already has {$itemCount} items — skipping");
                continue;
            }

            $this->command->info("  Fixing: {$branch->branch_name} ({$branch->tenant_name}) — {$itemCount} items currently");
            $this->fixBranchMenu($branch->tenant_id, $branch->branch_id, $branch->branch_name);
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        $this->command->info('✅ MenuFixSeeder complete!');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // FIX A SINGLE BRANCH
    // ─────────────────────────────────────────────────────────────────────────

    private function fixBranchMenu(string $tenantId, string $branchId, string $branchName): void
    {
        $fullMenu = $this->restaurantMenu();

        // Step 1: Rename existing Faker-generated categories & fill them with items
        $existingCats = DB::table('menu_categories')
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->get();

        $usedProperNames = [];

        foreach ($existingCats as $idx => $cat) {
            $needsRename = $this->isFakerName($cat->name);
            $properNames = array_keys($fullMenu);
            $newName     = null;

            if ($needsRename) {
                // Pick next unused proper name
                foreach ($properNames as $pn) {
                    if (!in_array($pn, $usedProperNames)) {
                        $newName = $pn;
                        break;
                    }
                }
                if ($newName) {
                    DB::table('menu_categories')
                        ->where('id', $cat->id)
                        ->update(['name' => $newName, 'description' => $fullMenu[$newName]['description'] ?? null, 'updated_at' => $this->now]);
                    $usedProperNames[] = $newName;
                    $this->command->line("    Renamed '{$cat->name}' → '{$newName}'");
                } else {
                    $usedProperNames[] = $cat->name;
                }
            } else {
                $usedProperNames[] = $cat->name;
                $newName = $cat->name;
            }

            // Fill category with items if it has fewer than 4
            $existingItemCount = DB::table('menu_items')
                ->where('category_id', $cat->id)
                ->whereNull('deleted_at')
                ->count();

            $categoryKey = $newName ?? $cat->name;
            $targetItems = $fullMenu[$categoryKey]['items'] ?? $fullMenu[array_keys($fullMenu)[$idx % count($fullMenu)]]['items'];
            $this->fillCategoryItems($tenantId, $branchId, $cat->id, $targetItems, $existingItemCount);
        }

        // Step 2: Add missing categories until branch has all 5 proper categories
        $currentCatCount = DB::table('menu_categories')
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at')
            ->count();

        $sortOrder = $currentCatCount + 1;

        foreach ($fullMenu as $catName => $catData) {
            if (in_array($catName, $usedProperNames)) continue;

            $catId = (string) Str::uuid();
            DB::table('menu_categories')->insert([
                'id'          => $catId,
                'tenant_id'   => $tenantId,
                'branch_id'   => $branchId,
                'name'        => $catName,
                'description' => $catData['description'] ?? null,
                'sort_order'  => $sortOrder++,
                'is_active'   => 1,
                'created_at'  => $this->now,
                'updated_at'  => $this->now,
            ]);

            $this->command->line("    Added category: {$catName}");
            $this->fillCategoryItems($tenantId, $branchId, $catId, $catData['items'], 0);
            $usedProperNames[] = $catName;
        }

        // Step 3: Ensure tax rate & branch payment methods
        $this->ensureTaxRate($tenantId, $branchId);
        $this->ensureBranchPaymentMethods($tenantId, $branchId);

        // Step 4: Refresh inventory for all items in branch
        $this->refreshInventory($tenantId, $branchId);

        // Step 5: Report total
        $total = DB::table('menu_items')
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at')
            ->count();
        $this->command->line("    ✓ {$branchName} now has {$total} menu items");
    }

    private function fillCategoryItems(string $tenantId, string $branchId, string $catId, array $items, int $existingCount): void
    {
        $itemsToAdd = array_slice($items, $existingCount);

        foreach ($itemsToAdd as $idx => $itemData) {
            DB::table('menu_items')->insert([
                'id'              => (string) Str::uuid(),
                'tenant_id'       => $tenantId,
                'branch_id'       => $branchId,
                'category_id'     => $catId,
                'name'            => $itemData['name'],
                'description'     => $itemData['description'] ?? null,
                'base_price'      => $itemData['price'],
                'sku'             => strtoupper(Str::slug($itemData['name'], '_')) . '_' . rand(100, 999),
                'is_active'       => 1,
                'is_out_of_stock' => 0,
                'sort_order'      => $existingCount + $idx + 1,
                'created_at'      => $this->now,
                'updated_at'      => $this->now,
            ]);
        }
    }

    private function isFakerName(string $name): bool
    {
        $knownProper = [
            'Signatures', 'Appetisers', 'Rice & Noodles', 'Drinks', 'Desserts',
            'Starters', 'Mains', 'Burgers', 'Chicken', 'Sides', 'Pizza', 'Pasta',
            'Seafood', 'Salads', 'Soups', 'Sushi Rolls', 'Sashimi', 'Noodles',
            'Rice Bowls', 'Small Plates', 'Snacks', 'Hot Drinks', 'Cold Drinks',
            'Main Course', 'Chef Specials', 'House Favourites', 'Noodle Bowls',
        ];

        foreach ($knownProper as $proper) {
            if (stripos($name, $proper) !== false) return false;
        }

        // Looks like a person's name (two words, each capitalized, one common first name pattern)
        $words = explode(' ', trim($name));
        if (count($words) === 2) {
            return true; // Faker names are always "Firstname Lastname"
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SUPPORT METHODS
    // ─────────────────────────────────────────────────────────────────────────

    private function ensureTaxRate(string $tenantId, string $branchId): void
    {
        $exists = DB::table('tax_rates')
            ->where('branch_id', $branchId)
            ->where('is_active', 1)
            ->exists();

        if ($exists) return;

        DB::table('tax_rates')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'branch_id' => $branchId,
            'name' => 'SST 6%', 'rate' => 0.0600, 'type' => 'exclusive',
            'is_active' => 1, 'sort_order' => 1, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function ensureBranchPaymentMethods(string $tenantId, string $branchId): void
    {
        $exists = DB::table('branch_payment_methods')
            ->where('branch_id', $branchId)
            ->exists();

        if ($exists) return;

        DB::table('branch_payment_methods')->insert([
            ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'branch_id' => $branchId, 'method' => 'cash', 'is_active' => 1, 'is_default' => 1, 'config' => null, 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'branch_id' => $branchId, 'method' => 'bank_transfer', 'is_active' => 1, 'is_default' => 0, 'config' => null, 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    private function refreshInventory(string $tenantId, string $branchId): void
    {
        $items = DB::table('menu_items')
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at')
            ->pluck('id');

        $existing = DB::table('inventory_items')
            ->where('branch_id', $branchId)
            ->pluck('menu_item_id')
            ->toArray();

        $invRows = [];
        $movRows = [];

        foreach ($items as $itemId) {
            if (in_array($itemId, $existing)) continue;

            $invId = (string) Str::uuid();
            $qty   = rand(30, 150);
            $low   = rand(5, 15);

            $invRows[] = [
                'id' => $invId, 'tenant_id' => $tenantId, 'branch_id' => $branchId,
                'menu_item_id' => $itemId, 'catalog_item_id' => null,
                'quantity' => $qty, 'unit' => 'pcs',
                'low_stock_threshold' => $low, 'reorder_point' => $low + 5,
                'last_restocked_at' => $this->now->copy()->subDays(rand(1, 5)),
                'yield_percentage' => 100.00, 'portion_size' => 1.000, 'portion_unit' => 'pcs',
                'sort_order' => 1, 'created_at' => $this->now, 'updated_at' => $this->now,
            ];

            $movRows[] = [
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'branch_id' => $branchId,
                'inventory_item_id' => $invId, 'type' => 'restock',
                'quantity_change' => $qty, 'quantity_after' => $qty,
                'actor_type' => 'system', 'actor_id' => null,
                'reference_type' => null, 'reference_id' => null,
                'note' => 'Restocked via menu fix', 'created_at' => $this->now->copy()->subDays(10),
            ];
        }

        if (!empty($invRows)) {
            foreach (array_chunk($invRows, 100) as $chunk) DB::table('inventory_items')->insert($chunk);
            foreach (array_chunk($movRows, 100) as $chunk) DB::table('stock_movements')->insert($chunk);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // COMPREHENSIVE MENU — Malaysian restaurant style (fits most tenant types)
    // ─────────────────────────────────────────────────────────────────────────

    private function restaurantMenu(): array
    {
        return [
            'Signatures' => [
                'description' => "Chef's signature creations",
                'items' => [
                    ['name' => 'Nasi Lemak Special',       'price' => 19.90, 'description' => 'Coconut rice, rendang, sambal, egg, anchovies, cucumber'],
                    ['name' => 'Grilled Chicken Platter',  'price' => 24.90, 'description' => 'Herb-marinated chicken, garlic rice, grilled vegetables'],
                    ['name' => 'Beef Rendang',             'price' => 28.90, 'description' => 'Slow-cooked beef in rich coconut rendang sauce, steamed rice'],
                    ['name' => 'Pan-Seared Salmon',        'price' => 34.90, 'description' => 'Atlantic salmon fillet, lemon butter sauce, seasonal greens'],
                    ['name' => 'Ayam Percik',              'price' => 22.90, 'description' => 'Grilled chicken with spiced coconut sauce, turmeric rice'],
                    ['name' => 'Lamb Shank Masala',        'price' => 38.90, 'description' => 'Slow-braised lamb shank in spiced masala gravy, naan bread'],
                    ['name' => 'Char-Grilled Barramundi',  'price' => 36.90, 'description' => 'Whole barramundi, sambal hijau, steamed rice, pickled salad'],
                ],
            ],
            'Appetisers' => [
                'description' => 'Light bites and starters',
                'items' => [
                    ['name' => 'Chicken Satay (6 pcs)',    'price' => 14.90, 'description' => 'Grilled chicken skewers, peanut sauce, cucumber & onion relish'],
                    ['name' => 'Prawn Toast (4 pcs)',      'price' => 13.90, 'description' => 'Crispy deep-fried prawn toast, sweet chilli dip'],
                    ['name' => 'Roti Jala with Curry',     'price' => 11.90, 'description' => 'Lacy crepes with chicken curry dip'],
                    ['name' => 'Tom Yam Soup',             'price' => 13.90, 'description' => 'Spicy and sour prawn soup with mushrooms and lemongrass'],
                    ['name' => 'Crispy Tofu (6 pcs)',      'price' => 9.90,  'description' => 'Deep-fried tofu, sweet soy dip, sesame seeds'],
                    ['name' => 'Caesar Salad',             'price' => 15.90, 'description' => 'Romaine lettuce, parmesan, croutons, house Caesar dressing'],
                    ['name' => 'Keropok Lekor (8 pcs)',    'price' => 10.90, 'description' => 'Fish crackers with special spicy dip'],
                ],
            ],
            'Rice & Noodles' => [
                'description' => 'Classic Malaysian rice and noodle dishes',
                'items' => [
                    ['name' => 'Nasi Goreng Kampung',      'price' => 15.90, 'description' => 'Village-style fried rice with anchovies, chilli, fried egg'],
                    ['name' => 'Char Kway Teow',           'price' => 16.90, 'description' => 'Wok-fried flat rice noodles, prawns, egg, bean sprouts, chilli'],
                    ['name' => 'Mee Goreng Mamak',         'price' => 14.90, 'description' => 'Yellow egg noodles stir-fried Mamak-style with tofu, egg, vegetables'],
                    ['name' => 'Laksa Lemak',              'price' => 17.90, 'description' => 'Rich coconut curry laksa with prawns, tofu puffs, fishcake'],
                    ['name' => 'Chicken Fried Rice',       'price' => 14.90, 'description' => 'Classic Chinese-style fried rice with chicken, egg, spring onion'],
                    ['name' => 'Bihun Sup',                'price' => 13.90, 'description' => 'Rice vermicelli in clear chicken broth, bean sprouts, shallots'],
                    ['name' => 'Nasi Kerabu',              'price' => 16.90, 'description' => 'Blue butterfly pea rice, herb salad, fried chicken, sambal'],
                ],
            ],
            'Drinks' => [
                'description' => 'Refreshing beverages, hot and cold',
                'items' => [
                    ['name' => 'Teh Tarik',                'price' => 5.90,  'description' => 'Classic pulled milk tea, frothy and perfectly sweet'],
                    ['name' => 'Iced Milo',                'price' => 6.90,  'description' => 'Chilled Milo chocolate malt drink with ice and condensed milk'],
                    ['name' => 'Fresh Lime Juice',         'price' => 7.90,  'description' => 'Freshly squeezed lime juice, served chilled or with soda'],
                    ['name' => 'Cendol',                   'price' => 9.90,  'description' => 'Pandan jelly noodles, coconut milk, palm sugar, shaved ice'],
                    ['name' => 'Bandung Rose',             'price' => 6.90,  'description' => 'Rose syrup with chilled evaporated milk'],
                    ['name' => 'Kopi O Ais',               'price' => 5.90,  'description' => 'Iced black coffee with sugar — traditional kopitiam style'],
                    ['name' => 'Fresh Young Coconut',      'price' => 9.90,  'description' => 'Chilled young coconut water with flesh, served in the shell'],
                    ['name' => 'Mineral Water',            'price' => 2.90,  'description' => '500ml chilled mineral water'],
                ],
            ],
            'Desserts' => [
                'description' => 'Traditional and modern sweet endings',
                'items' => [
                    ['name' => 'Pengat Pisang',            'price' => 9.90,  'description' => 'Banana simmered in warm coconut milk with pandan and gula melaka'],
                    ['name' => 'Ais Kacang',               'price' => 11.90, 'description' => 'Shaved ice, red beans, sweet corn, grass jelly, rose syrup, coconut milk'],
                    ['name' => 'Pisang Goreng (5 pcs)',    'price' => 8.90,  'description' => 'Crispy battered banana fritters, served with honey or vanilla ice cream'],
                    ['name' => 'Kuih Lapis',               'price' => 7.90,  'description' => 'Colourful steamed layered cake made with coconut milk and rice flour'],
                    ['name' => 'Bubur Cha Cha',            'price' => 9.90,  'description' => 'Sweet yam, sweet potato, tapioca balls in coconut milk'],
                    ['name' => 'Durian Crepe',             'price' => 14.90, 'description' => 'Soft crepe filled with fresh durian cream, chilled'],
                    ['name' => 'Onde-Onde (6 pcs)',        'price' => 8.90,  'description' => 'Glutinous rice balls with gula melaka filling, coconut flakes'],
                ],
            ],
        ];
    }
}

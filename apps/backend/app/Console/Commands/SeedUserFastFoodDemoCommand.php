<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\User;
use App\Support\MenuCache;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds a large generic fast-food-style menu, inventory catalog (ingredients), and branch stock
 * for an existing tenant user (e.g. QA accounts).
 *
 * Menu SKUs use prefix QA_FF_; catalog SKUs use QA_CAT_.
 * With --force, removes prior QA seed for the branch only when no order lines reference QA menu items.
 *
 * Usage:
 *   php artisan digidining:seed-user-fast-food demo-owner@example.com
 *   php artisan digidining:seed-user-fast-food demo-owner@example.com --branch=<uuid> --force
 */
class SeedUserFastFoodDemoCommand extends Command
{
    protected $signature = 'digidining:seed-user-fast-food
                            {email=demo-owner@example.com : Tenant user email}
                            {--branch= : Branch UUID (defaults to user\'s branch or first tenant branch)}
                            {--force : Replace existing QA seed (QA_FF_ / QA_CAT_) if safe}';

    protected $description = 'Seed bulk fast-food-style menu + catalog + inventory for a tenant user (QA/demo).';

    private Carbon $now;

    public function __construct()
    {
        parent::__construct();
        $this->now = Carbon::now();
    }

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user === null) {
            $this->error("No user found with email: {$email}");

            return self::FAILURE;
        }
        if ($user->tenant_id === null) {
            $this->error('User has no tenant_id.');

            return self::FAILURE;
        }

        $branch = $this->resolveBranch($user, (string) $this->option('branch'));
        if ($branch === null) {
            return self::FAILURE;
        }

        $this->info("Tenant branch: {$branch->name} ({$branch->id})");

        if ($this->option('force')) {
            if (! $this->clearQaSeedIfSafe($user->tenant_id, $branch->id)) {
                return self::FAILURE;
            }
        } elseif ($this->qaSeedExists($branch->id)) {
            $this->warn('QA fast-food seed already present for this branch. Use --force to replace (if no orders on QA items).');

            return self::SUCCESS;
        }

        $taxRateId = $this->ensureTaxRate($user->tenant_id, $branch->id);
        $this->insertMenuVersion($user->tenant_id, $branch->id, (int) $user->id);

        $menuDef = $this->fastFoodMenuDefinition();
        $sortBase = (int) (DB::table('menu_categories')->where('branch_id', $branch->id)->max('sort_order') ?? 0);
        $menuItems = [];
        $catOrder = 0;

        foreach ($menuDef as $categoryData) {
            $catOrder++;
            $categoryId = (string) Str::uuid();
            DB::table('menu_categories')->insert([
                'id' => $categoryId,
                'tenant_id' => $user->tenant_id,
                'branch_id' => $branch->id,
                'name' => $categoryData['name'],
                'description' => $categoryData['description'] ?? null,
                'sort_order' => $sortBase + $catOrder,
                'is_active' => 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);

            foreach ($categoryData['items'] as $idx => $itemData) {
                $itemId = (string) Str::uuid();
                $sku = 'QA_FF_'.strtoupper(Str::slug($itemData['name'], '_')).'_'.random_int(1000, 9999);
                DB::table('menu_items')->insert([
                    'id' => $itemId,
                    'tenant_id' => $user->tenant_id,
                    'branch_id' => $branch->id,
                    'category_id' => $categoryId,
                    'name' => $itemData['name'],
                    'description' => $itemData['description'] ?? null,
                    'base_price' => $itemData['price'],
                    'sku' => $sku,
                    'is_active' => 1,
                    'is_out_of_stock' => 0,
                    'sort_order' => $idx + 1,
                    'tax_rate_id' => $taxRateId,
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
                            'tenant_id' => $user->tenant_id,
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

        $this->attachModifierGroup($user->tenant_id, $branch->id, $menuItems);

        $catalogIds = $this->seedIngredientCatalog($user->tenant_id);
        $this->seedCatalogInventory($user->tenant_id, $branch->id, $catalogIds);
        $this->seedMenuInventory($user->tenant_id, $branch->id, $menuItems);

        // API caches GET /menu/categories and /menu/items per branch; raw SQL seed bypasses Eloquent hooks.
        MenuCache::invalidateBranch($user->tenant_id, $branch->id);

        $this->info('Done. Menu items: '.count($menuItems).', catalog ingredients: '.count($catalogIds).'.');
        $this->comment('Menu cache cleared for this branch — reload POS / menus to see items.');
        $this->comment('If POS is still empty: ensure the active branch matches this one ('.$branch->id.'), or re-seed with --branch=<that-branch-uuid>.');

        return self::SUCCESS;
    }

    private function resolveBranch(User $user, string $branchOption): ?Branch
    {
        if ($branchOption !== '') {
            $b = Branch::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('id', $branchOption)
                ->first();
            if ($b === null) {
                $this->error('Branch not found for this tenant (check --branch UUID).');

                return null;
            }

            return $b;
        }

        if ($user->branch_id !== null) {
            $b = Branch::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('id', $user->branch_id)
                ->first();
            if ($b !== null) {
                return $b;
            }
        }

        return Branch::query()
            ->where('tenant_id', $user->tenant_id)
            ->orderBy('name')
            ->first()
            ?? tap(null, fn () => $this->error('No branch found for this tenant.'));
    }

    private function qaSeedExists(string $branchId): bool
    {
        return DB::table('menu_categories')
            ->where('branch_id', $branchId)
            ->where('name', 'QA — Fast Food (seed)')
            ->exists();
    }

    private function clearQaSeedIfSafe(string $tenantId, string $branchId): bool
    {
        $itemIds = DB::table('menu_items')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('sku', 'like', 'QA_FF_%')
            ->pluck('id')
            ->all();

        foreach ($itemIds as $mid) {
            $c = DB::table('order_items')->where('menu_item_id', $mid)->count();
            if ($c > 0) {
                $this->error('Cannot --force: order lines still reference QA menu items. Remove or complete orders first.');

                return false;
            }
        }

        $invMenuIds = DB::table('inventory_items')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotNull('menu_item_id')
            ->whereIn('menu_item_id', $itemIds)
            ->pluck('id')
            ->all();

        $this->deleteStockMovementsForInventory($tenantId, $branchId, $invMenuIds);
        if ($invMenuIds !== []) {
            DB::table('inventory_items')->whereIn('id', $invMenuIds)->delete();
        }

        if ($itemIds !== []) {
            DB::table('menu_item_modifier_groups')->whereIn('menu_item_id', $itemIds)->delete();
            DB::table('menu_item_variants')->whereIn('menu_item_id', $itemIds)->delete();
            DB::table('menu_items')->whereIn('id', $itemIds)->delete();
        }

        DB::table('menu_categories')
            ->where('branch_id', $branchId)
            ->where('name', 'like', 'QA — %')
            ->delete();

        $modGroupIds = DB::table('modifier_groups')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('name', 'QA — Extras')
            ->pluck('id')
            ->all();

        if ($modGroupIds !== []) {
            DB::table('modifiers')->whereIn('modifier_group_id', $modGroupIds)->delete();
            DB::table('modifier_groups')->whereIn('id', $modGroupIds)->delete();
        }

        $catIds = DB::table('inventory_catalog')
            ->where('tenant_id', $tenantId)
            ->where('sku', 'like', 'QA_CAT_%')
            ->pluck('id')
            ->all();

        $invCatIds = DB::table('inventory_items')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereIn('catalog_item_id', $catIds)
            ->pluck('id')
            ->all();

        $this->deleteStockMovementsForInventory($tenantId, $branchId, $invCatIds);
        if ($invCatIds !== []) {
            DB::table('inventory_items')->whereIn('id', $invCatIds)->delete();
        }

        if ($catIds !== []) {
            DB::table('inventory_catalog')->whereIn('id', $catIds)->delete();
        }

        $this->info('Cleared previous QA fast-food seed for this branch.');

        return true;
    }

    /**
     * @param  list<string>  $inventoryItemIds
     */
    private function deleteStockMovementsForInventory(string $tenantId, string $branchId, array $inventoryItemIds): void
    {
        if ($inventoryItemIds === []) {
            return;
        }
        foreach (array_chunk($inventoryItemIds, 200) as $chunk) {
            DB::table('stock_movements')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereIn('inventory_item_id', $chunk)
                ->delete();
        }
    }

    private function ensureTaxRate(string $tenantId, string $branchId): string
    {
        $existing = DB::table('tax_rates')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->value('id');

        if ($existing !== null) {
            return (string) $existing;
        }

        $taxRateId = (string) Str::uuid();
        DB::table('tax_rates')->insert([
            'id' => $taxRateId,
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'name' => 'SST 6%',
            'rate' => 0.0600,
            'type' => 'exclusive',
            'is_active' => 1,
            'sort_order' => 1,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);

        return $taxRateId;
    }

    private function insertMenuVersion(string $tenantId, string $branchId, int $createdBy): void
    {
        DB::table('menu_versions')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'hash' => Str::random(64),
            'published_at' => $this->now->copy()->subDay(),
            'created_by' => $createdBy,
            'created_at' => $this->now->copy()->subDay(),
        ]);
    }

    /**
     * @param  list<array{id: string, name: string, price: float}>  $menuItems
     */
    private function attachModifierGroup(string $tenantId, string $branchId, array $menuItems): void
    {
        $modGroupId = (string) Str::uuid();
        DB::table('modifier_groups')->insert([
            'id' => $modGroupId,
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'name' => 'QA — Extras',
            'is_required' => 0,
            'min_selections' => 0,
            'max_selections' => 4,
            'sort_order' => 99,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);

        $modifiers = [
            ['Extra cheese slice', 1.20],
            ['Extra pickle', 0.40],
            ['Add bacon strip', 2.00],
            ['Add fried egg', 1.60],
            ['Large drink upgrade', 1.50],
            ['No onions', 0.00],
        ];

        foreach ($modifiers as $mi => $mod) {
            DB::table('modifiers')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'modifier_group_id' => $modGroupId,
                'name' => $mod[0],
                'price_adjustment' => $mod[1],
                'is_active' => 1,
                'sort_order' => $mi + 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);
        }

        foreach (array_slice($menuItems, 0, min(12, count($menuItems))) as $item) {
            DB::table('menu_item_modifier_groups')->insert([
                'id' => (string) Str::uuid(),
                'menu_item_id' => $item['id'],
                'modifier_group_id' => $modGroupId,
                'sort_order' => 1,
                'created_at' => $this->now,
            ]);
        }
    }

    /**
     * @return list<string> Catalog item ids
     */
    private function seedIngredientCatalog(string $tenantId): array
    {
        $rows = $this->ingredientCatalogRows();
        $ids = [];

        foreach ($rows as $row) {
            $id = (string) Str::uuid();
            $ids[] = $id;
            DB::table('inventory_catalog')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'supplier_id' => null,
                'name' => $row['name'],
                'sku' => $row['sku'],
                'image_path' => null,
                'item_type' => 'raw_ingredient',
                'category' => $row['category'],
                'description' => $row['description'] ?? null,
                'storage_location' => $row['storage'] ?? null,
                'purchase_unit' => $row['purchase_unit'],
                'usage_unit' => $row['usage_unit'],
                'cost_per_purchase_unit' => $row['cost'],
                'is_global' => 0,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);
        }

        return $ids;
    }

    /**
     * @param  list<string>  $catalogIds
     */
    private function seedCatalogInventory(string $tenantId, string $branchId, array $catalogIds): void
    {
        $invRows = [];
        $movRows = [];

        foreach ($catalogIds as $catId) {
            $invId = (string) Str::uuid();
            $quantity = rand(30, 400);
            $low = max(5, (int) floor($quantity * 0.15));

            $invRows[] = [
                'id' => $invId,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'menu_item_id' => null,
                'catalog_item_id' => $catId,
                'quantity' => $quantity,
                'unit' => 'pcs',
                'low_stock_threshold' => $low,
                'reorder_point' => $low + 10,
                'last_restocked_at' => $this->now->copy()->subDays(rand(1, 10)),
                'yield_percentage' => 100.00,
                'portion_size' => 1.000,
                'portion_unit' => 'pcs',
                'sort_order' => 1,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ];

            $movRows[] = [
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'inventory_item_id' => $invId,
                'type' => 'restock',
                'quantity_change' => $quantity,
                'quantity_after' => $quantity,
                'actor_type' => 'system',
                'actor_id' => null,
                'reference_type' => null,
                'reference_id' => null,
                'note' => 'QA seed — ingredient stock',
                'created_at' => $this->now->copy()->subDays(20),
            ];
        }

        foreach (array_chunk($invRows, 150) as $chunk) {
            DB::table('inventory_items')->insert($chunk);
        }
        foreach (array_chunk($movRows, 200) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
    }

    /**
     * @param  list<array{id: string, name: string, price: float}>  $menuItems
     */
    private function seedMenuInventory(string $tenantId, string $branchId, array $menuItems): void
    {
        $invRows = [];
        $movRows = [];

        foreach ($menuItems as $item) {
            $invId = (string) Str::uuid();
            $quantity = rand(25, 120);
            $low = rand(4, 18);

            $invRows[] = [
                'id' => $invId,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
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
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'inventory_item_id' => $invId,
                'type' => 'restock',
                'quantity_change' => $quantity,
                'quantity_after' => $quantity,
                'actor_type' => 'system',
                'actor_id' => null,
                'reference_type' => null,
                'reference_id' => null,
                'note' => 'QA seed — finished goods',
                'created_at' => $this->now->copy()->subDays(18),
            ];
        }

        foreach (array_chunk($invRows, 200) as $chunk) {
            DB::table('inventory_items')->insert($chunk);
        }
        foreach (array_chunk($movRows, 200) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
    }

    /**
     * Generic drive-thru–style categories (not modeled on any single brand).
     *
     * @return list<array{name: string, description?: string, items: list<array{name: string, price: float, description?: string, variants?: list<array{name: string, price: float>}>}>
     */
    private function fastFoodMenuDefinition(): array
    {
        $L = static fn (array $items): array => array_map(
            fn (array $x) => $x + ['description' => $x['description'] ?? null],
            $items
        );

        return [
            [
                'name' => 'QA — Fast Food (seed)',
                'description' => 'Large demo set for QA — burgers, sides, drinks',
                'items' => [
                    ['name' => 'Single beef sandwich', 'price' => 8.90, 'description' => 'Beef patty, cheese, ketchup, mustard, pickle, onion'],
                    ['name' => 'Double beef sandwich', 'price' => 12.50, 'description' => 'Two beef patties with cheese and classic sauce'],
                    ['name' => 'Triple stack sandwich', 'price' => 15.90, 'description' => 'Three beef patties, triple cheese'],
                    ['name' => 'Crispy chicken sandwich', 'price' => 11.90, 'description' => 'Crispy fillet, mayo, lettuce'],
                    ['name' => 'Spicy crispy chicken', 'price' => 12.40, 'description' => 'Spicy breaded fillet, pepper mayo, pickles'],
                    ['name' => 'Grilled chicken sandwich', 'price' => 10.90, 'description' => 'Grilled breast, honey mustard'],
                    ['name' => 'Breaded fish sandwich', 'price' => 10.50, 'description' => 'Fish fillet, tartar sauce, cheese'],
                    ['name' => 'Breakfast muffin sandwich', 'price' => 9.20, 'description' => 'Sausage, egg, cheese on toasted muffin'],
                    ['name' => 'Hotcakes breakfast platter', 'price' => 12.80, 'description' => 'Three pancakes with syrup and butter'],
                ],
            ],
            [
                'name' => 'QA — Burgers & melts',
                'description' => null,
                'items' => $L([
                    ['name' => 'Classic cheeseburger', 'price' => 6.50],
                    ['name' => 'Bacon cheeseburger', 'price' => 9.80],
                    ['name' => 'Mushroom melt burger', 'price' => 11.20],
                    ['name' => 'BBQ onion burger', 'price' => 10.90],
                    ['name' => 'Deluxe burger meal-sized', 'price' => 14.50],
                    ['name' => 'Veggie patty sandwich', 'price' => 9.90],
                ]),
            ],
            [
                'name' => 'QA — Chicken & nuggets',
                'description' => null,
                'items' => $L([
                    ['name' => 'Fried chicken pieces (2 pc)', 'price' => 11.00],
                    ['name' => 'Fried chicken pieces (3 pc)', 'price' => 14.50],
                    ['name' => 'Chicken nuggets (6 pc)', 'price' => 8.50],
                    ['name' => 'Chicken nuggets (10 pc)', 'price' => 12.90],
                    ['name' => 'Popcorn chicken snack', 'price' => 7.90],
                    ['name' => 'Crispy strips (3 pc)', 'price' => 10.20],
                ]),
            ],
            [
                'name' => 'QA — Sides',
                'description' => null,
                'items' => $L([
                    ['name' => 'French fries (small)', 'price' => 4.50],
                    ['name' => 'French fries (medium)', 'price' => 5.80],
                    ['name' => 'French fries (large)', 'price' => 6.80],
                    ['name' => 'Waffle potato fries', 'price' => 6.20],
                    ['name' => 'Onion rings (8 pc)', 'price' => 7.40],
                    ['name' => 'Mozzarella sticks (6 pc)', 'price' => 8.90],
                    ['name' => 'Side salad', 'price' => 6.00],
                    ['name' => 'Apple slices', 'price' => 3.50],
                ]),
            ],
            [
                'name' => 'QA — Salads',
                'description' => null,
                'items' => $L([
                    ['name' => 'Garden side salad', 'price' => 7.90],
                    ['name' => 'Grilled chicken Caesar', 'price' => 14.90],
                    ['name' => 'Crispy chicken ranch salad', 'price' => 15.50],
                    ['name' => 'Southwest chicken salad', 'price' => 15.20],
                ]),
            ],
            [
                'name' => 'QA — Breakfast',
                'description' => null,
                'items' => $L([
                    ['name' => 'Folded egg & cheese biscuit', 'price' => 6.80],
                    ['name' => 'Sausage burrito', 'price' => 8.20],
                    ['name' => 'Hash brown patty (2 pc)', 'price' => 4.00],
                    ['name' => 'Hot coffee (regular)', 'price' => 4.20],
                    ['name' => 'Orange juice (small)', 'price' => 4.50],
                ]),
            ],
            [
                'name' => 'QA — Drinks & shakes',
                'description' => null,
                'items' => array_merge($L([
                    ['name' => 'Soft drink (small)', 'price' => 3.20],
                    ['name' => 'Soft drink (medium)', 'price' => 3.80],
                    ['name' => 'Soft drink (large)', 'price' => 4.40],
                    ['name' => 'Iced tea (medium)', 'price' => 3.90],
                    ['name' => 'Bottled water', 'price' => 2.80],
                    ['name' => 'Chocolate shake', 'price' => 9.90],
                    ['name' => 'Vanilla shake', 'price' => 9.90],
                    ['name' => 'Strawberry shake', 'price' => 9.90],
                    ['name' => 'Mixed berry smoothie', 'price' => 11.50],
                ]), [
                    [
                        'name' => 'Frozen dessert drink (flavours)',
                        'price' => 8.50,
                        'description' => 'Choose flavour at POS',
                        'variants' => [
                            ['name' => 'Caramel', 'price' => 8.50],
                            ['name' => 'Mocha', 'price' => 8.90],
                            ['name' => 'Vanilla bean', 'price' => 8.50],
                        ],
                    ],
                ]),
            ],
            [
                'name' => 'QA — Desserts',
                'description' => null,
                'items' => $L([
                    ['name' => 'Soft serve cone', 'price' => 3.50],
                    ['name' => 'Soft serve cup', 'price' => 4.20],
                    ['name' => 'Hot fudge sundae', 'price' => 6.80],
                    ['name' => 'Baked fruit turnover', 'price' => 4.80],
                    ['name' => 'Chocolate chunk cookie', 'price' => 2.50],
                    ['name' => 'Brownie square', 'price' => 3.80],
                ]),
            ],
            [
                'name' => 'QA — Happy meal style (bundles)',
                'description' => 'Bundle examples for testing combos',
                'items' => $L([
                    ['name' => 'Kids burger combo', 'price' => 12.90, 'description' => 'Small burger, small fries, small drink, toy'],
                    ['name' => 'Chicken nugget kids combo', 'price' => 11.90, 'description' => 'Nuggets, fries, juice box'],
                    ['name' => 'Family nugget bucket (20 pc)', 'price' => 38.90],
                    ['name' => 'Chicken strip bucket (12 pc)', 'price' => 42.00],
                ]),
            ],
        ];
    }

    /**
     * @return list<array{name: string, sku: string, category: string, purchase_unit: string, usage_unit: string, cost: float, description?: string, storage?: string}>
     */
    private function ingredientCatalogRows(): array
    {
        $p = static fn (string $name, string $cat, string $pu, string $uu, float $cost, ?string $st = null): array => [
            'name' => $name,
            'sku' => 'QA_CAT_'.strtoupper(Str::slug($name, '_')).'_'.random_int(100, 999),
            'category' => $cat,
            'purchase_unit' => $pu,
            'usage_unit' => $uu,
            'cost' => $cost,
            'storage' => $st,
            'description' => 'QA seed ingredient',
        ];

        return [
            $p('Beef patty ¼ lb frozen', 'Protein', 'case', 'pcs', 42.00, 'Freezer A'),
            $p('Chicken breast fillet breaded', 'Protein', 'case', 'pcs', 58.00, 'Freezer A'),
            $p('Fish fillet breaded', 'Protein', 'case', 'pcs', 48.50, 'Freezer A'),
            $p('Sausage patty breakfast', 'Protein', 'case', 'pcs', 32.00, 'Freezer B'),
            $p('Bacon strips pre-sliced', 'Protein', 'kg', 'pcs', 28.00, 'Chiller'),
            $p('Hamburger bun 4 inch', 'Bakery', 'carton', 'pcs', 18.00, 'Dry storage'),
            $p('Sesame bun premium', 'Bakery', 'carton', 'pcs', 22.00, 'Dry storage'),
            $p('English muffin split', 'Bakery', 'carton', 'pcs', 16.50, 'Dry storage'),
            $p('American cheese slice', 'Dairy', 'box', 'pcs', 36.00, 'Chiller'),
            $p('Shredded lettuce blend', 'Produce', 'kg', 'kg', 8.50, 'Walk-in'),
            $p('Sliced tomato', 'Produce', 'kg', 'kg', 9.00, 'Walk-in'),
            $p('Dill pickle chips', 'Grocery', 'pail', 'kg', 14.00, 'Dry storage'),
            $p('Diced onion fresh', 'Produce', 'kg', 'kg', 6.20, 'Walk-in'),
            $p('Ketchup pouch 500ml', 'Sauces', 'each', 'ml', 4.50, 'Dry storage'),
            $p('Mustard squeeze bottle', 'Sauces', 'each', 'ml', 3.80, 'Dry storage'),
            $p('Mayonnaise pail', 'Sauces', 'each', 'kg', 28.00, 'Chiller'),
            $p('Tartar sauce pail', 'Sauces', 'each', 'kg', 26.00, 'Chiller'),
            $p('French fry potato ½"', 'Frozen veg', 'case', 'kg', 35.00, 'Freezer B'),
            $p('Hash brown patty frozen', 'Frozen veg', 'case', 'pcs', 24.00, 'Freezer B'),
            $p('Chicken nuggets IQF', 'Frozen', 'case', 'pcs', 52.00, 'Freezer A'),
            $p('Chocolate shake syrup', 'Beverage', 'bottle', 'ml', 12.00, 'Dry storage'),
            $p('Vanilla soft-serve mix', 'Beverage', 'bag', 'l', 19.00, 'Chiller'),
            $p('Cola syrup bag-in-box', 'Beverage', 'box', 'l', 45.00, 'Back room'),
            $p('Ground coffee beans', 'Beverage', 'kg', 'g', 38.00, 'Dry storage'),
            $p('Orange juice concentrate', 'Beverage', 'can', 'ml', 15.00, 'Chiller'),
            $p('Paper napkin 1-ply', 'Supplies', 'case', 'pcs', 22.00, 'Dry storage'),
            $p('Carry-out bag kraft', 'Supplies', 'case', 'pcs', 18.00, 'Dry storage'),
        ];
    }
}

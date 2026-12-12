<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\CatalogItem;
use App\Models\InventoryItem;
use App\Models\InventoryLot;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Plan;
use App\Models\Recipe;
use App\Models\RecipeLine;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Seeds tenant + owner user + menu/inventory for order–stock integration tests.
 */
final class InventoryOrderTestContext
{
    public static function seedPermissions(): void
    {
        (new PermissionSeeder)->run();
    }

    /**
     * Active subscription so EnforceSubscription middleware allows mutations (orders, cancel).
     */
    public static function ensureActiveSubscription(Tenant $tenant): void
    {
        $plan = Plan::create([
            'name' => 'Test Plan',
            'slug' => 'test-plan-'.substr((string) Str::uuid(), 0, 12),
            'price_monthly' => '0.00',
            'price_yearly' => '0.00',
            'currency' => 'SGD',
            'trial_days' => 0,
            'max_branches' => 50,
            'max_users' => 500,
            'is_active' => 1,
            'sort_order' => 0,
        ]);

        Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
        ]);

        Cache::forget("subscription_status:{$tenant->id}");
    }

    /**
     * @return array{
     *   tenant: Tenant,
     *   branch: Branch,
     *   user: User,
     *   roleOwner: Role,
     * }
     */
    public static function createTenantOwnerWithBranch(): array
    {
        $suffix = substr((string) Str::uuid(), 0, 8);

        Config::set('pos.default_tax_rate', 0);

        $tenant = Tenant::create([
            'name' => 'Inv Test '.$suffix,
            'slug' => 'inv-test-'.$suffix,
            'subdomain' => 'invtest'.$suffix,
            'email' => 'inv-'.$suffix.'@example.com',
            'country' => 'SG',
            'timezone' => 'Asia/Singapore',
            'currency' => 'SGD',
            'is_active' => true,
        ]);

        $roleOwner = Role::create([
            'tenant_id' => $tenant->id,
            'name' => 'owner',
            'display_name' => 'Owner',
            'is_system' => true,
        ]);

        $branch = Branch::create([
            'tenant_id' => $tenant->id,
            'name' => 'Main',
            'address' => '1 St',
            'city' => 'Singapore',
            'country' => 'SG',
            'timezone' => 'Asia/Singapore',
            'currency' => 'SGD',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'role_id' => $roleOwner->id,
            'is_active' => true,
        ]);

        self::ensureActiveSubscription($tenant);

        (new SyncRolePermissionsSeeder)->run();
        $user->clearPermissionCache();

        return [
            'tenant' => $tenant,
            'branch' => $branch,
            'user' => $user,
            'roleOwner' => $roleOwner,
        ];
    }

    /**
     * @return array{
     *   tenant: Tenant,
     *   branch: Branch,
     *   user: User,
     *   roleOwner: Role,
     * }
     */
    public static function bootstrap(): array
    {
        self::seedPermissions();

        return self::createTenantOwnerWithBranch();
    }

    public static function createMenuCategory(Tenant $tenant, Branch $branch, string $name = 'Food'): MenuCategory
    {
        return MenuCategory::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'name' => $name,
            'description' => null,
            'sort_order' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function createMenuItem(
        Tenant $tenant,
        Branch $branch,
        MenuCategory $category,
        string $name,
        string $price = '10.00',
        array $overrides = []
    ): MenuItem {
        return MenuItem::create(array_merge([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'category_id' => $category->id,
            'name' => $name,
            'description' => null,
            'base_price' => $price,
            'image_path' => null,
            'sku' => null,
            'is_active' => true,
            'is_out_of_stock' => false,
            'available_from' => null,
            'available_until' => null,
            'available_days' => null,
            'sort_order' => 0,
        ], $overrides));
    }

    public static function createCatalogItem(Tenant $tenant, string $name, string $itemType = 'raw_ingredient'): CatalogItem
    {
        return CatalogItem::create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'sku' => null,
            'item_type' => $itemType,
            'category' => null,
            'is_global' => false,
        ]);
    }

    /**
     * Direct sellable stock: InventoryItem linked to menu_item_id, optional catalog link.
     */
    public static function createInventoryWithLot(
        Tenant $tenant,
        Branch $branch,
        MenuItem $menuItem,
        float $quantity,
        ?CatalogItem $catalogItem = null
    ): InventoryItem {
        $row = [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'menu_item_id' => $menuItem->id,
            'catalog_item_id' => $catalogItem?->id,
            'quantity' => $quantity,
            'unit' => 'ea',
            'low_stock_threshold' => null,
            'reorder_point' => null,
        ];

        $inv = InventoryItem::create($row);

        InventoryLot::create([
            'inventory_item_id' => $inv->id,
            'batch_number' => 'B-TEST',
            'quantity' => $quantity,
            'received_at' => now(),
            'is_active' => true,
        ]);

        return $inv;
    }

    /**
     * Ingredient-only row (no menu link) for BOM deductions.
     */
    public static function createIngredientInventory(
        Tenant $tenant,
        Branch $branch,
        CatalogItem $catalog,
        float $quantity
    ): InventoryItem {
        $inv = InventoryItem::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'menu_item_id' => null,
            'catalog_item_id' => $catalog->id,
            'quantity' => $quantity,
            'unit' => 'ea',
            'low_stock_threshold' => null,
            'reorder_point' => null,
        ]);

        InventoryLot::create([
            'inventory_item_id' => $inv->id,
            'batch_number' => 'B-ING',
            'quantity' => $quantity,
            'received_at' => now(),
            'is_active' => true,
        ]);

        return $inv;
    }

    /**
     * Menu recipe: one menu item consumes catalog ingredient(s).
     */
    public static function attachMenuRecipe(
        Tenant $tenant,
        MenuItem $menuItem,
        CatalogItem $ingredientCatalog,
        float $qtyPerYield,
        string $yieldQty = '1'
    ): Recipe {
        $recipe = Recipe::create([
            'tenant_id' => $tenant->id,
            'catalog_item_id' => null,
            'menu_item_id' => $menuItem->id,
            'yield_qty' => $yieldQty,
            'yield_unit' => 'portion',
            'instructions' => null,
        ]);

        RecipeLine::create([
            'recipe_id' => $recipe->id,
            'catalog_item_id' => $ingredientCatalog->id,
            'quantity' => $qtyPerYield,
            'unit' => 'ea',
            'wastage_pct' => 0,
            'sort_order' => 0,
        ]);

        return $recipe;
    }

    /**
     * @param  array<int, array{menu_item_id: string, quantity: int, variant_id?: ?string, modifier_ids?: array<int, string>}>  $lines
     * @return array<string, float> inventory_item_id => quantity required
     */
    public static function demandForLines(string $branchId, array $lines): array
    {
        $demands = [];
        $svc = app(InventoryService::class);
        foreach ($lines as $line) {
            $svc->accumulateDemandsForMenuPortion(
                $branchId,
                (string) $line['menu_item_id'],
                (float) $line['quantity'],
                $demands
            );
        }

        return $demands;
    }

    /**
     * @param  array<string, float>  $baseline  inventory_item_id => qty before
     * @param  array<string, float>  $demands  inventory_item_id => qty consumed (from demandForLines)
     */
    public static function assertQuantitiesAfterDemand(
        array $baseline,
        array $demands,
        float $epsilon = 0.02
    ): void {
        $ids = array_unique(array_merge(array_keys($baseline), array_keys($demands)));
        foreach ($ids as $id) {
            $b = (float) ($baseline[$id] ?? 0);
            $d = (float) ($demands[$id] ?? 0);
            $expected = round($b - $d, 3);
            $row = InventoryItem::query()->find($id);
            Assert::assertNotNull($row, "Missing InventoryItem {$id}");
            $actual = (float) $row->quantity;
            Assert::assertEqualsWithDelta(
                $expected,
                $actual,
                $epsilon,
                "InventoryItem {$id}: expected qty {$expected} (baseline {$b} - demand {$d}), got {$actual}"
            );
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, float>
     */
    public static function snapshotQuantitiesByIdList(array $ids): array
    {
        $map = [];
        foreach ($ids as $id) {
            $map[$id] = 0.0;
        }
        foreach (InventoryItem::query()->whereIn('id', $ids)->get() as $row) {
            $map[$row->id] = (float) $row->quantity;
        }

        return $map;
    }
}

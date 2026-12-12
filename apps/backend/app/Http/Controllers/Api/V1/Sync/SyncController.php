<?php

namespace App\Http\Controllers\Api\V1\Sync;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchSettings;
use App\Models\CatalogItem;
use App\Models\DailyInventorySnapshot;
use App\Models\DeliveryDiscrepancy;
use App\Models\DiscountCode;
use App\Models\InventoryItem;
use App\Models\InventoryLot;
use App\Models\KdsBumpLog;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderItemVariant;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Recipe;
use App\Models\RecipeLine;
use App\Models\RestaurantTable;
use App\Models\StockAlert;
use App\Models\StockMovement;
use App\Models\StocktakeLine;
use App\Models\StocktakeSession;
use App\Models\Supplier;
use App\Models\SyncCursor;
use App\Models\TableSession;
use App\Models\TaxGroup;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Models\User;
use App\Support\ActiveBranch;
use App\Support\OrderSerializer;
use App\Support\Validation\TenantBranchRules;
use Carbon\Carbon;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Endpoints powering the offline-first SvelteKit/Capacitor client.
 *
 *   GET  /v1/sync/health?branch_id=…
 *        Server health ping: status, server_time, menu_version, orders_count.
 *
 *   GET  /v1/sync/bootstrap?branch_id=…&device_id=…&page=1&per_page=500
 *        Full snapshot for the active branch — all 22 tables at top level.
 *        Orders are paginated; all other tables are returned in full every page.
 *
 *   GET  /v1/sync/pull?branch_id=…&device_id=…&since=…&last_sync_seq=…
 *        Incremental delta (hybrid clock + sync_seq cursor). Includes deleted_* arrays.
 *
 *   POST /v1/sync/push
 *        Batched mutations dispatched through the full middleware stack.
 */
class SyncController extends Controller
{
    private const PULL_LIMIT_PER_ENTITY = 500;

    private const PUSH_MAX_OPS = 50;

    private const BOOTSTRAP_DEFAULT_PER_PAGE = 500;

    private const BOOTSTRAP_MAX_PER_PAGE = 500;

    // ── health ────────────────────────────────────────────────────────────

    public function health(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchInput = $request->query('branch_id') ?: $request->header('X-Branch-ID');
        Validator::make(
            ['branch_id' => $branchInput],
            ['branch_id' => TenantBranchRules::branchId($user)],
        )->validate();
        $branchId = ActiveBranch::idOrAbort($user, $branchInput ? (string) $branchInput : null);
        $tenantId = (string) $user->tenant_id;

        $branch = Branch::query()->where('id', $branchId)->first();
        $menuVersion = (int) ($branch?->menu_version ?? 0);
        $ordersCount = Order::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['received', 'preparing', 'ready'])
            ->count();

        return response()->json([
            'status' => 'ok',
            'server_time' => now()->toIso8601String(),
            'branch_id' => $branchId,
            'tenant_id' => $tenantId,
            'menu_version' => $menuVersion,
            'orders_count' => $ordersCount,
            'pending_push_operations' => 0,
            'last_sync_available' => true,
            'replication_lag_ms' => 0,
        ])->header('Cache-Control', 'no-store');
    }

    // ── bootstrap ─────────────────────────────────────────────────────────

    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'branch_id' => TenantBranchRules::branchId($user),
            'device_id' => ['nullable', 'string', 'max:128'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::BOOTSTRAP_MAX_PER_PAGE],
        ]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));
        $deviceId = $this->deviceId($request);
        $tenantId = (string) $user->tenant_id;

        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(
            self::BOOTSTRAP_MAX_PER_PAGE,
            max(1, (int) $request->query('per_page', self::BOOTSTRAP_DEFAULT_PER_PAGE))
        );
        $offset = ($page - 1) * $perPage;

        $branch = Branch::query()->where('id', $branchId)->first();
        $menuVersion = (int) ($branch?->menu_version ?? 0);

        // ── Orders (paginated) ────────────────────────────────────────────
        $ordersQuery = Order::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where(function ($q) {
                $q->whereIn('status', ['received', 'preparing', 'ready'])
                    ->orWhere(function ($q2) {
                        $q2->where('status', 'served')
                            ->where('created_at', '>=', now()->subHours(6));
                    });
            })
            ->with(['items.modifiers', 'items.variants', 'payments.refunds', 'payments.receipt', 'discount', 'taxes.taxRate', 'table']);

        $totalOrders = $ordersQuery->count();
        $orders = $ordersQuery->skip($offset)->take($perPage + 1)->get();
        $hasMore = $orders->count() > $perPage;
        if ($hasMore) {
            $orders->pop();
        }

        $orderIds = $orders->pluck('id')->all();

        $orderItems = $orderIds
            ? OrderItem::query()->whereIn('order_id', $orderIds)->where('tenant_id', $tenantId)->get()
            : collect();

        $orderItemIds = $orderItems->pluck('id')->all();

        $orderItemModifiers = $orderItemIds
            ? OrderItemModifier::query()->whereIn('order_item_id', $orderItemIds)->where('tenant_id', $tenantId)->get()
            : collect();

        $orderItemVariants = $orderItemIds
            ? OrderItemVariant::query()->whereIn('order_item_id', $orderItemIds)->where('tenant_id', $tenantId)->get()
            : collect();

        $orderStatusHistory = $orderIds
            ? OrderStatusHistory::query()->whereIn('order_id', $orderIds)->where('tenant_id', $tenantId)->get()
            : collect();

        $payments = $orderIds
            ? Payment::query()->whereIn('order_id', $orderIds)->where('tenant_id', $tenantId)->get()
            : Payment::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('updated_at', '>=', now()->subHours(24))
                ->orderByDesc('updated_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

        // ── Static / semi-static tables — loaded only on page 1 ─────────────
        // Subsequent pages only paginate orders; re-fetching all static tables
        // on every page multiplies DB load by the number of order pages for no
        // benefit (the frontend's bulkPut is idempotent, but the queries are not free).

        $tenant = null;
        $branchSettings = collect();
        $tenantSettings = collect();
        $users = collect();
        $restaurantTables = collect();
        $tableSessions = collect();
        $taxRates = collect();
        $taxGroups = collect();
        $discountCodes = collect();
        $menuCategories = collect();
        $menuItems = collect();
        $menuItemVariants = collect();
        $modifierGroups = collect();
        $modifiers = collect();
        $kdsBumpLog = collect();
        $inventoryItems = collect();
        $inventoryCatalog = collect();
        $suppliers = collect();
        $purchaseOrders = collect();
        $purchaseOrderLines = collect();
        $deliveryDiscrepancies = collect();
        $inventoryLots = collect();
        $stockMovements = collect();
        $stockAlerts = collect();
        $dailySnapshots = collect();
        $recipes = collect();
        $recipeLines = collect();
        $stocktakeSessions = collect();
        $stocktakeLines = collect();

        if ($page === 1) {
            $tenant = Tenant::query()->find($tenantId);

            $branchSettings = BranchSettings::query()
                ->where('branch_id', $branchId)
                ->where('tenant_id', $tenantId)
                ->get();

            $tenantSettings = TenantSettings::query()
                ->where('tenant_id', $tenantId)
                ->get();

            $users = User::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->select(['id', 'tenant_id', 'branch_id', 'name', 'email', 'role_id', 'is_active'])
                ->with(['role:id,name'])
                ->get();

            $restaurantTables = RestaurantTable::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $tableSessions = TableSession::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('status', 'active')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $taxRates = TaxRate::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->get();

            $taxGroups = TaxGroup::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->get();

            $discountCodes = DiscountCode::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->get();

            $menuCategories = MenuCategory::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $menuItems = MenuItem::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $menuItemIds = $menuItems->pluck('id')->all();

            $menuItemVariants = $menuItemIds
                ? MenuItemVariant::query()
                    ->whereIn('menu_item_id', $menuItemIds)
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->get()
                : collect();

            $modifierGroups = ModifierGroup::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->get();

            $modifierGroupIds = $modifierGroups->pluck('id')->all();

            $modifiers = $modifierGroupIds
                ? Modifier::query()
                    ->whereIn('modifier_group_id', $modifierGroupIds)
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->get()
                : collect();

            $kdsBumpLog = KdsBumpLog::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('bumped_at', '>=', now()->subHours(24))
                ->orderByDesc('bumped_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            // ── Inventory / procurement ───────────────────────────────────────
            $inventoryItems = InventoryItem::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $inventoryItemIds = $inventoryItems->pluck('id')->all();

            $inventoryCatalog = CatalogItem::query()
                ->where('tenant_id', $tenantId)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $suppliers = Supplier::query()
                ->where('tenant_id', $tenantId)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $purchaseOrders = PurchaseOrder::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $purchaseOrderIds = $purchaseOrders->pluck('id')->all();

            $purchaseOrderLines = $purchaseOrderIds
                ? PurchaseOrderLine::query()->whereIn('purchase_order_id', $purchaseOrderIds)->get()
                : collect();

            $deliveryDiscrepancies = $purchaseOrderIds
                ? DeliveryDiscrepancy::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('purchase_order_id', $purchaseOrderIds)
                    ->limit(self::PULL_LIMIT_PER_ENTITY)
                    ->get()
                : collect();

            $inventoryLots = $inventoryItemIds
                ? InventoryLot::query()
                    ->whereIn('inventory_item_id', $inventoryItemIds)
                    ->limit(self::PULL_LIMIT_PER_ENTITY)
                    ->get()
                : collect();

            $stockMovements = StockMovement::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('created_at', '>=', now()->subDays(90))
                ->orderByDesc('created_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $stockAlerts = StockAlert::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->orderByDesc('created_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $dailySnapshots = DailyInventorySnapshot::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->orderByDesc('snapshot_date')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $recipes = Recipe::query()
                ->where('tenant_id', $tenantId)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $recipeIds = $recipes->pluck('id')->all();

            $recipeLines = $recipeIds
                ? RecipeLine::query()->whereIn('recipe_id', $recipeIds)->get()
                : collect();

            $stocktakeSessions = StocktakeSession::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get();

            $stocktakeSessionIds = $stocktakeSessions->pluck('id')->all();

            $stocktakeLines = $stocktakeSessionIds
                ? StocktakeLine::query()->whereIn('stocktake_session_id', $stocktakeSessionIds)->get()
                : collect();
        }

        $now = now();
        $cursors = [
            'orders' => $now->toIso8601String(),
            'order_items' => $now->toIso8601String(),
            'table_sessions' => $now->toIso8601String(),
            'payments' => $now->toIso8601String(),
            'kds_bump_log' => $now->toIso8601String(),
            'menu_items' => $now->toIso8601String(),
            'menu_categories' => $now->toIso8601String(),
            'tax_rates' => $now->toIso8601String(),
            'tax_groups' => $now->toIso8601String(),
            'discount_codes' => $now->toIso8601String(),
            'modifier_groups' => $now->toIso8601String(),
            'modifiers' => $now->toIso8601String(),
            'inventory_items' => $now->toIso8601String(),
            'inventory_catalog' => $now->toIso8601String(),
            'inventory_lots' => $now->toIso8601String(),
            'stock_movements' => $now->toIso8601String(),
            'stock_alerts' => $now->toIso8601String(),
            'daily_inventory_snapshots' => $now->toIso8601String(),
            'suppliers' => $now->toIso8601String(),
            'purchase_orders' => $now->toIso8601String(),
            'purchase_order_lines' => $now->toIso8601String(),
            'delivery_discrepancies' => $now->toIso8601String(),
            'recipes' => $now->toIso8601String(),
            'recipe_lines' => $now->toIso8601String(),
            'stocktake_sessions' => $now->toIso8601String(),
            'stocktake_lines' => $now->toIso8601String(),
        ];

        $this->writeCursors($tenantId, $branchId, $deviceId, $cursors);

        // Return ALL tables at the top level (no `data` wrapper) so the
        // frontend's bootstrapFullDatabase() can read chunk[table] directly.
        return response()->json([
            'device_id' => $deviceId,
            'branch_id' => $branchId,
            'tenant_id' => $tenantId,
            'menu_version' => $menuVersion,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => $hasMore,
            'total_orders' => $totalOrders,
            'cursors' => $cursors,

            // ── Identity ───────────────────────────────────────────────────
            'tenant' => $tenant?->toArray(),
            'branch' => $branch ? array_merge($branch->toArray(), ['menu_version' => $menuVersion]) : null,
            'branch_settings' => $branchSettings->pluck('value', 'key')->all(),
            'tenant_settings' => $tenantSettings->pluck('value', 'key')->all(),
            'users' => $users->map(fn ($u) => $this->serializeUser($u))->values()->all(),

            // ── Tables & sessions ──────────────────────────────────────────
            'restaurant_tables' => $restaurantTables->map(fn ($t) => $this->serializeTable($t))->values()->all(),
            'table_sessions' => $tableSessions->map(fn ($s) => $this->serializeTableSession($s))->values()->all(),

            // ── Tax & discounts ────────────────────────────────────────────
            'tax_rates' => $taxRates->map(fn ($r) => $this->serializeTaxRate($r))->values()->all(),
            'tax_groups' => $taxGroups->map(fn ($g) => $this->serializeTaxGroup($g))->values()->all(),
            'discount_codes' => $discountCodes->map(fn ($d) => $this->serializeDiscountCode($d))->values()->all(),

            // ── Menu ───────────────────────────────────────────────────────
            'menu_categories' => $menuCategories->map(fn ($c) => $this->serializeMenuCategory($c))->values()->all(),
            'menu_items' => $menuItems->map(fn ($m) => $this->serializeMenuItem($m))->values()->all(),
            'menu_item_variants' => $menuItemVariants->map(fn ($v) => $this->serializeMenuItemVariant($v))->values()->all(),
            'modifier_groups' => $modifierGroups->map(fn ($g) => $this->serializeModifierGroup($g))->values()->all(),
            'modifiers' => $modifiers->map(fn ($m) => $this->serializeModifier($m))->values()->all(),

            // ── Orders (paginated) ─────────────────────────────────────────
            'orders' => $orders->map(fn (Order $o) => OrderSerializer::toArray($o))->values()->all(),
            'order_items' => $orderItems->map(fn ($i) => $this->serializeOrderItem($i))->values()->all(),
            'order_item_modifiers' => $orderItemModifiers->map(fn ($m) => $this->serializeOrderItemModifier($m))->values()->all(),
            'order_item_variants' => $orderItemVariants->map(fn ($v) => $this->serializeOrderItemVariant($v))->values()->all(),
            'order_status_history' => $orderStatusHistory->map(fn ($h) => $this->serializeOrderStatusHistory($h))->values()->all(),
            'payments' => $payments->map(fn ($p) => $this->serializePayment($p))->values()->all(),
            'kds_bump_log' => $kdsBumpLog->map(fn ($k) => $this->serializeKdsBump($k))->values()->all(),

            // ── Inventory / procurement ─────────────────────────────────────
            'inventory_items' => $inventoryItems->map(fn ($r) => $this->serializeInventoryItem($r))->values()->all(),
            'inventory_catalog' => $inventoryCatalog->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'inventory_lots' => $inventoryLots->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'stock_movements' => $stockMovements->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'stock_alerts' => $stockAlerts->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'daily_inventory_snapshots' => $dailySnapshots->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'suppliers' => $suppliers->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'purchase_orders' => $purchaseOrders->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'purchase_order_lines' => $purchaseOrderLines->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'delivery_discrepancies' => $deliveryDiscrepancies->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'recipes' => $recipes->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'recipe_lines' => $recipeLines->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'stocktake_sessions' => $stocktakeSessions->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
            'stocktake_lines' => $stocktakeLines->map(fn ($r) => $this->modelToSyncArray($r))->values()->all(),
        ])->header('Cache-Control', 'no-store');
    }

    // ── pull ──────────────────────────────────────────────────────────────

    public function pull(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'branch_id' => TenantBranchRules::branchId($user),
            'device_id' => ['nullable', 'string', 'max:128'],
            'since' => ['nullable', 'date'],
            'last_sync_seq' => ['nullable', 'integer', 'min:0', 'max:9223372036854775807'],
        ]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));
        $deviceId = $this->deviceId($request);
        $tenantId = (string) $user->tenant_id;

        $sinceParam = (string) $request->query('since', '');
        $since = $sinceParam !== '' ? Carbon::parse($sinceParam) : now()->subDay();
        $lastSyncSeq = $request->query('last_sync_seq') !== null
            ? (int) $request->query('last_sync_seq')
            : null;

        $until = now();
        $branch = Branch::query()->where('id', $branchId)->first();
        $menuVersion = (int) ($branch?->menu_version ?? 0);

        $hasSyncSeq = Schema::hasColumn('orders', 'sync_seq');

        $deltas = [
            'orders' => $this->pullEntityHybrid(
                Order::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($o) => OrderSerializer::toArray($o),
                ['items.modifiers', 'items.variants', 'payments.refunds', 'payments.receipt', 'discount', 'taxes.taxRate', 'table']
            ),
            'order_items' => $this->pullEntityHybrid(
                OrderItem::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($i) => $this->serializeOrderItem($i)
            ),
            'table_sessions' => $this->pullEntityHybrid(
                TableSession::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($s) => $this->serializeTableSession($s)
            ),
            'payments' => $this->pullEntityHybrid(
                Payment::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($p) => $this->serializePayment($p)
            ),
            'kds_bump_log' => $this->pullEntityHybrid(
                KdsBumpLog::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($k) => $this->serializeKdsBump($k)
            ),
            'menu_items' => $this->pullEntityHybrid(
                MenuItem::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($m) => $this->serializeMenuItem($m)
            ),
            'menu_categories' => $this->pullEntityHybrid(
                MenuCategory::class, $tenantId, $branchId, $since, $until, $lastSyncSeq, $hasSyncSeq,
                fn ($c) => $this->serializeMenuCategory($c)
            ),
            // Semi-static tables — queried by updated_at only (no sync_seq)
            'menu_item_variants' => $this->pullByUpdatedAt(
                MenuItemVariant::class, $tenantId, $branchId, $since, $until,
                fn ($v) => $this->serializeMenuItemVariant($v)
            ),
            'modifier_groups' => $this->pullByUpdatedAt(
                ModifierGroup::class, $tenantId, $branchId, $since, $until,
                fn ($g) => $this->serializeModifierGroup($g)
            ),
            'modifiers' => $this->pullByUpdatedAt(
                Modifier::class, $tenantId, $branchId, $since, $until,
                fn ($m) => $this->serializeModifier($m)
            ),
            'tax_rates' => $this->pullByUpdatedAt(
                TaxRate::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->serializeTaxRate($r)
            ),
            'discount_codes' => $this->pullByUpdatedAt(
                DiscountCode::class, $tenantId, $branchId, $since, $until,
                fn ($d) => $this->serializeDiscountCode($d)
            ),
            // Inventory / procurement (no sync_seq on these tables — updated_at / created_at only)
            'inventory_items' => $this->pullByUpdatedAt(
                InventoryItem::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->serializeInventoryItem($r)
            ),
            'inventory_catalog' => $this->pullByUpdatedAtTenant(
                CatalogItem::class, $tenantId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'suppliers' => $this->pullByUpdatedAtTenant(
                Supplier::class, $tenantId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'purchase_orders' => $this->pullByUpdatedAt(
                PurchaseOrder::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'stocktake_sessions' => $this->pullByUpdatedAt(
                StocktakeSession::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'daily_inventory_snapshots' => $this->pullByUpdatedAt(
                DailyInventorySnapshot::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'recipes' => $this->pullByUpdatedAtTenant(
                Recipe::class, $tenantId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'purchase_order_lines' => PurchaseOrderLine::query()
                ->whereHas('purchaseOrder', function ($q) use ($tenantId, $branchId) {
                    $q->where('tenant_id', $tenantId)->where('branch_id', $branchId);
                })
                ->where('updated_at', '>=', $since)
                ->where('updated_at', '<=', $until)
                ->orderBy('updated_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get()
                ->map(fn ($r) => $this->modelToSyncArray($r))
                ->values()
                ->all(),
            'delivery_discrepancies' => DeliveryDiscrepancy::query()
                ->where('tenant_id', $tenantId)
                ->whereHas('purchaseOrder', function ($q) use ($branchId) {
                    $q->where('branch_id', $branchId);
                })
                ->where('updated_at', '>=', $since)
                ->where('updated_at', '<=', $until)
                ->orderBy('updated_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get()
                ->map(fn ($r) => $this->modelToSyncArray($r))
                ->values()
                ->all(),
            'inventory_lots' => InventoryLot::query()
                ->whereHas('inventoryItem', function ($q) use ($tenantId, $branchId) {
                    $q->where('tenant_id', $tenantId)->where('branch_id', $branchId);
                })
                ->where('updated_at', '>=', $since)
                ->where('updated_at', '<=', $until)
                ->orderBy('updated_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get()
                ->map(fn ($r) => $this->modelToSyncArray($r))
                ->values()
                ->all(),
            'recipe_lines' => RecipeLine::query()
                ->whereHas('recipe', function ($q) use ($tenantId) {
                    $q->where('tenant_id', $tenantId);
                })
                ->where('updated_at', '>=', $since)
                ->where('updated_at', '<=', $until)
                ->orderBy('updated_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get()
                ->map(fn ($r) => $this->modelToSyncArray($r))
                ->values()
                ->all(),
            'stocktake_lines' => StocktakeLine::query()
                ->whereHas('session', function ($q) use ($tenantId, $branchId) {
                    $q->where('tenant_id', $tenantId)->where('branch_id', $branchId);
                })
                ->where('updated_at', '>=', $since)
                ->where('updated_at', '<=', $until)
                ->orderBy('updated_at')
                ->limit(self::PULL_LIMIT_PER_ENTITY)
                ->get()
                ->map(fn ($r) => $this->modelToSyncArray($r))
                ->values()
                ->all(),
            'stock_movements' => $this->pullByCreatedAt(
                StockMovement::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
            'stock_alerts' => $this->pullByCreatedAt(
                StockAlert::class, $tenantId, $branchId, $since, $until,
                fn ($r) => $this->modelToSyncArray($r)
            ),
        ];

        // Deleted IDs — client must remove these from Dexie to avoid serving stale data.
        $deletedOrders = $this->pullDeletedIds(Order::class, $tenantId, $branchId, $since, $until);
        $deletedMenuItems = $this->pullDeletedIds(MenuItem::class, $tenantId, $branchId, $since, $until);
        $deletedCategories = $this->pullDeletedIds(MenuCategory::class, $tenantId, $branchId, $since, $until);
        $deletedInventoryCatalog = $this->pullDeletedIdsTenant(CatalogItem::class, $tenantId, $since, $until);
        $deletedSuppliers = $this->pullDeletedIdsTenant(Supplier::class, $tenantId, $since, $until);

        // New high-watermark sync_seq for each syncable entity.
        $newSyncSeqs = [];
        if ($hasSyncSeq) {
            foreach (['orders', 'order_items', 'table_sessions', 'payments', 'kds_bump_log', 'menu_items', 'menu_categories'] as $entity) {
                $modelClass = $this->entityModelClass($entity);
                if ($modelClass) {
                    $max = $modelClass::query()
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $branchId)
                        ->where('updated_at', '<=', $until)
                        ->max('sync_seq');
                    $newSyncSeqs[$entity] = (int) ($max ?? 0);
                }
            }
        }

        $cursors = array_fill_keys(array_keys($deltas), $until->toIso8601String());
        $this->writeCursors($tenantId, $branchId, $deviceId, $cursors);

        return response()->json([
            'device_id' => $deviceId,
            'since' => $since->toIso8601String(),
            'until' => $until->toIso8601String(),
            'menu_version' => $menuVersion,
            'deltas' => $deltas,
            'cursors' => $cursors,
            'sync_seqs' => $newSyncSeqs,
            'deleted_orders' => $deletedOrders,
            'deleted_menu_items' => $deletedMenuItems,
            'deleted_menu_categories' => $deletedCategories,
            'deleted_inventory_catalog' => $deletedInventoryCatalog,
            'deleted_suppliers' => $deletedSuppliers,
        ])->header('Cache-Control', 'no-store');
    }

    // ── push ──────────────────────────────────────────────────────────────

    public function push(Request $request): JsonResponse
    {
        $request->validate([
            'ops' => 'required|array|min:1|max:'.self::PUSH_MAX_OPS,
            'ops.*.op_id' => 'required|string|max:128',
            'ops.*.method' => 'required|string|in:POST,PATCH,PUT,DELETE',
            'ops.*.path' => 'required|string|max:255',
            'ops.*.body' => 'nullable|array',
            'ops.*.expected_version' => 'nullable|integer|min:0',
        ]);

        /** @var Kernel $kernel */
        $kernel = app(Kernel::class);
        $results = [];

        foreach ($request->input('ops') as $op) {
            try {
                $sub = $this->buildSubRequest($request, $op);
                $resp = $kernel->handle($sub);
                $results[] = [
                    'op_id' => (string) $op['op_id'],
                    'status' => $resp->getStatusCode(),
                    'body' => $this->decodeBody($resp),
                ];
                $kernel->terminate($sub, $resp);
            } catch (Throwable $e) {
                $results[] = [
                    'op_id' => (string) $op['op_id'],
                    'status' => 500,
                    'body' => [
                        'message' => $e->getMessage(),
                        'error_code' => 'push_dispatch_failed',
                    ],
                ];
            }
        }

        return response()->json(['results' => $results]);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function deviceId(Request $request): string
    {
        $value = (string) ($request->query('device_id') ?? $request->input('device_id') ?? $request->header('X-Device-ID') ?? '');
        $value = trim($value);
        if ($value === '') {
            $value = substr(hash('sha256', (string) $request->bearerToken().'|'.(string) $request->userAgent()), 0, 32);
        }

        return substr($value, 0, 64);
    }

    /**
     * Pull delta with hybrid cursor: updated_at window OR sync_seq advance.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  callable(TModel):array<string,mixed>  $serializer
     * @param  array<int,string>  $with
     * @return array<int, array<string,mixed>>
     */
    private function pullEntityHybrid(
        string $modelClass,
        string $tenantId,
        string $branchId,
        Carbon $since,
        Carbon $until,
        ?int $lastSyncSeq,
        bool $hasSyncSeq,
        callable $serializer,
        array $with = []
    ): array {
        /** @var Builder $q */
        $q = $modelClass::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('updated_at', '<=', $until)
            ->orderBy('updated_at')
            ->limit(self::PULL_LIMIT_PER_ENTITY);

        if ($hasSyncSeq && $lastSyncSeq !== null) {
            $q->where(function ($sub) use ($since, $lastSyncSeq) {
                $sub->where('updated_at', '>=', $since)
                    ->orWhere('sync_seq', '>', $lastSyncSeq);
            });
        } else {
            $q->where('updated_at', '>=', $since);
        }

        if (! empty($with)) {
            $q->with($with);
        }

        return $q->get()->map($serializer)->values()->all();
    }

    /**
     * Pull semi-static entities that don't have sync_seq — updated_at only.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  callable(TModel):array<string,mixed>  $serializer
     * @return array<int, array<string,mixed>>
     */
    private function pullByUpdatedAt(
        string $modelClass,
        string $tenantId,
        string $branchId,
        Carbon $since,
        Carbon $until,
        callable $serializer
    ): array {
        return $modelClass::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('updated_at', '>=', $since)
            ->where('updated_at', '<=', $until)
            ->orderBy('updated_at')
            ->limit(self::PULL_LIMIT_PER_ENTITY)
            ->get()
            ->map($serializer)
            ->values()
            ->all();
    }

    /**
     * Tenant-scoped pull (no branch_id column on model).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  callable(TModel):array<string,mixed>  $serializer
     * @return array<int, array<string,mixed>>
     */
    private function pullByUpdatedAtTenant(
        string $modelClass,
        string $tenantId,
        Carbon $since,
        Carbon $until,
        callable $serializer
    ): array {
        return $modelClass::query()
            ->where('tenant_id', $tenantId)
            ->where('updated_at', '>=', $since)
            ->where('updated_at', '<=', $until)
            ->orderBy('updated_at')
            ->limit(self::PULL_LIMIT_PER_ENTITY)
            ->get()
            ->map($serializer)
            ->values()
            ->all();
    }

    /**
     * Movement-style rows that only advance on created_at (no updated_at / sync_seq).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  callable(TModel):array<string,mixed>  $serializer
     * @return array<int, array<string,mixed>>
     */
    private function pullByCreatedAt(
        string $modelClass,
        string $tenantId,
        string $branchId,
        Carbon $since,
        Carbon $until,
        callable $serializer
    ): array {
        return $modelClass::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('created_at', '>=', $since)
            ->where('created_at', '<=', $until)
            ->orderBy('created_at')
            ->limit(self::PULL_LIMIT_PER_ENTITY)
            ->get()
            ->map($serializer)
            ->values()
            ->all();
    }

    /**
     * Collect IDs of soft-deleted rows for tenant-global models (no branch_id).
     *
     * @param  class-string<Model>  $modelClass
     * @return array<int, string>
     */
    private function pullDeletedIdsTenant(
        string $modelClass,
        string $tenantId,
        Carbon $since,
        Carbon $until
    ): array {
        if (! in_array(SoftDeletes::class, class_uses_recursive($modelClass))) {
            return [];
        }

        return $modelClass::withTrashed()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '>=', $since)
            ->where('deleted_at', '<=', $until)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function modelToSyncArray(Model $model): array
    {
        $decoded = json_decode($model->toJson(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeInventoryItem(InventoryItem $item): array
    {
        $a = $this->modelToSyncArray($item);
        $a['display_name'] = $item->display_name;

        return $a;
    }

    /**
     * Collect IDs of soft-deleted rows so the client can purge them from Dexie.
     *
     * @param  class-string<Model>  $modelClass
     * @return array<int, string>
     */
    private function pullDeletedIds(
        string $modelClass,
        string $tenantId,
        string $branchId,
        Carbon $since,
        Carbon $until
    ): array {
        if (! in_array(SoftDeletes::class, class_uses_recursive($modelClass))) {
            return [];
        }

        return $modelClass::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '>=', $since)
            ->where('deleted_at', '<=', $until)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    private function writeCursors(
        string $tenantId,
        string $branchId,
        string $deviceId,
        array $cursors
    ): void {
        try {
            DB::transaction(function () use ($tenantId, $branchId, $deviceId, $cursors) {
                foreach ($cursors as $entity => $iso) {
                    SyncCursor::query()->updateOrCreate(
                        [
                            'tenant_id' => $tenantId,
                            'branch_id' => $branchId,
                            'device_id' => $deviceId,
                            'entity' => $entity,
                        ],
                        [
                            'last_pulled_at' => Carbon::parse($iso),
                            'last_version' => 0,
                        ],
                    );
                }
            });
        } catch (Throwable $e) {
            \Log::warning('SyncController: cursor write failed', ['error' => $e->getMessage()]);
        }
    }

    private function buildSubRequest(Request $parent, array $op): Request
    {
        $path = (string) $op['path'];
        $uri = '/'.ltrim($path, '/');
        if (! str_starts_with($uri, '/api/')) {
            $uri = '/api'.$uri;
        }

        $method = strtoupper((string) $op['method']);
        $body = is_array($op['body'] ?? null) ? $op['body'] : [];

        if (isset($op['expected_version'])) {
            $body['expected_version'] = (int) $op['expected_version'];
        }

        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Idempotency-Key' => (string) $op['op_id'],
            'X-Pushed-Op' => '1',
        ];
        if ($auth = $parent->headers->get('Authorization')) {
            $headers['Authorization'] = $auth;
        }
        if ($branch = $parent->headers->get('X-Branch-ID')) {
            $headers['X-Branch-ID'] = $branch;
        }
        if ($parent->hasHeader('X-Device-ID')) {
            $headers['X-Device-ID'] = $parent->header('X-Device-ID');
        }

        $serverParams = [];
        foreach ($headers as $key => $value) {
            $serverParams['HTTP_'.strtoupper(str_replace('-', '_', $key))] = $value;
        }
        $serverParams['CONTENT_TYPE'] = 'application/json';
        $serverParams['REQUEST_METHOD'] = $method;

        $sub = Request::create($uri, $method, [], [], [], $serverParams, json_encode($body, JSON_UNESCAPED_UNICODE));
        $sub->setJson(new InputBag($body));
        // Server-side flag — cannot be forged by external clients.
        // Used by the 'api' and 'api-write' named rate limiters to skip counting
        // these internal ops against the user's per-minute quota.
        $sub->attributes->set('sync_push_sub', true);

        return $sub;
    }

    private function decodeBody(Response $response): mixed
    {
        $raw = (string) $response->getContent();
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return $decoded === null ? $raw : $decoded;
    }

    /** @return class-string<Model>|null */
    private function entityModelClass(string $entity): ?string
    {
        return match ($entity) {
            'orders' => Order::class,
            'order_items' => OrderItem::class,
            'table_sessions' => TableSession::class,
            'payments' => Payment::class,
            'kds_bump_log' => KdsBumpLog::class,
            'menu_items' => MenuItem::class,
            'menu_categories' => MenuCategory::class,
            default => null,
        };
    }

    // ── serializers ───────────────────────────────────────────────────────

    private function serializeUser(User $u): array
    {
        return [
            'id' => $u->id,
            'tenant_id' => $u->tenant_id,
            'branch_id' => $u->branch_id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role?->name ?? '',
            'is_active' => (bool) $u->is_active,
        ];
    }

    private function serializeOrderItem(OrderItem $i): array
    {
        return [
            'id' => $i->id,
            'order_id' => $i->order_id,
            'tenant_id' => $i->tenant_id,
            'branch_id' => $i->branch_id,
            'menu_item_id' => $i->menu_item_id,
            'name' => $i->name,
            'unit_price' => $i->unit_price,
            'quantity' => $i->quantity,
            'line_total' => $i->line_total,
            'status' => $i->status,
            'note' => $i->note ?? null,
            'version' => (int) ($i->version ?? 0),
            'sync_seq' => (int) ($i->sync_seq ?? 0),
            'created_at' => $i->created_at?->toIso8601String(),
            'updated_at' => $i->updated_at?->toIso8601String(),
        ];
    }

    private function serializeOrderItemModifier(OrderItemModifier $m): array
    {
        return [
            'id' => $m->id,
            'order_item_id' => $m->order_item_id,
            'tenant_id' => $m->tenant_id,
            'modifier_id' => $m->modifier_id,
            'name' => $m->name,
            'price_adjustment' => $m->price_adjustment,
        ];
    }

    private function serializeOrderItemVariant(OrderItemVariant $v): array
    {
        return [
            'id' => $v->id,
            'order_item_id' => $v->order_item_id,
            'tenant_id' => $v->tenant_id,
            'variant_id' => $v->variant_id ?? null,
            'name' => $v->name,
            'price' => $v->price,
        ];
    }

    private function serializeOrderStatusHistory(OrderStatusHistory $h): array
    {
        return [
            'id' => $h->id,
            'order_id' => $h->order_id,
            'tenant_id' => $h->tenant_id,
            'from_status' => $h->from_status,
            'to_status' => $h->to_status,
            'reason' => $h->reason ?? null,
            'changed_by' => $h->changed_by ?? null,
            'created_at' => $h->created_at?->toIso8601String(),
        ];
    }

    private function serializeMenuCategory(MenuCategory $c): array
    {
        return [
            'id' => $c->id,
            'tenant_id' => $c->tenant_id,
            'branch_id' => $c->branch_id,
            'name' => $c->name,
            'sort_order' => (int) ($c->sort_order ?? 0),
            'is_active' => (bool) $c->is_active,
            'version' => (int) ($c->version ?? 0),
            'sync_seq' => (int) ($c->sync_seq ?? 0),
            'created_at' => $c->created_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    private function serializeTableSession(TableSession $s): array
    {
        return [
            'id' => $s->id,
            'tenant_id' => $s->tenant_id,
            'branch_id' => $s->branch_id,
            'table_id' => $s->table_id,
            'qr_code_id' => $s->qr_code_id,
            'menu_version_id' => $s->menu_version_id,
            // token intentionally omitted — only needed for QR scan flow (online-only);
            // storing it in IndexedDB would expose it to same-origin JS.
            'status' => $s->status,
            'opened_at' => $s->opened_at?->toIso8601String(),
            'closed_at' => $s->closed_at?->toIso8601String(),
            'expires_at' => $s->expires_at?->toIso8601String(),
            'seat_timer_started_at' => $s->seat_timer_started_at?->toIso8601String(),
            'seat_timer_deadline_at' => $s->seat_timer_deadline_at?->toIso8601String(),
            'version' => (int) ($s->version ?? 0),
            'sync_seq' => (int) ($s->sync_seq ?? 0),
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    private function serializeTable(RestaurantTable $t): array
    {
        return [
            'id' => $t->id,
            'tenant_id' => $t->tenant_id,
            'branch_id' => $t->branch_id,
            'name' => $t->name,
            'capacity' => $t->capacity,
            'is_active' => (bool) $t->is_active,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    private function serializeMenuItem(MenuItem $m): array
    {
        return [
            'id' => $m->id,
            'tenant_id' => $m->tenant_id,
            'branch_id' => $m->branch_id,
            'category_id' => $m->category_id ?? null,
            'name' => $m->name,
            'description' => $m->description ?? null,
            'base_price' => $m->base_price,
            'is_active' => (bool) $m->is_active,
            'is_out_of_stock' => (bool) ($m->is_out_of_stock ?? false),
            'prep_station' => $m->prep_station ?? null,
            'tax_rate_id' => $m->tax_rate_id ?? null,
            'tax_group_id' => $m->tax_group_id ?? null,
            'image_path' => $m->image_path ?? null,
            'version' => (int) ($m->version ?? 0),
            'sync_seq' => (int) ($m->sync_seq ?? 0),
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    private function serializeMenuItemVariant(MenuItemVariant $v): array
    {
        return [
            'id' => $v->id,
            'tenant_id' => $v->tenant_id,
            'branch_id' => $v->branch_id,
            'menu_item_id' => $v->menu_item_id,
            'name' => $v->name,
            'price' => $v->price,
            'price_adjustment' => $v->price_adjustment,
            'is_active' => (bool) $v->is_active,
            'sort_order' => (int) ($v->sort_order ?? 0),
            'created_at' => $v->created_at?->toIso8601String(),
            'updated_at' => $v->updated_at?->toIso8601String(),
        ];
    }

    private function serializeModifierGroup(ModifierGroup $g): array
    {
        return [
            'id' => $g->id,
            'tenant_id' => $g->tenant_id,
            'branch_id' => $g->branch_id,
            'name' => $g->name,
            'is_required' => (bool) $g->is_required,
            'min_selections' => (int) ($g->min_selections ?? 0),
            'max_selections' => (int) ($g->max_selections ?? 0),
            'sort_order' => (int) ($g->sort_order ?? 0),
            'created_at' => $g->created_at?->toIso8601String(),
            'updated_at' => $g->updated_at?->toIso8601String(),
        ];
    }

    private function serializeModifier(Modifier $m): array
    {
        return [
            'id' => $m->id,
            'tenant_id' => $m->tenant_id,
            'branch_id' => $m->branch_id,
            'modifier_group_id' => $m->modifier_group_id,
            'name' => $m->name,
            'price_adjustment' => $m->price_adjustment,
            'is_active' => (bool) $m->is_active,
            'sort_order' => (int) ($m->sort_order ?? 0),
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    private function serializeTaxRate(TaxRate $r): array
    {
        return [
            'id' => $r->id,
            'tenant_id' => $r->tenant_id,
            'branch_id' => $r->branch_id,
            'name' => $r->name,
            'rate' => $r->rate,
            'type' => $r->type,
            'category' => $r->category ?? null,
            'application' => $r->application,
            'is_active' => (bool) $r->is_active,
            'sort_order' => (int) ($r->sort_order ?? 0),
            'created_at' => $r->created_at?->toIso8601String(),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    private function serializeTaxGroup(TaxGroup $g): array
    {
        return [
            'id' => $g->id,
            'tenant_id' => $g->tenant_id,
            'branch_id' => $g->branch_id,
            'name' => $g->name,
            'created_at' => $g->created_at?->toIso8601String(),
            'updated_at' => $g->updated_at?->toIso8601String(),
        ];
    }

    private function serializeDiscountCode(DiscountCode $d): array
    {
        return [
            'id' => $d->id,
            'tenant_id' => $d->tenant_id,
            'branch_id' => $d->branch_id,
            'code' => $d->code,
            'type' => $d->type,
            'value' => $d->value,
            'min_order_amount' => $d->min_order_amount,
            'max_uses' => $d->max_uses,
            'uses_count' => $d->uses_count,
            'is_active' => (bool) $d->is_active,
            'valid_from' => $d->valid_from?->toIso8601String(),
            'valid_until' => $d->valid_until?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
            'updated_at' => $d->updated_at?->toIso8601String(),
        ];
    }

    private function serializePayment(Payment $p): array
    {
        $confirmationStatus = match ($p->status) {
            'paid', 'partially_refunded', 'refunded' => 'confirmed',
            'pending' => 'pending_confirmation',
            'failed' => 'failed',
            default => 'pending_confirmation',
        };

        return [
            'id' => $p->id,
            'order_id' => $p->order_id,
            'tenant_id' => $p->tenant_id,
            'branch_id' => $p->branch_id ?? null,
            'method' => $p->method,
            'status' => $p->status,
            'confirmation_status' => $confirmationStatus,
            'amount' => $p->amount,
            'currency' => $p->currency,
            'stripe_payment_intent_id' => $p->stripe_payment_intent_id,
            'idempotency_key' => $p->idempotency_key,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'version' => (int) ($p->version ?? 0),
            'sync_seq' => (int) ($p->sync_seq ?? 0),
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    private function serializeKdsBump(KdsBumpLog $k): array
    {
        return [
            'id' => $k->id,
            'order_id' => $k->order_id,
            'tenant_id' => $k->tenant_id,
            'branch_id' => $k->branch_id,
            'bumped_by' => $k->bumped_by,
            'bumped_at' => $k->bumped_at?->toIso8601String(),
            'version' => (int) ($k->version ?? 0),
            'sync_seq' => (int) ($k->sync_seq ?? 0),
            'updated_at' => $k->updated_at?->toIso8601String(),
        ];
    }
}

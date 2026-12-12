<?php

use App\Events\OrderLifecycleUpdated;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\UserSecurityState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

/**
 * @return TestResponse
 */
function postOrder(array $items, ?string $idempotencyKey = null)
{
    $key = $idempotencyKey ?? (string) Str::uuid();

    return test()->postJson('/api/v1/orders', [
        'type' => 'dine_in',
        'idempotency_key' => $key,
        'items' => $items,
    ]);
}

test('direct menu_item inventory link deducts stock matching demand oracle', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $burger = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Tracked Burger', '12.00');
    $inv = InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $burger, 100.0);

    $baseline = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    $lines = [['menu_item_id' => $burger->id, 'quantity' => 3]];
    $demands = InventoryOrderTestContext::demandForLines($branch->id, $lines);

    Sanctum::actingAs($user);
    $res = postOrder($lines);
    $res->assertCreated();

    InventoryOrderTestContext::assertQuantitiesAfterDemand($baseline, $demands);
    Event::assertDispatched(OrderLifecycleUpdated::class);
});

test('menu recipe deducts ingredient stock matching demand oracle', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $beefCatalog = InventoryOrderTestContext::createCatalogItem($tenant, 'Beef');
    $ingInv = InventoryOrderTestContext::createIngredientInventory($tenant, $branch, $beefCatalog, 500.0);

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $combo = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Beef Combo', '15.00');
    InventoryOrderTestContext::attachMenuRecipe($tenant, $combo, $beefCatalog, 2.0, '1');

    $baseline = InventoryOrderTestContext::snapshotQuantitiesByIdList([$ingInv->id]);
    $lines = [['menu_item_id' => $combo->id, 'quantity' => 4]];
    $demands = InventoryOrderTestContext::demandForLines($branch->id, $lines);

    Sanctum::actingAs($user);
    postOrder($lines)->assertCreated();

    InventoryOrderTestContext::assertQuantitiesAfterDemand($baseline, $demands);
});

test('untracked menu item does not change tracked inventory quantities', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $tracked = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Stocked Item', '5.00');
    $inv = InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $tracked, 50.0);

    $water = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Plain Water', '0.00');

    $before = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);

    Sanctum::actingAs($user);
    postOrder([
        ['menu_item_id' => $water->id, 'quantity' => 2],
    ])->assertCreated();

    $after = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    test()->assertEqualsWithDelta($before[$inv->id], $after[$inv->id], 0.02);
});

test('repeated orders accumulate deductions matching cumulative demand', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $item = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Repeat Burger', '8.00');
    $inv = InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $item, 500.0);

    $lines = [['menu_item_id' => $item->id, 'quantity' => 1]];
    $perOrderDemand = InventoryOrderTestContext::demandForLines($branch->id, $lines);
    // Stay under Route::post orders throttle (30/min) when other tests share the limiter bucket.
    $iterations = 12;

    $cumulative = [];
    foreach ($perOrderDemand as $id => $q) {
        $cumulative[$id] = round($q * $iterations, 3);
    }

    Sanctum::actingAs($user);
    for ($i = 0; $i < $iterations; $i++) {
        postOrder($lines)->assertCreated();
    }

    InventoryOrderTestContext::assertQuantitiesAfterDemand(
        [$inv->id => 500.0],
        $cumulative
    );
});

test('idempotent order replay does not double-deduct inventory', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $item = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Idem Burger', '9.00');
    InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $item, 100.0);

    $key = (string) Str::uuid();
    $lines = [['menu_item_id' => $item->id, 'quantity' => 2]];

    Sanctum::actingAs($user);
    $r1 = postOrder($lines, $key);
    $r1->assertCreated();

    $invRow = InventoryItem::where('branch_id', $branch->id)->where('menu_item_id', $item->id)->first();
    $qtyAfterFirst = (float) $invRow->quantity;

    $r2 = postOrder($lines, $key);
    // Idempotent replay returns the cached 201 body from IdempotencyMiddleware.
    $r2->assertCreated();
    expect($r2->json('data.id'))->toBe($r1->json('data.id'));

    $invRow->refresh();
    expect((float) $invRow->quantity)->toBe($qtyAfterFirst);
});

test('cancel received order restores inventory to baseline', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $item = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Cancel Burger', '11.00');
    $inv = InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $item, 80.0);

    $baseline = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    $lines = [['menu_item_id' => $item->id, 'quantity' => 2]];

    Sanctum::actingAs($user);
    $create = postOrder($lines);
    $create->assertCreated();
    $orderId = $create->json('data.id');
    $pin = '123456';
    UserSecurityState::updateOrCreate(
        ['user_id' => $user->id],
        [
            'failed_login_attempts' => 0,
            'pin_hash' => Hash::make($pin),
            'pin_must_change' => false,
            'pin_failed_attempts' => 0,
        ],
    );

    test()->postJson("/api/v1/orders/{$orderId}/cancel", [
        'reason' => 'Test cancel',
        'pin' => $pin,
        'mark_as_wasted' => false,
    ])->assertOk();

    $after = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    expect($after[$inv->id])->toBe($baseline[$inv->id]);
});

test('cancel with mark_as_wasted keeps deduction and reclassifies movements as waste', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $item = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Waste Burger', '11.00');
    $inv = InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $item, 80.0);

    $baseline = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    $lines = [['menu_item_id' => $item->id, 'quantity' => 2]];

    Sanctum::actingAs($user);
    $create = postOrder($lines);
    $create->assertCreated();
    $orderId = $create->json('data.id');

    $afterDeduction = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    expect($afterDeduction[$inv->id])->not->toBe($baseline[$inv->id]);

    $pin = '123456';
    UserSecurityState::updateOrCreate(
        ['user_id' => $user->id],
        [
            'failed_login_attempts' => 0,
            'pin_hash' => Hash::make($pin),
            'pin_must_change' => false,
            'pin_failed_attempts' => 0,
        ],
    );

    test()->postJson("/api/v1/orders/{$orderId}/cancel", [
        'reason' => 'Test waste cancel',
        'pin' => $pin,
        'mark_as_wasted' => true,
    ])->assertOk();

    $afterCancel = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    expect($afterCancel[$inv->id])->toBe($afterDeduction[$inv->id]);

    expect(
        StockMovement::withoutGlobalScope('tenant')
            ->where('branch_id', $branch->id)
            ->where('reference_type', 'orders')
            ->where('reference_id', $orderId)
            ->where('type', 'sale')
            ->count(),
    )->toBe(0);

    expect(
        StockMovement::withoutGlobalScope('tenant')
            ->where('branch_id', $branch->id)
            ->where('reference_type', 'orders')
            ->where('reference_id', $orderId)
            ->where('type', 'waste')
            ->count(),
    )->toBeGreaterThan(0);
});

test('insufficient stock returns 422 and does not change quantities', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = InventoryOrderTestContext::bootstrap();
    $tenant = $ctx['tenant'];
    $branch = $ctx['branch'];
    $user = $ctx['user'];

    $cat = InventoryOrderTestContext::createMenuCategory($tenant, $branch);
    $item = InventoryOrderTestContext::createMenuItem($tenant, $branch, $cat, 'Low Stock Burger', '10.00');
    $inv = InventoryOrderTestContext::createInventoryWithLot($tenant, $branch, $item, 2.0);

    $before = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);

    Sanctum::actingAs($user);
    $res = postOrder([
        ['menu_item_id' => $item->id, 'quantity' => 10],
    ]);
    $res->assertUnprocessable();

    $after = InventoryOrderTestContext::snapshotQuantitiesByIdList([$inv->id]);
    test()->assertEqualsWithDelta($before[$inv->id], $after[$inv->id], 0.02);
});

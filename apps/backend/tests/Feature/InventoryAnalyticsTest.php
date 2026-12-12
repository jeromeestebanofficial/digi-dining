<?php

use App\Models\InventoryItem;
use App\Models\InventoryLot;
use App\Models\PurchaseOrder;
use App\Models\StocktakeSession;
use App\Models\StocktakeLine;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function analyticsContext(): array
{
    return InventoryOrderTestContext::bootstrap();
}

function createReceivedPo(array $ctx, float $cost = 100.0): PurchaseOrder
{
    $catalog = InventoryOrderTestContext::createCatalogItem($ctx['tenant'], 'Test Item');

    $po = PurchaseOrder::create([
        'id'            => (string) Str::uuid(),
        'tenant_id'     => $ctx['tenant']->id,
        'branch_id'     => $ctx['branch']->id,
        'status'        => 'received',
        'received_date' => now()->toDateString(),
        'total_amount'  => $cost,
    ]);

    \Illuminate\Support\Facades\DB::table('purchase_order_lines')->insert([
        'id'                => (string) Str::uuid(),
        'purchase_order_id' => $po->id,
        'catalog_item_id'   => $catalog->id,
        'quantity'          => 10,
        'unit'              => 'kg',
        'unit_cost'         => $cost / 10,
        'total_cost'        => $cost,
        'received_qty'      => 10,
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);

    return $po;
}

function makeAnalyticsParams(array $ctx, array $extra = []): array
{
    return array_merge([
        'branch_id' => $ctx['branch']->id,
        'from'      => now()->subDays(7)->toDateString(),
        'to'        => now()->toDateString(),
    ], $extra);
}

// ---------------------------------------------------------------------------
// Analytics endpoint
// ---------------------------------------------------------------------------

test('analytics returns correct JSON shape', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    createReceivedPo($ctx, 200.0);

    $res = test()->getJson('/api/v1/inventory/analytics?'.http_build_query(makeAnalyticsParams($ctx)));

    $res->assertOk()
        ->assertJsonStructure([
            'data' => [
                'summary' => [
                    'cogs', 'cogs_po', 'cogs_stocktake', 'turnover', 'variance_dollars',
                    'period' => ['from', 'to'],
                ],
                'byCategoryDate' => [
                    'cogs'             => ['labels', 'datasets'],
                    'variance_dollars' => ['labels', 'datasets'],
                ],
            ],
        ]);
});

test('analytics COGS reflects received PO lines in range', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    createReceivedPo($ctx, 500.0);

    $res = test()->getJson('/api/v1/inventory/analytics?'.http_build_query(makeAnalyticsParams($ctx)));

    $res->assertOk();
    $cogs = $res->json('data.summary.cogs');
    expect($cogs)->toBeGreaterThanOrEqual(500.0);
});

test('analytics COGS adds stocktake value variance for approved sessions', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    createReceivedPo($ctx, 100.0);

    $catalog = InventoryOrderTestContext::createCatalogItem($ctx['tenant'], 'Adj Item');
    $invItem = InventoryItem::create([
        'id'         => (string) Str::uuid(),
        'tenant_id'  => $ctx['tenant']->id,
        'branch_id'  => $ctx['branch']->id,
        'catalog_item_id' => $catalog->id,
        'quantity'   => 10,
        'unit'       => 'kg',
    ]);

    $session = StocktakeSession::create([
        'id'          => (string) Str::uuid(),
        'tenant_id'   => $ctx['tenant']->id,
        'branch_id'   => $ctx['branch']->id,
        'user_id'     => $ctx['user']->id,
        'status'      => 'approved',
        'mode'        => 'guided',
        'approved_at' => now(),
    ]);

    StocktakeLine::create([
        'id'                   => (string) Str::uuid(),
        'stocktake_session_id' => $session->id,
        'inventory_item_id'    => $invItem->id,
        'counted'              => 8,
        'system_qty_snapshot'  => 10,
        'unit_cost_snapshot'   => 5.0,
        'value_variance'       => -10.0, // 2 kg short × $5
    ]);

    $res = test()->getJson('/api/v1/inventory/analytics?'.http_build_query(makeAnalyticsParams($ctx)));

    $res->assertOk();
    // Net COGS = 100 (PO) + (-10) (shrinkage adj) = 90
    expect($res->json('data.summary.cogs'))->toEqual(90.0);
    expect($res->json('data.summary.cogs_stocktake'))->toEqual(-10.0);
});

test('analytics granularity week groups labels to week starts', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    createReceivedPo($ctx, 50.0);

    $params = makeAnalyticsParams($ctx, [
        'from'        => now()->subDays(14)->toDateString(),
        'granularity' => 'week',
    ]);

    $res = test()->getJson('/api/v1/inventory/analytics?'.http_build_query($params));
    $res->assertOk();

    $labels = $res->json('data.byCategoryDate.cogs.labels');
    foreach ($labels as $label) {
        // Each label should be a Monday (week start in Carbon)
        expect(\Carbon\Carbon::parse($label)->dayOfWeek)->toEqual(\Carbon\Carbon::MONDAY);
    }
});

test('analytics requires branch_id from, and to parameters', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    test()->getJson('/api/v1/inventory/analytics')->assertUnprocessable();
    test()->getJson('/api/v1/inventory/analytics?branch_id='.$ctx['branch']->id)->assertUnprocessable();
    test()->getJson('/api/v1/inventory/analytics?branch_id='.$ctx['branch']->id.'&from=2026-01-01')->assertUnprocessable();
});

test('analytics rejects access to a different tenant branch', function () {
    $ctx1 = analyticsContext();
    $ctx2 = analyticsContext();
    Sanctum::actingAs($ctx1['user']);

    // branch_id exists but belongs to ctx2's tenant, so Rule::exists(...where tenant_id) fails → 422
    $params = [
        'branch_id' => $ctx2['branch']->id,
        'from'      => now()->subDays(7)->toDateString(),
        'to'        => now()->toDateString(),
    ];

    // `branch.access` middleware may return 403 before validation when `branch_id` is in query;
    // cross-tenant branch id also fails `exists` validation (422).
    $res = test()->getJson('/api/v1/inventory/analytics?'.http_build_query($params));
    expect($res->status())->toBeIn([403, 422]);
});

// ---------------------------------------------------------------------------
// Waste forecast endpoint
// ---------------------------------------------------------------------------

test('waste-forecast returns correct JSON shape', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    $res = test()->getJson('/api/v1/inventory/waste-forecast?branch_id='.$ctx['branch']->id);

    $res->assertOk()
        ->assertJsonStructure(['data']);

    expect($res->json('data'))->toBeArray();
});

test('waste-forecast identifies at-risk lots with consumption history', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    $catalog = InventoryOrderTestContext::createCatalogItem($ctx['tenant'], 'Perishable X');
    $invItem = InventoryItem::create([
        'id'              => (string) Str::uuid(),
        'tenant_id'       => $ctx['tenant']->id,
        'branch_id'       => $ctx['branch']->id,
        'catalog_item_id' => $catalog->id,
        'quantity'        => 50,
        'unit'            => 'kg',
    ]);

    // Lot expiring in 2 days with large quantity
    InventoryLot::create([
        'id'                => (string) Str::uuid(),
        'inventory_item_id' => $invItem->id,
        'quantity'          => 50,
        'received_at'       => now()->subDays(3)->toDateString(),
        'best_before_date'  => now()->addDays(2)->toDateString(),
        'is_active'         => true,
    ]);

    // Add sale movements to establish consumption rate (1 kg/day)
    for ($i = 1; $i <= 7; $i++) {
        StockMovement::create([
            'id'                => (string) Str::uuid(),
            'inventory_item_id' => $invItem->id,
            'branch_id'         => $ctx['branch']->id,
            'type'              => 'sale',
            'quantity_change'   => -1,
            'quantity_after'    => 50 - $i,
            'actor_type'        => 'system',
            'created_at'        => now()->subDays($i),
        ]);
    }

    $res = test()->getJson('/api/v1/inventory/waste-forecast?branch_id='.$ctx['branch']->id.'&lookback_days=14');

    $res->assertOk();
    $items = $res->json('data');
    expect($items)->not->toBeEmpty();

    $found = collect($items)->firstWhere('name', 'Perishable X');
    expect($found)->not->toBeNull();
    expect($found['at_risk_quantity'])->toBeGreaterThan(0);
    expect($found['suggested_po_reduction_percent'])->toBeGreaterThanOrEqual(0);
    expect($found['suggested_po_reduction_percent'])->toBeLessThanOrEqual(15);
});

test('waste-forecast returns empty when all lots expected to be consumed', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    $catalog = InventoryOrderTestContext::createCatalogItem($ctx['tenant'], 'High Turnover');
    $invItem = InventoryItem::create([
        'id'              => (string) Str::uuid(),
        'tenant_id'       => $ctx['tenant']->id,
        'branch_id'       => $ctx['branch']->id,
        'catalog_item_id' => $catalog->id,
        'quantity'        => 5,
        'unit'            => 'kg',
    ]);

    InventoryLot::create([
        'id'                => (string) Str::uuid(),
        'inventory_item_id' => $invItem->id,
        'quantity'          => 5,
        'received_at'       => now()->subDays(1)->toDateString(),
        'best_before_date'  => now()->addDays(30)->toDateString(),
        'is_active'         => true,
    ]);

    // Very high consumption: 10 kg/day → easily covers 5 kg in 30 days
    for ($i = 1; $i <= 7; $i++) {
        StockMovement::create([
            'id'                => (string) Str::uuid(),
            'inventory_item_id' => $invItem->id,
            'branch_id'         => $ctx['branch']->id,
            'type'              => 'sale',
            'quantity_change'   => -10,
            'quantity_after'    => 100,
            'actor_type'        => 'system',
            'created_at'        => now()->subDays($i),
        ]);
    }

    $res = test()->getJson('/api/v1/inventory/waste-forecast?branch_id='.$ctx['branch']->id);

    $res->assertOk();
    $items = collect($res->json('data'))->where('name', 'High Turnover');
    expect($items->isEmpty())->toBeTrue();
});

test('waste-forecast requires branch_id', function () {
    $ctx = analyticsContext();
    Sanctum::actingAs($ctx['user']);

    test()->getJson('/api/v1/inventory/waste-forecast')->assertUnprocessable();
});

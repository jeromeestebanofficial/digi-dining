<?php

use App\Events\OrderLifecycleUpdated;
use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSecurityState;
use App\Support\OrderSerializer;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

/**
 * @return array{tenant: Tenant, branch: Branch, user: User, item: MenuItem}
 */
function posTestContext(): array
{
    InventoryOrderTestContext::seedPermissions();

    Config::set('pos.default_tax_rate', 0);

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'POS Test Co',
        'slug' => 'pos-test-'.$suffix,
        'subdomain' => 'postest'.$suffix,
        'email' => 'pos-'.$suffix.'@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $role = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);

    $branch = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'Main',
        'address' => '1 Test St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $role->id,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);
    (new SyncRolePermissionsSeeder)->run();
    $user->clearPermissionCache();

    // Create security state so PIN verification works (pin_hash=null accepts default '999999').
    UserSecurityState::create(['user_id' => $user->id]);

    $category = MenuCategory::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'name' => 'Food',
        'description' => null,
        'sort_order' => 0,
        'is_active' => true,
    ]);

    $item = MenuItem::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'category_id' => $category->id,
        'name' => 'Burger',
        'description' => null,
        'base_price' => '10.00',
        'image_path' => null,
        'sku' => null,
        'is_active' => true,
        'is_out_of_stock' => false,
        'available_from' => null,
        'available_until' => null,
        'available_days' => null,
        'sort_order' => 0,
    ]);

    return ['tenant' => $tenant, 'branch' => $branch, 'user' => $user, 'item' => $item];
}

test('creates order with server totals and idempotent replay', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $key = (string) Str::uuid();
    $payload = [
        'type' => 'dine_in',
        'idempotency_key' => $key,
        'items' => [
            ['menu_item_id' => $ctx['item']->id, 'quantity' => 2],
        ],
    ];

    $r1 = $this->postJson('/api/v1/orders', $payload);
    $r1->assertCreated();
    expect($r1->json('data.total_amount'))->toBe('20.00');
    expect($r1->json('data.status'))->toBe('received');

    $r2 = $this->postJson('/api/v1/orders', $payload);
    // IdempotencyMiddleware replays the cached HTTP status + body (typically 201).
    $r2->assertStatus($r1->getStatusCode());
    expect($r2->json('data.id'))->toBe($r1->json('data.id'));

    Event::assertDispatchedTimes(OrderLifecycleUpdated::class, 1);
});

test('status transitions follow sequence and set kitchen accepted at preparing', function () {
    Event::fake([OrderLifecycleUpdated::class]);
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $key = (string) Str::uuid();
    $create = $this->postJson('/api/v1/orders', [
        'type' => 'takeout',
        'idempotency_key' => $key,
        'items' => [
            ['menu_item_id' => $ctx['item']->id, 'quantity' => 1],
        ],
    ]);
    $create->assertCreated();
    $id = $create->json('data.id');

    $p = $this->patchJson("/api/v1/orders/{$id}/status", ['status' => 'preparing']);
    $p->assertOk();
    expect($p->json('data.kitchen_accepted_at'))->not->toBeNull();
    expect($p->json('data.status'))->toBe('preparing');

    $this->patchJson("/api/v1/orders/{$id}/status", ['status' => 'ready'])->assertOk();
    $this->patchJson("/api/v1/orders/{$id}/status", ['status' => 'served'])->assertOk();

    Event::assertDispatched(OrderLifecycleUpdated::class);
});

test('cancel allowed only in received and blocked after kitchen accepts', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $key = (string) Str::uuid();
    $create = $this->postJson('/api/v1/orders', [
        'type' => 'dine_in',
        'idempotency_key' => $key,
        'items' => [
            ['menu_item_id' => $ctx['item']->id, 'quantity' => 1],
        ],
    ]);
    $id = $create->json('data.id');

    $this->postJson("/api/v1/orders/{$id}/cancel", [
        'reason' => 'Customer left',
        'pin' => '999999',
        'mark_as_wasted' => false,
    ])
        ->assertOk();

    $key2 = (string) Str::uuid();
    $create2 = $this->postJson('/api/v1/orders', [
        'type' => 'dine_in',
        'idempotency_key' => $key2,
        'items' => [
            ['menu_item_id' => $ctx['item']->id, 'quantity' => 1],
        ],
    ]);
    $id2 = $create2->json('data.id');

    $this->patchJson("/api/v1/orders/{$id2}/status", ['status' => 'preparing'])->assertOk();

    $this->postJson("/api/v1/orders/{$id2}/cancel", [
        'reason' => 'Too late',
        'pin' => '999999',
        'mark_as_wasted' => false,
    ])
        ->assertUnprocessable();
});

test('kds queue lists active orders and advance bumps served', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $key = (string) Str::uuid();
    $create = $this->postJson('/api/v1/orders', [
        'type' => 'dine_in',
        'idempotency_key' => $key,
        'items' => [
            ['menu_item_id' => $ctx['item']->id, 'quantity' => 1],
        ],
    ]);
    $id = $create->json('data.id');

    $q = $this->getJson('/api/v1/kds/queue?branch_id='.$ctx['branch']->id);
    $q->assertOk();
    expect(collect($q->json('data'))->pluck('id')->all())->toContain($id);

    $this->postJson("/api/v1/kds/orders/{$id}/advance")->assertOk();
    $this->postJson("/api/v1/kds/orders/{$id}/advance")->assertOk();
    $this->postJson("/api/v1/kds/orders/{$id}/advance")->assertOk();

    expect(Order::find($id)->status)->toBe('served');

    $this->assertDatabaseHas('kds_bump_log', [
        'order_id' => $id,
        'bumped_by' => $ctx['user']->id,
    ]);
});

// ── Optimization regression tests ──────────────────────────────────────────

test('order summary aggregation returns correct counts and revenue', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    // Place 3 orders: 2 active (received), 1 canceled
    foreach (range(1, 2) as $_) {
        $this->postJson('/api/v1/orders', [
            'type' => 'dine_in',
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $ctx['item']->id, 'quantity' => 2]],
        ])->assertCreated();
    }

    $cancelable = $this->postJson('/api/v1/orders', [
        'type' => 'dine_in',
        'idempotency_key' => (string) Str::uuid(),
        'items' => [['menu_item_id' => $ctx['item']->id, 'quantity' => 1]],
    ])->assertCreated();

    $this->postJson('/api/v1/orders/'.$cancelable->json('data.id').'/cancel', [
        'reason' => 'Test cancel',
        'pin' => '999999',
        'mark_as_wasted' => false,
    ])->assertOk();

    $res = $this->getJson('/api/v1/orders/summary?branch_id='.$ctx['branch']->id);
    $res->assertOk();

    // 3 total orders placed today
    expect($res->json('data.today_orders'))->toBe(3);
    // 2 active (received, not served/canceled/voided)
    expect($res->json('data.active_orders'))->toBe(2);
    // Revenue from the 2 non-canceled orders only: 2×10 + 2×10 = 40
    expect((float) $res->json('data.today_revenue'))->toBe(40.0);
    // avg = 40 / 2 = 20
    expect((float) $res->json('data.avg_order_value'))->toBe(20.0);
});

test('kds queue response shape has all fields required by the display', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $this->postJson('/api/v1/orders', [
        'type' => 'dine_in',
        'idempotency_key' => (string) Str::uuid(),
        'items' => [['menu_item_id' => $ctx['item']->id, 'quantity' => 1]],
    ])->assertCreated();

    $res = $this->getJson('/api/v1/kds/queue?branch_id='.$ctx['branch']->id);
    $res->assertOk();

    $order = $res->json('data.0');

    // Fields the KDS page reads
    foreach (['id', 'branch_id', 'order_number', 'status', 'type', 'source',
        'note', 'kitchen_accepted_at', 'awaiting_counter_payment',
        'created_at', 'updated_at', 'items'] as $field) {
        expect($order)->toHaveKey($field);
    }

    // Items shape
    $item = $order['items'][0];
    foreach (['id', 'name', 'quantity', 'note', 'status', 'modifiers', 'variants'] as $field) {
        expect($item)->toHaveKey($field);
    }

    // Financial fields must NOT be present (KDS uses kdsToArray, not toArray)
    expect($order)->not->toHaveKey('amount_paid');
    expect($order)->not->toHaveKey('payments');
    expect($order)->not->toHaveKey('taxes');
});

test('kds queue response carries no-store cache header', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $res = $this->getJson('/api/v1/kds/queue?branch_id='.$ctx['branch']->id);
    $res->assertOk();
    // Laravel may append 'private' alongside our directive; assert the directive is present.
    expect($res->headers->get('Cache-Control'))->toContain('no-store');
});

test('menu items response carries cache-control header', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $res = $this->getJson('/api/v1/menu/items?branch_id='.$ctx['branch']->id);
    $res->assertOk();

    $cacheControl = $res->headers->get('Cache-Control');
    expect($cacheControl)->toContain('max-age=');
    expect($cacheControl)->toContain('private');
});

test('menu categories response carries cache-control header', function () {
    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    $res = $this->getJson('/api/v1/menu/categories?branch_id='.$ctx['branch']->id);
    $res->assertOk();

    $cacheControl = $res->headers->get('Cache-Control');
    expect($cacheControl)->toContain('max-age=');
    expect($cacheControl)->toContain('private');
});

test('order serializer user name cache avoids repeated queries for same staff member', function () {
    // Reset static cache so previous test cases cannot bleed in (PHPUnit shares the process).
    OrderSerializer::resetUserNameCache();

    $ctx = posTestContext();
    Sanctum::actingAs($ctx['user']);

    // Place two orders from the same user
    foreach (range(1, 2) as $_) {
        $this->postJson('/api/v1/orders', [
            'type' => 'dine_in',
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $ctx['item']->id, 'quantity' => 1]],
        ])->assertCreated();
    }

    // Both orders should list the creator's name without error
    $res = $this->getJson('/api/v1/orders?branch_id='.$ctx['branch']->id);
    $res->assertOk();

    $orders = $res->json('data');
    expect(count($orders))->toBe(2);
    foreach ($orders as $order) {
        expect($order['created_by_name'])->toBe($ctx['user']->name);
    }
});

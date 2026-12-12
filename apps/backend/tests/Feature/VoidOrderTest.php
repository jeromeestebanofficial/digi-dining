<?php

use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSecurityState;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

function voidTestContext(): array
{
    InventoryOrderTestContext::seedPermissions();
    Config::set('pos.default_tax_rate', 0);

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name'      => 'Void Co '.$suffix,
        'slug'      => 'void-'.$suffix,
        'subdomain' => 'void'.$suffix,
        'email'     => 'void-'.$suffix.'@example.com',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $roleManager = Role::create([
        'tenant_id'    => $tenant->id,
        'name'         => 'manager',
        'display_name' => 'Manager',
        'is_system'    => true,
    ]);

    $roleStaff = Role::create([
        'tenant_id'    => $tenant->id,
        'name'         => 'staff',
        'display_name' => 'Staff',
        'is_system'    => true,
    ]);

    $branch = Branch::create([
        'tenant_id' => $tenant->id,
        'name'      => 'Main',
        'address'   => '1 St',
        'city'      => 'Singapore',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $manager = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id'   => $roleManager->id,
    ]);
    $managerPin = '123456';
    UserSecurityState::create([
        'user_id' => $manager->id,
        'failed_login_attempts' => 0,
        'pin_hash' => Hash::make($managerPin),
        'pin_must_change' => false,
        'pin_failed_attempts' => 0,
    ]);

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id'   => $roleStaff->id,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);
    (new SyncRolePermissionsSeeder)->run();
    $manager->clearPermissionCache();
    $staff->clearPermissionCache();

    $category = MenuCategory::create([
        'tenant_id'  => $tenant->id,
        'branch_id'  => $branch->id,
        'name'       => 'Food',
        'sort_order' => 0,
        'is_active'  => true,
    ]);

    $item = MenuItem::create([
        'tenant_id'       => $tenant->id,
        'branch_id'       => $branch->id,
        'category_id'     => $category->id,
        'name'            => 'Pizza',
        'base_price'      => '12.00',
        'is_active'       => true,
        'is_out_of_stock' => false,
        'sort_order'      => 0,
    ]);

    return [
        'tenant'  => $tenant,
        'branch'  => $branch,
        'manager' => $manager,
        'managerPin' => $managerPin,
        'staff'   => $staff,
        'item'    => $item,
    ];
}

/** Create an order in `preparing` status (kitchen accepted). */
function makePreparingOrder(array $ctx): Order
{
    $order = Order::create([
        'tenant_id'           => $ctx['tenant']->id,
        'branch_id'           => $ctx['branch']->id,
        'order_number'        => '20990101-0001',
        'type'                => 'dine_in',
        'status'              => 'preparing',
        'source'              => 'pos',
        'subtotal'            => '12.00',
        'tax_amount'          => '0.00',
        'discount_amount'     => '0.00',
        'total_amount'        => '12.00',
        'idempotency_key'     => (string) Str::uuid(),
        'kitchen_accepted_at' => now(),
        'recalculated_at'     => now(),
    ]);

    return $order;
}

// ─── Auth ────────────────────────────────────────────────────────────────────

test('staff without orders.void gets 403', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);

    Sanctum::actingAs($ctx['staff']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Test void',
        'mark_as_wasted' => false,
    ]);

    $res->assertForbidden();
});

// ─── Validation ──────────────────────────────────────────────────────────────

test('reason is required', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
    ]);

    $res->assertUnprocessable();
    expect($res->json('errors.reason'))->not->toBeEmpty();
    expect($res->json('errors.mark_as_wasted'))->not->toBeEmpty();
});

test('mark_as_wasted is required', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Missing waste flag',
        'pin'       => $ctx['managerPin'],
    ]);

    $res->assertUnprocessable();
    expect($res->json('errors.mark_as_wasted'))->not->toBeEmpty();
});

// ─── State machine ───────────────────────────────────────────────────────────

test('manager can void a preparing order', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Kitchen error',
        'pin'       => $ctx['managerPin'],
        'mark_as_wasted' => false,
    ]);

    $res->assertOk();
    expect($res->json('data.status'))->toBe('voided');
    expect(Order::find($order->id)->status)->toBe('voided');
});

test('cannot void a canceled order', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);
    $order->update(['status' => 'canceled']);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Trying to void canceled',
        'pin'       => $ctx['managerPin'],
        'mark_as_wasted' => false,
    ]);

    $res->assertUnprocessable();
});

test('cannot void an already voided order', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);
    $order->update(['status' => 'voided']);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Double void',
        'pin'       => $ctx['managerPin'],
        'mark_as_wasted' => false,
    ]);

    $res->assertUnprocessable();
});

test('cannot void a received order that has not been kitchen-accepted', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);
    $order->update(['status' => 'received', 'kitchen_accepted_at' => null]);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Should use cancel instead',
        'pin'       => $ctx['managerPin'],
        'mark_as_wasted' => false,
    ]);

    $res->assertUnprocessable();
});

// ─── History ─────────────────────────────────────────────────────────────────

test('void writes status history row with reason', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);

    Sanctum::actingAs($ctx['manager']);

    $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'History check',
        'pin'       => $ctx['managerPin'],
        'mark_as_wasted' => false,
    ])->assertOk();

    $history = OrderStatusHistory::where('order_id', $order->id)
        ->where('to_status', 'voided')
        ->first();

    expect($history)->not->toBeNull();
    expect($history->reason)->toBe('History check');
    expect($history->from_status)->toBe('preparing');
    expect($history->changed_by)->toBe($ctx['manager']->id);
});

// ─── Payment guard ────────────────────────────────────────────────────────────

test('void is blocked when order has a paid payment', function () {
    $ctx = voidTestContext();
    $order = makePreparingOrder($ctx);

    // Insert a paid payment record directly
    \Illuminate\Support\Facades\DB::table('payments')->insert([
        'id'               => (string) Str::uuid(),
        'tenant_id'        => $ctx['tenant']->id,
        'branch_id'        => $ctx['branch']->id,
        'order_id'         => $order->id,
        'idempotency_key'  => 'void-test-'.(string) Str::uuid(),
        'receipt_sent'     => 0,
        'method'           => 'cash',
        'status'           => 'paid',
        'amount'           => '12.00',
        'currency'         => 'SGD',
        'paid_at'          => now(),
        'created_at'       => now(),
        'updated_at'       => now(),
    ]);

    Sanctum::actingAs($ctx['manager']);

    $res = $this->postJson("/api/v1/orders/{$order->id}/void", [
        'branch_id' => $ctx['branch']->id,
        'reason'    => 'Trying to void paid order',
        'pin'       => $ctx['managerPin'],
        'mark_as_wasted' => false,
    ]);

    $res->assertUnprocessable();
    expect($res->json('errors.order.0'))->toContain('refund');
});

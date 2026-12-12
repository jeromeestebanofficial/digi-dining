<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\QrCode;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeGuestFeedbackContext(): array
{
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'Tenant '.$suffix,
        'slug' => 'tenant-'.$suffix,
        'subdomain' => 'tenant'.$suffix,
        'email' => 'tenant-'.$suffix.'@example.com',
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
        'name' => 'Main Branch',
        'address' => '1 Main St',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $role->id,
    ]);

    $table = RestaurantTable::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'name' => 'Table 7',
        'capacity' => 4,
        'is_active' => true,
    ]);

    $qrToken = (string) Str::uuid();
    QrCode::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'table_id' => $table->id,
        'token' => $qrToken,
        'is_active' => true,
        'generated_by' => $staff->id,
        'expires_at' => now()->addHour(),
    ]);

    $order = Order::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'table_id' => $table->id,
        'session_id' => null,
        'created_by' => null,
        'order_number' => 'ORD-FB-01',
        'type' => 'dine_in',
        'status' => 'served',
        'source' => 'qr_customer',
        'subtotal' => 12.00,
        'tax_amount' => 0.00,
        'discount_amount' => 0.00,
        'total_amount' => 12.00,
        'idempotency_key' => (string) Str::uuid(),
        'awaiting_counter_payment' => false,
    ]);

    return [$tenant, $branch, $table, $qrToken, $order];
}

test('guest feedback is saved to database for served order', function () {
    [$tenant, $branch, $table, $qrToken, $order] = makeGuestFeedbackContext();

    $res = test()->postJson("/api/v1/storefront/{$tenant->subdomain}/orders/{$order->id}/feedback", [
        'qr_token' => $qrToken,
        'table_id' => $table->id,
        'rating' => 5,
        'comment' => 'Great experience',
    ]);

    $res->assertCreated()
        ->assertJsonPath('data.order_id', $order->id)
        ->assertJsonPath('data.rating', 5);

    $this->assertDatabaseHas('order_feedback', [
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'order_id' => $order->id,
        'rating' => 5,
        'comment' => 'Great experience',
    ]);
});

test('guest feedback cannot be submitted twice for same order', function () {
    [$tenant, $branch, $table, $qrToken, $order] = makeGuestFeedbackContext();

    test()->postJson("/api/v1/storefront/{$tenant->subdomain}/orders/{$order->id}/feedback", [
        'qr_token' => $qrToken,
        'table_id' => $table->id,
        'rating' => 4,
        'comment' => 'Nice',
    ])->assertCreated();

    $second = test()->postJson("/api/v1/storefront/{$tenant->subdomain}/orders/{$order->id}/feedback", [
        'qr_token' => $qrToken,
        'table_id' => $table->id,
        'rating' => 5,
        'comment' => 'Second submit',
    ]);

    $second->assertStatus(422)
        ->assertJsonPath('errors.rating.0', 'Feedback for this order was already submitted.');

    $this->assertDatabaseCount('order_feedback', 1);
});

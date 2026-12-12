<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Payment;
use App\Models\QrCode;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\BranchSubdomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('guest card payment intent initializes on tenant storefront with branch_subdomain query', function () {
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

    $branchA = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'North Branch',
        'address' => '1 North St',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $branchB = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'South Branch',
        'address' => '2 South St',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branchB->id,
        'role_id' => $role->id,
    ]);

    $table = RestaurantTable::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branchB->id,
        'name' => 'Table 1',
        'capacity' => 4,
        'is_active' => true,
    ]);

    $qrToken = (string) Str::uuid();
    QrCode::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branchB->id,
        'table_id' => $table->id,
        'token' => $qrToken,
        'is_active' => true,
        'generated_by' => $staff->id,
        'expires_at' => now()->addHour(),
    ]);

    TenantSettings::create([
        'tenant_id' => $tenant->id,
        'key' => 'guest_payment_enable_card',
        'value' => 'true',
    ]);

    $order = Order::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branchB->id,
        'table_id' => $table->id,
        'session_id' => null,
        'created_by' => null,
        'order_number' => 'ORD-TEST-01',
        'type' => 'dine_in',
        'status' => 'received',
        'source' => 'qr_customer',
        'subtotal' => 10.00,
        'tax_amount' => 0.00,
        'discount_amount' => 0.00,
        'total_amount' => 10.00,
        'idempotency_key' => (string) Str::uuid(),
        'awaiting_counter_payment' => true,
    ]);

    $mockPayment = Payment::make([
        'id' => (string) Str::uuid(),
        'tenant_id' => $tenant->id,
        'branch_id' => $branchB->id,
        'order_id' => $order->id,
        'method' => 'stripe',
        'status' => 'pending',
        'amount' => 10.00,
        'currency' => 'sgd',
        'idempotency_key' => (string) Str::uuid(),
        'receipt_sent' => false,
    ]);

    $paymentService = \Mockery::mock(PaymentService::class);
    $paymentService
        ->shouldReceive('createOrderPaymentIntent')
        ->once()
        ->withArgs(function (Order $passedOrder, string $idemKey) use ($order): bool {
            return $passedOrder->id === $order->id && Str::isUuid($idemKey);
        })
        ->andReturn($mockPayment);
    $paymentService
        ->shouldReceive('getPaymentIntentClientSecret')
        ->once()
        ->with($mockPayment)
        ->andReturn('pi_test_secret');
    app()->instance(PaymentService::class, $paymentService);

    // Sanity check: resolver needs explicit branch_subdomain on tenant-level path when tenant has multiple branches.
    $resWithoutBranch = test()->postJson("/api/v1/storefront/{$tenant->subdomain}/orders/{$order->id}/payment-intent", [
        'qr_token' => $qrToken,
        'table_id' => $table->id,
        'idempotency_key' => (string) Str::uuid(),
    ]);
    $resWithoutBranch->assertNotFound();

    $branchSubdomain = BranchSubdomain::fromBranch($branchB);
    expect($branchSubdomain)->not->toBe(BranchSubdomain::fromBranch($branchA));

    $res = test()->postJson(
        "/api/v1/storefront/{$tenant->subdomain}/orders/{$order->id}/payment-intent?branch_subdomain={$branchSubdomain}",
        [
            'qr_token' => $qrToken,
            'table_id' => $table->id,
            'idempotency_key' => (string) Str::uuid(),
        ]
    );

    $res->assertCreated()
        ->assertJsonPath('payment_id', $mockPayment->id)
        ->assertJsonPath('client_secret', 'pi_test_secret');
});

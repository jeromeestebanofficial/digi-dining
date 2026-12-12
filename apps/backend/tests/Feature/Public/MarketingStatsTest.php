<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('public marketing stats returns aggregates without auth', function () {
    $t = Tenant::create([
        'name' => 'R'.substr((string) Str::uuid(), 0, 6),
        'slug' => 'r-'.substr((string) Str::uuid(), 0, 6),
        'subdomain' => 's'.substr((string) Str::uuid(), 0, 6),
        'email' => 't@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $branch = Branch::create([
        'id' => (string) Str::uuid(),
        'tenant_id' => $t->id,
        'name' => 'Main',
        'address' => '1 St',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    Order::create([
        'id' => (string) Str::uuid(),
        'tenant_id' => $t->id,
        'branch_id' => $branch->id,
        'order_number' => 'TEST-001',
        'type' => 'dine_in',
        'status' => 'received',
        'source' => 'pos',
        'subtotal' => '10.00',
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'total_amount' => '10.00',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $res = $this->getJson('/api/v1/public/marketing-stats');

    $res->assertOk()
        ->assertJsonPath('data.restaurants_count', 1)
        ->assertJsonPath('data.orders_count', 1)
        ->assertJsonStructure([
            'data' => [
                'restaurants_count',
                'orders_count',
                'avg_rating',
                'feedback_count',
            ],
        ]);
});

<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

test('sync health accepts active branch via X-Branch-ID when user has no branch_id', function () {
    (new PermissionSeeder)->run();

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'Sync Health '.$suffix,
        'slug' => 'sync-health-'.$suffix,
        'subdomain' => 'synctest'.$suffix,
        'email' => 'sync-'.$suffix.'@example.com',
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
        'address' => '1 St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $owner = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => null,
        'role_id' => $role->id,
        'is_active' => true,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);
    (new SyncRolePermissionsSeeder)->run();
    $owner->clearPermissionCache();

    Sanctum::actingAs($owner);

    $res = $this->getJson('/api/v1/sync/health', [
        'Accept' => 'application/json',
        'X-Branch-ID' => $branch->id,
    ]);

    $res->assertOk();
    expect($res->json('branch_id'))->toBe($branch->id);
});

test('sync bootstrap serializes user role as string name', function () {
    $ctx = InventoryOrderTestContext::bootstrap();

    Sanctum::actingAs($ctx['user']);

    $res = $this->getJson('/api/v1/sync/bootstrap?branch_id='.$ctx['branch']->id.'&device_id=test-sync-device');

    $res->assertOk();
    $users = $res->json('users');
    expect($users)->not->toBeEmpty();
    expect($users[0]['role'])->toBe('owner');
});

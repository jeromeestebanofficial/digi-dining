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

uses(RefreshDatabase::class);

test('public storefront slug is globally unique and resolves correct tenant per slug', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenantA = Tenant::create([
        'name'      => 'TA ' . $suffix,
        'slug'      => 'ta-' . $suffix,
        'subdomain' => 'ta' . $suffix,
        'email'     => 'ta-' . $suffix . '@example.com',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $tenantB = Tenant::create([
        'name'      => 'TB ' . $suffix,
        'slug'      => 'tb-' . $suffix,
        'subdomain' => 'tb' . $suffix,
        'email'     => 'tb-' . $suffix . '@example.com',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $branchA = Branch::create([
        'tenant_id' => $tenantA->id,
        'name'      => 'Same Name Cafe',
        'address'   => '1',
        'city'      => 'SG',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $branchB = Branch::create([
        'tenant_id' => $tenantB->id,
        'name'      => 'Same Name Cafe',
        'address'   => '2',
        'city'      => 'SG',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $slugA = $branchA->fresh()->storefront_slug;
    $slugB = $branchB->fresh()->storefront_slug;
    expect($slugA)->not->toBe($slugB);

    $resA = test()->getJson('/api/v1/storefront/' . rawurlencode($slugA));
    $resA->assertOk()->assertJsonPath('tenant.subdomain', $tenantA->subdomain);

    $resB = test()->getJson('/api/v1/storefront/' . rawurlencode($slugB));
    $resB->assertOk()->assertJsonPath('tenant.subdomain', $tenantB->subdomain);
});

test('manager cannot fetch another branch by id', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name'      => 'T ' . $suffix,
        'slug'      => 't-' . $suffix,
        'subdomain' => 't' . $suffix,
        'email'     => 't-' . $suffix . '@example.com',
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

    $branch1 = Branch::create([
        'tenant_id' => $tenant->id,
        'name'      => 'North',
        'address'   => '1',
        'city'      => 'SG',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $branch2 = Branch::create([
        'tenant_id' => $tenant->id,
        'name'      => 'South',
        'address'   => '2',
        'city'      => 'SG',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    test()->seed(PermissionSeeder::class);
    test()->seed(SyncRolePermissionsSeeder::class);

    $manager = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch1->id,
        'role_id'   => $roleManager->id,
    ]);

    Sanctum::actingAs($manager);

    test()->getJson('/api/v1/branches/' . $branch2->id)->assertForbidden();
});

test('manager cannot deactivate staff on another branch', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name'      => 'T2 ' . $suffix,
        'slug'      => 't2-' . $suffix,
        'subdomain' => 't2' . $suffix,
        'email'     => 't2-' . $suffix . '@example.com',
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

    $branch1 = Branch::create([
        'tenant_id' => $tenant->id,
        'name'      => 'B1',
        'address'   => '1',
        'city'      => 'SG',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    $branch2 = Branch::create([
        'tenant_id' => $tenant->id,
        'name'      => 'B2',
        'address'   => '2',
        'city'      => 'SG',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    test()->seed(PermissionSeeder::class);
    test()->seed(SyncRolePermissionsSeeder::class);

    $manager = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch1->id,
        'role_id'   => $roleManager->id,
    ]);

    $victim = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch2->id,
        'role_id'   => $roleStaff->id,
    ]);

    Sanctum::actingAs($manager);

    test()->patchJson('/api/v1/staff/' . $victim->id . '/deactivate')->assertForbidden();
});

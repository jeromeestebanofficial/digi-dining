<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

/**
 * @return array{tenant: Tenant, branch: Branch, owner: User, manager: User, staff: User}
 */
function permissionOverrideContext(): array
{
    InventoryOrderTestContext::seedPermissions();

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'Perm Co '.$suffix,
        'slug' => 'perm-'.$suffix,
        'subdomain' => 'perm'.$suffix,
        'email' => 'perm-'.$suffix.'@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);

    $roleOwner = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);
    $roleManager = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'manager',
        'display_name' => 'Manager',
        'is_system' => true,
    ]);
    $roleStaff = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'staff',
        'display_name' => 'Staff',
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
        'role_id' => $roleOwner->id,
    ]);
    $manager = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $roleManager->id,
    ]);
    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $roleStaff->id,
    ]);

    (new SyncRolePermissionsSeeder)->run();
    $owner->clearPermissionCache();
    $manager->clearPermissionCache();
    $staff->clearPermissionCache();

    return [
        'tenant' => $tenant,
        'branch' => $branch,
        'owner' => $owner,
        'manager' => $manager,
        'staff' => $staff,
    ];
}

test('grant override adds permission and invalidates cached resolution', function () {
    $ctx = permissionOverrideContext();
    $owner = $ctx['owner'];
    $staff = $ctx['staff'];

    // Warm cache before override to validate cache invalidation on save.
    expect($staff->hasPermission('orders.void'))->toBeFalse();

    Sanctum::actingAs($owner);
    $this->putJson("/api/v1/staff/{$staff->id}/permissions", [
        'overrides' => [
            ['name' => 'orders.void', 'granted' => true],
        ],
    ])->assertOk();

    $staff->refresh();
    expect($staff->hasPermission('orders.void'))->toBeTrue();
});

test('deny override removes inherited permission and blocks guarded route', function () {
    $ctx = permissionOverrideContext();
    $owner = $ctx['owner'];
    $manager = $ctx['manager'];

    // Manager inherits staff.view from role by default.
    expect($manager->hasPermission('staff.view'))->toBeTrue();

    Sanctum::actingAs($owner);
    $this->putJson("/api/v1/staff/{$manager->id}/permissions", [
        'overrides' => [
            ['name' => 'staff.view', 'granted' => false],
        ],
    ])->assertOk();

    $manager->refresh();
    expect($manager->hasPermission('staff.view'))->toBeFalse();

    Sanctum::actingAs($manager);
    $this->getJson('/api/v1/staff')->assertForbidden();
});

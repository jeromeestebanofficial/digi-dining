<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\SystemReport;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

function makeTenantWithUsers(): array
{
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'FB '.$suffix,
        'slug' => 'fb-'.$suffix,
        'subdomain' => 'fb'.$suffix,
        'email' => 'fb-'.$suffix.'@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $roleOwner = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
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
        'branch_id' => $branch->id,
        'role_id' => $roleOwner->id,
    ]);

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $roleStaff->id,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);

    return [$tenant, $owner, $staff];
}

test('feedback submit returns 404 when feature disabled', function () {
    $this->seed(PermissionSeeder::class);
    [$tenant, $owner] = makeTenantWithUsers();
    (new SyncRolePermissionsSeeder)->run();

    config(['features.feedback_system' => false]);

    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/feedback/reports', [
        'type' => 'bug',
        'description' => 'Something broke',
        'severity' => 'low',
        'metadata' => ['url' => 'https://example.com/x'],
    ])->assertNotFound();
});

test('feedback submit creates system_report when enabled', function () {
    $this->seed(PermissionSeeder::class);
    [$tenant, $owner] = makeTenantWithUsers();
    (new SyncRolePermissionsSeeder)->run();

    config(['features.feedback_system' => true]);

    Sanctum::actingAs($owner);

    $res = $this->postJson('/api/v1/feedback/reports', [
        'type' => 'bug',
        'description' => 'Cart total wrong',
        'severity' => 'high',
        'metadata' => ['url' => 'https://test.local/pos'],
    ]);

    $res->assertCreated()
        ->assertJsonPath('data.type', 'bug')
        ->assertJsonPath('data.severity', 'high');

    $this->assertDatabaseHas('system_reports', [
        'tenant_id' => $tenant->id,
        'user_id' => $owner->id,
        'type' => 'bug',
        'status' => SystemReport::STATUS_NEW,
    ]);
});

test('staff can submit feedback but tenant list route is removed', function () {
    $this->seed(PermissionSeeder::class);
    [, $owner, $staff] = makeTenantWithUsers();
    (new SyncRolePermissionsSeeder)->run();

    config(['features.feedback_system' => true]);

    Sanctum::actingAs($staff);

    $this->postJson('/api/v1/feedback/reports', [
        'type' => 'feedback',
        'description' => 'Nice app',
        'metadata' => [],
    ])->assertCreated();

    $this->getJson('/api/v1/feedback/reports')->assertStatus(405);
});

test('general feedback clears severity', function () {
    $this->seed(PermissionSeeder::class);
    [, $owner] = makeTenantWithUsers();
    (new SyncRolePermissionsSeeder)->run();

    config(['features.feedback_system' => true]);

    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/feedback/reports', [
        'type' => 'feedback',
        'description' => 'Love it',
    ])->assertCreated()
        ->assertJsonPath('data.severity', null);
});

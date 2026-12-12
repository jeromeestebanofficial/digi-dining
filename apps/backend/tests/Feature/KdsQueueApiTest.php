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

test('kds queue requires authentication', function () {
    $this->getJson('/api/v1/kds/queue?branch_id='.Str::uuid())
        ->assertStatus(401);
});

test('kds queue returns json data array for permitted user', function () {
    $this->seed(PermissionSeeder::class);

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'KDS API Test',
        'slug' => 'kds-api-'.$suffix,
        'subdomain' => 'kds'.$suffix,
        'email' => 'kds-'.$suffix.'@example.com',
        'country' => 'PH',
        'timezone' => 'Asia/Manila',
        'currency' => 'PHP',
        'is_active' => true,
    ]);

    Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);

    (new SyncRolePermissionsSeeder)->run();

    $role = Role::where('tenant_id', $tenant->id)->where('name', 'owner')->firstOrFail();

    $branch = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'Main',
        'address' => '1 Test St',
        'city' => 'Manila',
        'country' => 'PH',
        'timezone' => 'Asia/Manila',
        'currency' => 'PHP',
        'is_active' => true,
    ]);

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $role->id,
    ]);

    $user->clearPermissionCache();

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/kds/queue?branch_id='.$branch->id)
        ->assertOk()
        ->assertJsonStructure(['data']);
});

<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('login returns only branches belonging to the user tenant', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenantA = Tenant::create([
        'name' => 'Tenant A ' . $suffix,
        'slug' => 'tenant-a-' . $suffix,
        'subdomain' => 'tenanta' . $suffix,
        'email' => 'a-' . $suffix . '@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $tenantB = Tenant::create([
        'name' => 'Tenant B ' . $suffix,
        'slug' => 'tenant-b-' . $suffix,
        'subdomain' => 'tenantb' . $suffix,
        'email' => 'b-' . $suffix . '@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $roleOwnerA = Role::create([
        'tenant_id' => $tenantA->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);

    Role::create([
        'tenant_id' => $tenantB->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);

    $branchA = Branch::create([
        'tenant_id' => $tenantA->id,
        'name' => 'Branch A',
        'address' => '1 A St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $branchB = Branch::create([
        'tenant_id' => $tenantB->id,
        'name' => 'Branch B',
        'address' => '1 B St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $userA = User::factory()->create([
        'tenant_id' => $tenantA->id,
        'branch_id' => null,
        'role_id' => $roleOwnerA->id,
    ]);

    $res = $this->postJson('/api/v1/auth/login', [
        'email' => $userA->email,
        'password' => 'password',
    ]);

    $res->assertOk();
    $ids = collect($res->json('branches'))->pluck('id')->all();
    expect($ids)->toContain($branchA->id);
    expect($ids)->not->toContain($branchB->id);
});

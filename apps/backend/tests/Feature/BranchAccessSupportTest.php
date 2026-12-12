<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('BranchAccess allows owner any branch in tenant only', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenantA = Tenant::create([
        'name' => 'TA ' . $suffix,
        'slug' => 'ta-' . $suffix,
        'subdomain' => 'ta' . $suffix,
        'email' => 'ta-' . $suffix . '@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $tenantB = Tenant::create([
        'name' => 'TB ' . $suffix,
        'slug' => 'tb-' . $suffix,
        'subdomain' => 'tb' . $suffix,
        'email' => 'tb-' . $suffix . '@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $roleOwner = Role::create([
        'tenant_id' => $tenantA->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);

    $branchA = Branch::create([
        'tenant_id' => $tenantA->id,
        'name' => 'A',
        'address' => '1',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $branchB = Branch::create([
        'tenant_id' => $tenantB->id,
        'name' => 'B',
        'address' => '2',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $owner = User::factory()->create([
        'tenant_id' => $tenantA->id,
        'branch_id' => null,
        'role_id' => $roleOwner->id,
    ]);

    expect(BranchAccess::userMayAccessBranch($owner, $branchA->id))->toBeTrue();
    expect(BranchAccess::userMayAccessBranch($owner, $branchB->id))->toBeFalse();
});

test('BranchAccess restricts staff to assigned branch only', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'T ' . $suffix,
        'slug' => 't-' . $suffix,
        'subdomain' => 't' . $suffix,
        'email' => 't-' . $suffix . '@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $roleStaff = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'staff',
        'display_name' => 'Staff',
        'is_system' => true,
    ]);

    $branch1 = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'One',
        'address' => '1',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $branch2 = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'Two',
        'address' => '2',
        'city' => 'SG',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch1->id,
        'role_id' => $roleStaff->id,
    ]);

    expect(BranchAccess::userMayAccessBranch($staff, $branch1->id))->toBeTrue();
    expect(BranchAccess::userMayAccessBranch($staff, $branch2->id))->toBeFalse();
});

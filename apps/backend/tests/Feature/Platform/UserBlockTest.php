<?php

use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function blockAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Block Admin',
        'email'     => 'blk-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function grantUserManagePermissions(Admin $admin): void
{
    $role = AdminRole::create([
        'name' => 'User Block Tester',
        'slug' => 'user-block-tester-'.Str::lower(Str::random(8)),
    ]);
    $viewPermission = AdminPermission::firstOrCreate(
        ['key' => 'platform.users.view'],
        ['group' => 'users'],
    );
    $managePermission = AdminPermission::firstOrCreate(
        ['key' => 'platform.users.manage'],
        ['group' => 'users'],
    );
    $role->permissions()->attach([$viewPermission->id, $managePermission->id]);
    $admin->roles()->attach($role);
}

function blockTenantUser(array $userOverrides = []): User
{
    $suffix = substr((string) Str::uuid(), 0, 8);
    $tenant = Tenant::create([
        'name'      => 'Blk ' . $suffix,
        'slug'      => 'blk-' . $suffix,
        'subdomain' => 'blk' . $suffix,
        'email'     => 'own-' . $suffix . '@example.com',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);
    $role = Role::create([
        'tenant_id'    => $tenant->id,
        'name'         => 'staff',
        'display_name' => 'Staff',
        'is_system'    => false,
    ]);
    $branch = Branch::create([
        'tenant_id' => $tenant->id,
        'name'      => 'Main',
        'address'   => '1 Test St',
        'city'      => 'Singapore',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);

    return User::create(array_merge([
        'tenant_id'         => $tenant->id,
        'branch_id'         => $branch->id,
        'role_id'           => $role->id,
        'name'              => 'User ' . $suffix,
        'email'             => 'user-' . $suffix . '@example.com',
        'password'          => Hash::make('Secret!234'),
        'email_verified_at' => now(),
        'is_active'         => true,
    ], $userOverrides));
}

test('user list requires admin guard', function () {
    $user = blockTenantUser();
    $this->getJson("/api/v1/platform/tenants/{$user->tenant_id}/users")
        ->assertStatus(401);
});

test('user list returns paginated users for tenant', function () {
    $admin = blockAdmin();
    grantUserManagePermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $a = blockTenantUser();
    // Second user in same tenant
    blockTenantUser(['tenant_id' => $a->tenant_id]);
    // User from other tenant shouldn't leak
    blockTenantUser();

    $res = $this->getJson("/api/v1/platform/tenants/{$a->tenant_id}/users");
    $res->assertOk()->assertJsonStructure(['data', 'current_page', 'last_page', 'total']);

    foreach ($res->json('data') as $u) {
        expect($u['tenant_id'])->toBe($a->tenant_id);
    }
});

test('user block deactivates user, revokes tokens, writes audit', function () {
    $admin = blockAdmin();
    grantUserManagePermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $user = blockTenantUser();
    // Seed a token so we can verify revocation.
    $user->createToken('session');
    expect($user->tokens()->count())->toBe(1);

    $res = $this->patchJson(
        "/api/v1/platform/tenants/{$user->tenant_id}/users/{$user->id}/block",
        ['reason' => 'policy violation']
    );

    $res->assertOk();
    expect($res->json('user.is_active'))->toBeFalse();
    expect($res->json('tokens_revoked'))->toBe(1);
    expect($user->fresh()->is_active)->toBeFalse();
    expect($user->tokens()->count())->toBe(0);

    $audit = AuditLog::where('action', 'platform.user.blocked')
        ->where('resource_id', (string) $user->id)
        ->latest('id')
        ->first();
    expect($audit)->not->toBeNull();
    expect($audit->actor_type)->toBe('admin');
    expect($audit->actor_id)->toBe((string) $admin->id);
});

test('user block requires reason', function () {
    $admin = blockAdmin();
    grantUserManagePermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $user = blockTenantUser();

    $this->patchJson("/api/v1/platform/tenants/{$user->tenant_id}/users/{$user->id}/block", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);
});

test('user block is idempotent for already-inactive user', function () {
    $admin = blockAdmin();
    grantUserManagePermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $user = blockTenantUser(['is_active' => false]);

    $res = $this->patchJson(
        "/api/v1/platform/tenants/{$user->tenant_id}/users/{$user->id}/block",
        ['reason' => 'already blocked']
    );
    $res->assertOk();
    expect($res->json('message'))->toContain('No change');
});

test('user unblock reactivates user + audit', function () {
    $admin = blockAdmin();
    grantUserManagePermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $user = blockTenantUser(['is_active' => false]);

    $res = $this->patchJson(
        "/api/v1/platform/tenants/{$user->tenant_id}/users/{$user->id}/unblock",
        ['reason' => 'appeal approved']
    );

    $res->assertOk();
    expect($res->json('user.is_active'))->toBeTrue();
    expect($user->fresh()->is_active)->toBeTrue();

    $audit = AuditLog::where('action', 'platform.user.unblocked')
        ->where('resource_id', (string) $user->id)
        ->latest('id')
        ->first();
    expect($audit)->not->toBeNull();
    expect($audit->actor_type)->toBe('admin');
});

test('user block rejects cross-tenant access', function () {
    $admin = blockAdmin();
    grantUserManagePermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $userA = blockTenantUser();
    $userB = blockTenantUser(); // different tenant

    // Attempt to block userB using userA's tenant id
    $this->patchJson(
        "/api/v1/platform/tenants/{$userA->tenant_id}/users/{$userB->id}/block",
        ['reason' => 'should fail']
    )->assertStatus(404);
});

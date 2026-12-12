<?php

use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ImpersonationLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function impAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Imp Admin',
        'email'     => 'imp-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function grantImpersonationPermissions(Admin $admin): void
{
    $role = AdminRole::create([
        'name' => 'Impersonation Tester',
        'slug' => 'impersonation-tester-'.Str::lower(Str::random(8)),
    ]);
    $startPermission = AdminPermission::firstOrCreate(
        ['key' => 'platform.impersonation.start'],
        ['group' => 'impersonation'],
    );
    $viewPermission = AdminPermission::firstOrCreate(
        ['key' => 'platform.impersonation.view'],
        ['group' => 'impersonation'],
    );
    $role->permissions()->attach([$startPermission->id, $viewPermission->id]);
    $admin->roles()->attach($role);
}

function impTenantUser(array $userOverrides = []): User
{
    $suffix = substr((string) Str::uuid(), 0, 8);
    $tenant = Tenant::create([
        'name'      => 'Imp ' . $suffix,
        'slug'      => 'imp-' . $suffix,
        'subdomain' => 'imp' . $suffix,
        'email'     => 'own-' . $suffix . '@example.com',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ]);
    $role = Role::create([
        'tenant_id'    => $tenant->id,
        'name'         => 'owner',
        'display_name' => 'Owner',
        'is_system'    => true,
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
        'name'              => 'Target',
        'email'             => 'target-' . $suffix . '@example.com',
        'password'          => Hash::make('Secret!234'),
        'email_verified_at' => now(),
        'is_active'         => true,
    ], $userOverrides));
}

test('start impersonation requires admin guard', function () {
    $target = impTenantUser();
    $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'support investigation',
    ])->assertStatus(401);
});

test('start impersonation creates log + returns token', function () {
    $admin  = impAdmin();
    grantImpersonationPermissions($admin);
    $target = impTenantUser();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'debugging a reported bug',
    ]);

    $res->assertStatus(201)
        ->assertJsonStructure(['log' => ['id', 'admin_id', 'tenant_id', 'target_user_id'], 'token', 'expires_at', 'target']);

    expect(ImpersonationLog::where('admin_id', $admin->id)
        ->where('target_user_id', $target->id)
        ->whereNull('ended_at')->exists())->toBeTrue();

    expect(AuditLog::where('action', 'platform.impersonation.started')
        ->where('actor_type', 'admin')->where('actor_id', $admin->id)->exists())->toBeTrue();
});

test('start impersonation rejects inactive target', function () {
    $admin = impAdmin();
    grantImpersonationPermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $target = impTenantUser(['is_active' => false]);

    $res = $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'test',
    ]);

    $res->assertStatus(422)->assertJsonPath('error_code', 'target_inactive');
});

test('start impersonation requires reason', function () {
    $admin = impAdmin();
    grantImpersonationPermissions($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $target = impTenantUser();

    $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => '',
    ])->assertStatus(422);
});

test('start impersonation closes stale open logs by same admin', function () {
    $admin  = impAdmin();
    grantImpersonationPermissions($admin);
    $t1 = impTenantUser();
    $t2 = impTenantUser();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $this->postJson('/api/v1/platform/impersonations', ['target_user_id' => $t1->id, 'reason' => 'first'])->assertStatus(201);
    $this->postJson('/api/v1/platform/impersonations', ['target_user_id' => $t2->id, 'reason' => 'second'])->assertStatus(201);

    expect(ImpersonationLog::where('admin_id', $admin->id)->whereNull('ended_at')->count())->toBe(1);
});

test('end impersonation closes log and revokes token', function () {
    $admin  = impAdmin();
    grantImpersonationPermissions($admin);
    $target = impTenantUser();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $start = $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'audit',
    ])->assertStatus(201);

    $logId = $start->json('log.id');

    expect(DB::table('personal_access_tokens')
        ->where('tokenable_type', User::class)
        ->where('tokenable_id', $target->id)
        ->where('name', 'impersonation:' . $logId)
        ->count())->toBe(1);

    $this->postJson("/api/v1/platform/impersonations/{$logId}/end")->assertOk();

    expect(ImpersonationLog::find($logId)->ended_at)->not->toBeNull();
    expect(DB::table('personal_access_tokens')
        ->where('name', 'impersonation:' . $logId)->count())->toBe(0);

    expect(AuditLog::where('action', 'platform.impersonation.ended')->exists())->toBeTrue();
});

test('end impersonation rejects another admins log', function () {
    $a1 = impAdmin();
    $a2 = impAdmin();
    grantImpersonationPermissions($a1);
    grantImpersonationPermissions($a2);
    $target = impTenantUser();

    Sanctum::actingAs($a1, ['*'], 'admin');
    $start = $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'audit',
    ])->assertStatus(201);

    Sanctum::actingAs($a2, ['*'], 'admin');
    $this->postJson("/api/v1/platform/impersonations/{$start->json('log.id')}/end")
        ->assertStatus(404);
});

test('active impersonation returns current open log', function () {
    $admin  = impAdmin();
    grantImpersonationPermissions($admin);
    $target = impTenantUser();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'check',
    ])->assertStatus(201);

    $res = $this->getJson('/api/v1/platform/impersonations/active');
    $res->assertOk()->assertJsonPath('log.target_user_id', $target->id);
});

test('impersonation list filters by active state', function () {
    $admin  = impAdmin();
    grantImpersonationPermissions($admin);
    $target = impTenantUser();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $start = $this->postJson('/api/v1/platform/impersonations', [
        'target_user_id' => $target->id,
        'reason'         => 'list-test',
    ])->assertStatus(201);
    $this->postJson("/api/v1/platform/impersonations/{$start->json('log.id')}/end")->assertOk();

    $res = $this->getJson('/api/v1/platform/impersonations?active=0');
    $res->assertOk();
    expect(count($res->json('data')))->toBeGreaterThanOrEqual(1);
});

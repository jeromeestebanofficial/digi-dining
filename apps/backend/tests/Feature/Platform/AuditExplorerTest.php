<?php

use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function auditAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Aud Admin',
        'email'     => 'aud-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function grantAuditView(Admin $admin): void
{
    $role = AdminRole::create([
        'name' => 'Audit Tester',
        'slug' => 'audit-tester-'.Str::lower(Str::random(8)),
    ]);
    $permission = AdminPermission::firstOrCreate(
        ['key' => 'platform.audit.view'],
        ['group' => 'audit'],
    );
    $role->permissions()->attach($permission);
    $admin->roles()->attach($role);
}

function seedAudit(array $overrides = []): AuditLog
{
    return AuditLog::create(array_merge([
        'actor_type'    => 'admin',
        'actor_id'      => (string) Str::uuid(),
        'action'        => 'platform.tenant.deactivated',
        'resource_type' => 'tenants',
        'resource_id'   => (string) Str::uuid(),
        'before'        => ['is_active' => true],
        'after'         => ['is_active' => false],
        'ip_address'    => '127.0.0.1',
        'user_agent'    => 'phpunit',
        'created_at'    => now(),
    ], $overrides));
}

test('audit index requires admin guard', function () {
    $this->getJson('/api/v1/platform/audit')->assertStatus(401);
});

test('audit index returns paginated log', function () {
    $admin = auditAdmin();
    grantAuditView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    seedAudit();
    seedAudit(['action' => 'platform.tenant.activated']);

    $res = $this->getJson('/api/v1/platform/audit');
    $res->assertOk()->assertJsonStructure(['data', 'current_page', 'last_page', 'total']);
    expect(count($res->json('data')))->toBeGreaterThanOrEqual(2);
});

test('audit index filters by actor_type=admin', function () {
    $admin = auditAdmin();
    grantAuditView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    seedAudit(['actor_type' => 'admin']);
    seedAudit(['actor_type' => 'user']);

    $res = $this->getJson('/api/v1/platform/audit?actor_type=admin');
    $res->assertOk();
    foreach ($res->json('data') as $row) {
        expect($row['actor_type'])->toBe('admin');
    }
});

test('audit index filters by action prefix', function () {
    $admin = auditAdmin();
    grantAuditView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    seedAudit(['action' => 'platform.user.blocked']);
    seedAudit(['action' => 'platform.user.unblocked']);
    seedAudit(['action' => 'platform.tenant.activated']);

    $res = $this->getJson('/api/v1/platform/audit?action=platform.user');
    $res->assertOk();
    foreach ($res->json('data') as $row) {
        expect($row['action'])->toStartWith('platform.user');
    }
    expect(count($res->json('data')))->toBeGreaterThanOrEqual(2);
});

test('audit index filters by resource_type', function () {
    $admin = auditAdmin();
    grantAuditView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    seedAudit(['resource_type' => 'tenants']);
    seedAudit(['resource_type' => 'users']);

    $res = $this->getJson('/api/v1/platform/audit?resource_type=users');
    $res->assertOk();
    foreach ($res->json('data') as $row) {
        expect($row['resource_type'])->toBe('users');
    }
});

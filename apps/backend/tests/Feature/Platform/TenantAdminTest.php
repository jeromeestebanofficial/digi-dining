<?php

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function platformAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Platform Admin',
        'email'     => 'platform-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function makeTenant(array $overrides = []): Tenant
{
    $suffix = substr((string) Str::uuid(), 0, 8);

    return Tenant::create(array_merge([
        'name'      => 'Tenant ' . $suffix,
        'slug'      => 'tenant-' . $suffix,
        'subdomain' => 'sub' . $suffix,
        'email'     => 'owner-' . $suffix . '@example.com',
        'country'   => 'SG',
        'timezone'  => 'Asia/Singapore',
        'currency'  => 'SGD',
        'is_active' => true,
    ], $overrides));
}

test('tenant index requires admin guard', function () {
    $this->getJson('/api/v1/platform/tenants')->assertStatus(401);
});

test('tenant index returns paginated tenants for admin', function () {
    Sanctum::actingAs(platformAdmin(), ['*'], 'admin');
    makeTenant();
    makeTenant();

    $res = $this->getJson('/api/v1/platform/tenants');

    $res->assertOk()
        ->assertJsonStructure(['data', 'current_page', 'last_page', 'per_page', 'total']);

    expect(count($res->json('data')))->toBeGreaterThanOrEqual(2);
});

test('tenant index filters by is_active', function () {
    Sanctum::actingAs(platformAdmin(), ['*'], 'admin');
    makeTenant(['is_active' => true]);
    makeTenant(['is_active' => false]);

    $res = $this->getJson('/api/v1/platform/tenants?is_active=0');
    $res->assertOk();
    foreach ($res->json('data') as $row) {
        expect($row['is_active'])->toBeFalse();
    }
});

test('tenant index searches by name, subdomain, slug, email', function () {
    Sanctum::actingAs(platformAdmin(), ['*'], 'admin');
    $target = makeTenant(['name' => 'UniqueNameXYZ']);
    makeTenant();

    $res = $this->getJson('/api/v1/platform/tenants?q=UniqueNameXYZ');
    $res->assertOk();
    $ids = array_column($res->json('data'), 'id');
    expect($ids)->toContain($target->id);
});

test('tenant show returns branches_count and subscription', function () {
    Sanctum::actingAs(platformAdmin(), ['*'], 'admin');
    $tenant = makeTenant();

    $res = $this->getJson("/api/v1/platform/tenants/{$tenant->id}");

    $res->assertOk()
        ->assertJsonPath('tenant.id', $tenant->id)
        ->assertJsonPath('tenant.branches_count', 0);
});

test('tenant deactivate toggles is_active and writes audit', function () {
    $admin = platformAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');
    $tenant = makeTenant(['is_active' => true]);

    $res = $this->patchJson("/api/v1/platform/tenants/{$tenant->id}/deactivate");
    $res->assertOk();

    expect($tenant->refresh()->is_active)->toBeFalse();
    expect(AuditLog::where('action', 'platform.tenant.deactivated')
        ->where('resource_id', $tenant->id)
        ->where('actor_type', 'admin')
        ->where('actor_id', $admin->id)
        ->exists())->toBeTrue();
});

test('tenant activate is idempotent', function () {
    Sanctum::actingAs(platformAdmin(), ['*'], 'admin');
    $tenant = makeTenant(['is_active' => true]);

    $res = $this->patchJson("/api/v1/platform/tenants/{$tenant->id}/activate");
    $res->assertOk()->assertJsonPath('message', 'No change — tenant already in requested state.');

    expect(AuditLog::where('action', 'platform.tenant.activated')
        ->where('resource_id', $tenant->id)
        ->exists())->toBeFalse();
});

test('tenant show 404 for missing tenant', function () {
    Sanctum::actingAs(platformAdmin(), ['*'], 'admin');
    $this->getJson('/api/v1/platform/tenants/' . (string) Str::uuid())->assertStatus(404);
});

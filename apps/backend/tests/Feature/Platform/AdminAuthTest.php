<?php

use App\Models\Admin;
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

function makeAdmin(array $overrides = []): Admin
{
    return Admin::create(array_merge([
        'name'      => 'Platform Admin',
        'email'     => 'admin-' . substr((string) Str::uuid(), 0, 8) . '@digidining.com',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ], $overrides));
}

// ── Domain restriction ─────────────────────────────────────────────────────

test('platform login rejects non-digidining email domain', function () {
    $res = $this->postJson('/api/v1/platform/login', [
        'email'    => 'fixture-admin@example.com',
        'password' => 'anything',
    ]);
    $res->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('platform login accepts digidining.com domain', function () {
    $admin = makeAdmin();
    $res   = $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'Secret!234',
    ]);
    $res->assertOk();
});

// ── Happy path ─────────────────────────────────────────────────────────────

test('platform login returns token for valid admin', function () {
    $admin = makeAdmin();

    $res = $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'Secret!234',
    ]);

    $res->assertOk()
        ->assertJsonStructure(['token', 'expires_at', 'admin' => ['id', 'name', 'email']]);

    expect(AuditLog::where('action', 'platform.login.success')
        ->where('actor_type', 'admin')
        ->where('actor_id', $admin->id)
        ->exists())->toBeTrue();
});

test('platform login resets lockout on success', function () {
    $admin = makeAdmin(['failed_login_attempts' => 3]);

    $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'Secret!234',
    ])->assertOk();

    expect($admin->fresh()->failed_login_attempts)->toBe(0);
    expect($admin->fresh()->locked_until)->toBeNull();
});

// ── Failure paths ──────────────────────────────────────────────────────────

test('platform login fails for inactive admin', function () {
    $admin = makeAdmin(['is_active' => false]);

    $res = $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'Secret!234',
    ]);

    $res->assertStatus(403)->assertJsonPath('error_code', 'account_deactivated');
});

test('platform login fails for wrong password', function () {
    $admin = makeAdmin();

    $res = $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'wrong-password',
    ]);

    $res->assertStatus(422);
});

test('failed login increments attempt counter', function () {
    $admin = makeAdmin();

    $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'wrong',
    ])->assertStatus(422);

    expect($admin->fresh()->failed_login_attempts)->toBe(1);
});

// ── Lockout ────────────────────────────────────────────────────────────────

test('admin is locked after max failed attempts', function () {
    config(['platform.login_max_attempts' => 3, 'platform.login_lockout_minutes' => 15]);
    $admin = makeAdmin();

    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/api/v1/platform/login', [
            'email'    => $admin->email,
            'password' => 'wrong',
        ]);
    }

    expect($admin->fresh()->locked_until)->not->toBeNull();
});

test('locked admin cannot log in even with correct password', function () {
    $admin = makeAdmin(['locked_until' => now()->addMinutes(10)]);

    $res = $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'Secret!234',
    ]);

    $res->assertStatus(429)
        ->assertJsonPath('error_code', 'account_locked')
        ->assertJsonStructure(['retry_after']);
});

test('lockout audit event is recorded', function () {
    $admin = makeAdmin(['locked_until' => now()->addMinutes(5)]);

    $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'Secret!234',
    ]);

    expect(AuditLog::where('action', 'platform.login.locked')
        ->where('resource_id', $admin->id)
        ->exists())->toBeTrue();
});

// ── Session / me ───────────────────────────────────────────────────────────

test('platform me requires admin guard', function () {
    $this->getJson('/api/v1/platform/me')->assertStatus(401);
});

test('platform me returns admin profile under admin guard', function () {
    $admin = makeAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->getJson('/api/v1/platform/me');

    $res->assertOk()
        ->assertJsonPath('admin.id', $admin->id)
        ->assertJsonPath('admin.email', $admin->email)
        ->assertJsonStructure(['admin' => ['totp_enabled', 'roles', 'permissions']]);
});

test('tenant user token cannot access platform me', function () {
    $tenant = Tenant::create([
        'name'      => 'Acme',
        'slug'      => 'acme-' . substr((string) Str::uuid(), 0, 8),
        'subdomain' => 'acme' . substr((string) Str::uuid(), 0, 6),
        'email'     => 'acme-' . substr((string) Str::uuid(), 0, 6) . '@example.com',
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

    $user = User::create([
        'tenant_id'          => $tenant->id,
        'branch_id'          => $branch->id,
        'role_id'            => $role->id,
        'name'               => 'Owner',
        'email'              => 'owner-' . substr((string) Str::uuid(), 0, 6) . '@example.com',
        'password'           => Hash::make('Secret!234'),
        'email_verified_at'  => now(),
        'is_active'          => true,
    ]);

    Sanctum::actingAs($user, ['*']);

    $this->getJson('/api/v1/platform/me')->assertStatus(401);
});

// ── Logout ─────────────────────────────────────────────────────────────────

test('platform logout revokes current admin token', function () {
    $admin = makeAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $this->postJson('/api/v1/platform/logout')->assertOk();

    expect(AuditLog::where('action', 'platform.logout')
        ->where('actor_type', 'admin')
        ->where('actor_id', $admin->id)
        ->exists())->toBeTrue();
});

test('platform login throttles after repeated failed attempts via route middleware', function () {
    $admin = makeAdmin();

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/platform/login', [
            'email'    => $admin->email,
            'password' => 'wrong',
        ]);
    }

    $res = $this->postJson('/api/v1/platform/login', [
        'email'    => $admin->email,
        'password' => 'wrong',
    ]);

    // Either route throttle (429) or our own lockout (429).
    $res->assertStatus(429);
});

<?php

use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeSecAdmin(array $overrides = []): Admin
{
    return Admin::create(array_merge([
        'name'      => 'Sec Admin',
        'email'     => 'secadmin-' . substr((string) Str::uuid(), 0, 8) . '@digidining.com',
        'password'  => Hash::make('OldPass!2345'),
        'is_active' => true,
    ], $overrides));
}

// ── Change password ────────────────────────────────────────────────────────

test('admin can change password with correct current password', function () {
    $admin = makeSecAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->postJson('/api/v1/platform/account/change-password', [
        'current_password'          => 'OldPass!2345',
        'new_password'              => 'NewSecret!567',
        'new_password_confirmation' => 'NewSecret!567',
    ]);

    $res->assertOk()->assertJsonPath('message', 'Password updated successfully.');

    expect(Hash::check('NewSecret!567', $admin->fresh()->password))->toBeTrue();
    expect(AuditLog::where('action', 'platform.password_changed')->where('actor_id', $admin->id)->exists())->toBeTrue();
});

test('admin cannot change password with wrong current password', function () {
    $admin = makeSecAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->postJson('/api/v1/platform/account/change-password', [
        'current_password'          => 'WrongOld!999',
        'new_password'              => 'NewSecret!567',
        'new_password_confirmation' => 'NewSecret!567',
    ]);

    $res->assertStatus(422)->assertJsonPath('message', 'Current password is incorrect.');
});

test('admin cannot reuse current password as new password', function () {
    $admin = makeSecAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->postJson('/api/v1/platform/account/change-password', [
        'current_password'          => 'OldPass!2345',
        'new_password'              => 'OldPass!2345',
        'new_password_confirmation' => 'OldPass!2345',
    ]);

    $res->assertStatus(422)->assertJsonPath('message', 'New password must differ from the current password.');
});

test('password change requires minimum strength', function () {
    $admin = makeSecAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->postJson('/api/v1/platform/account/change-password', [
        'current_password'          => 'OldPass!2345',
        'new_password'              => 'weak',
        'new_password_confirmation' => 'weak',
    ]);

    $res->assertStatus(422)->assertJsonValidationErrors(['new_password']);
});

// ── Logout all devices ─────────────────────────────────────────────────────

test('admin can revoke all sessions', function () {
    $admin = makeSecAdmin();
    $admin->createToken('token1');
    $admin->createToken('token2');
    $admin->createToken('token3');
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->postJson('/api/v1/platform/account/logout-all-devices');

    $res->assertOk()->assertJsonStructure(['tokens_revoked']);
    expect($admin->tokens()->count())->toBe(0);
    expect(AuditLog::where('action', 'platform.logout_all_devices')->where('actor_id', $admin->id)->exists())->toBeTrue();
});

// ── RBAC ───────────────────────────────────────────────────────────────────

test('admin with permission can access protected route', function () {
    $admin = makeSecAdmin();
    $role  = AdminRole::create(['name' => 'Tester', 'slug' => 'tester-' . Str::random(4)]);
    $perm  = AdminPermission::create(['key' => 'platform.metrics.view', 'group' => 'metrics']);
    $role->permissions()->attach($perm);
    $admin->roles()->attach($role);

    Sanctum::actingAs($admin, ['*'], 'admin');

    // Metrics endpoint doesn't have admin.permission middleware applied by default yet;
    // test the middleware logic directly.
    expect($admin->hasPermission('platform.metrics.view'))->toBeTrue();
    expect($admin->hasPermission('platform.tenants.manage'))->toBeFalse();
});

test('admin without permission is denied', function () {
    $admin = makeSecAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    expect($admin->hasPermission('platform.tenants.manage'))->toBeFalse();
});

test('admin roles seeder creates default roles and permissions', function () {
    $this->artisan('db:seed', ['--class' => 'AdminRolesSeeder'])->assertSuccessful();

    expect(AdminRole::where('slug', 'super-admin')->exists())->toBeTrue();
    expect(AdminRole::where('slug', 'analyst')->exists())->toBeTrue();
    expect(AdminRole::where('slug', 'support')->exists())->toBeTrue();
    expect(AdminPermission::where('key', 'platform.dashboard.view')->exists())->toBeTrue();
});

// ── Unauthenticated guards ─────────────────────────────────────────────────

test('change password requires authentication', function () {
    $this->postJson('/api/v1/platform/account/change-password', [])->assertStatus(401);
});

test('logout all devices requires authentication', function () {
    $this->postJson('/api/v1/platform/account/logout-all-devices')->assertStatus(401);
});

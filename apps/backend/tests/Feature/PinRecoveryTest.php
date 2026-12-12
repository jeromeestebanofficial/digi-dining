<?php

use App\Models\Branch;
use App\Models\PinRecoveryOtp;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSecurityState;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

/**
 * @return array{tenant: Tenant, branch: Branch, owner: User, manager: User, staff: User, managerPin: string}
 */
function pinRecoveryContext(): array
{
    InventoryOrderTestContext::seedPermissions();

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'PIN Co '.$suffix,
        'slug' => 'pin-'.$suffix,
        'subdomain' => 'pin'.$suffix,
        'email' => 'pin-'.$suffix.'@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);

    $roleOwner = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);
    $roleManager = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'manager',
        'display_name' => 'Manager',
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
        'branch_id' => null,
        'role_id' => $roleOwner->id,
    ]);

    $managerPin = '123456';
    $manager = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $roleManager->id,
    ]);
    UserSecurityState::create([
        'user_id' => $manager->id,
        'failed_login_attempts' => 0,
        'pin_hash' => Hash::make($managerPin),
        'pin_must_change' => false,
        'pin_failed_attempts' => 0,
    ]);

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $roleStaff->id,
    ]);
    UserSecurityState::create([
        'user_id' => $staff->id,
        'failed_login_attempts' => 0,
        'pin_hash' => Hash::make('999888'),
        'pin_must_change' => false,
        'pin_failed_attempts' => 0,
    ]);

    (new SyncRolePermissionsSeeder)->run();
    $owner->clearPermissionCache();
    $manager->clearPermissionCache();
    $staff->clearPermissionCache();

    return [
        'tenant' => $tenant,
        'branch' => $branch,
        'owner' => $owner,
        'manager' => $manager,
        'staff' => $staff,
        'managerPin' => $managerPin,
    ];
}

test('staff cannot request PIN recovery email OTP', function () {
    $ctx = pinRecoveryContext();
    Sanctum::actingAs($ctx['staff']);

    $res = $this->postJson('/api/v1/auth/security/pin/recovery/email/send');

    $res->assertForbidden();
    expect($res->json('message'))->toContain('owner and manager');
});

test('manager completes email OTP recovery with manual OTP row', function () {
    $ctx = pinRecoveryContext();
    $manager = $ctx['manager'];

    PinRecoveryOtp::query()->create([
        'user_id' => $manager->id,
        'otp_hash' => Hash::make('654321'),
        'expires_at' => now()->addMinutes(20),
        'created_at' => now(),
    ]);

    Sanctum::actingAs($manager);

    $verify = $this->postJson('/api/v1/auth/security/pin/recovery/email/verify', [
        'otp' => '654321',
    ]);
    $verify->assertOk();
    $token = $verify->json('data.recovery_token');
    expect($token)->not->toBeEmpty();

    $complete = $this->postJson('/api/v1/auth/security/pin/recovery/email/complete', [
        'recovery_token' => $token,
        'new_pin' => '456789',
        'new_pin_confirmation' => '456789',
    ]);
    $complete->assertOk();

    $manager->refresh();
    $hash = $manager->securityState?->pin_hash;
    expect($hash)->not->toBeNull();
    expect(Hash::check('456789', (string) $hash))->toBeTrue();
});

test('staff creates manager PIN reset request and manager approves', function () {
    $ctx = pinRecoveryContext();
    $staff = $ctx['staff'];
    $manager = $ctx['manager'];

    Sanctum::actingAs($staff);
    $req = $this->postJson('/api/v1/auth/security/pin/recovery/manager/request');
    $req->assertOk();
    $id = $req->json('data.id');
    expect($id)->not->toBeEmpty();

    Sanctum::actingAs($manager);
    $approve = $this->postJson("/api/v1/auth/security/pin/recovery/manager/requests/{$id}/approve", [
        'authorizer_pin' => $ctx['managerPin'],
    ]);
    $approve->assertOk();

    $staff->refresh();
    expect($staff->securityState?->pin_hash)->toBeNull();
    expect((bool) $staff->securityState?->pin_must_change)->toBeTrue();
});

test('approve is idempotent', function () {
    $ctx = pinRecoveryContext();
    $staff = $ctx['staff'];
    $manager = $ctx['manager'];

    Sanctum::actingAs($staff);
    $id = $this->postJson('/api/v1/auth/security/pin/recovery/manager/request')->json('data.id');

    Sanctum::actingAs($manager);
    $this->postJson("/api/v1/auth/security/pin/recovery/manager/requests/{$id}/approve", [
        'authorizer_pin' => $ctx['managerPin'],
    ])->assertOk();

    $second = $this->postJson("/api/v1/auth/security/pin/recovery/manager/requests/{$id}/approve", [
        'authorizer_pin' => $ctx['managerPin'],
    ]);
    $second->assertOk();
    expect($second->json('message'))->toContain('already resolved');
});

test('manager can reset staff PIN from staff API', function () {
    $ctx = pinRecoveryContext();
    $manager = $ctx['manager'];
    $staff = $ctx['staff'];

    Sanctum::actingAs($manager);

    $res = $this->postJson("/api/v1/staff/{$staff->id}/reset-pin", [
        'authorizer_pin' => $ctx['managerPin'],
    ]);
    $res->assertOk();

    $staff->refresh();
    expect($staff->securityState?->pin_hash)->toBeNull();
    expect((bool) $staff->securityState?->pin_must_change)->toBeTrue();
});

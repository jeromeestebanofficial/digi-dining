<?php

use App\Mail\RegistrationWhitelistApprovedMail;
use App\Mail\RegistrationWhitelistRejectedMail;
use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\Plan;
use App\Models\RegistrationWhitelistEntry;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeWhitelistAdmin(): Admin
{
    return Admin::create([
        'name' => 'WL Admin',
        'email' => 'wl-' . substr((string) Str::uuid(), 0, 8) . '@digidining.com',
        'password' => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function grantWhitelistManage(Admin $admin): void
{
    $role = AdminRole::create([
        'name' => 'Whitelist Tester',
        'slug' => 'wl-tester-' . Str::lower(Str::random(8)),
    ]);
    $permission = AdminPermission::firstOrCreate(
        ['key' => 'platform.whitelist.manage'],
        ['group' => 'whitelist', 'description' => 'Manage registration whitelist'],
    );
    $role->permissions()->attach($permission);
    $admin->roles()->attach($role);
}

test('registration-config includes registration_whitelist_enabled flag', function () {
    config(['digidining.registration_whitelist_enabled' => true]);

    $this->getJson('/api/v1/auth/registration-config')
        ->assertOk()
        ->assertJsonPath('registration_whitelist_enabled', true);
});

test('whitelist request creates pending entry', function () {
    $this->postJson('/api/v1/auth/whitelist-request', [
        'email' => 'apply@example.com',
        'job_title' => 'Owner',
        'branch_band' => '1',
        'pain_point' => 'slow_pos',
    ])->assertOk()
        ->assertJsonPath('message', 'Thank you. If your application is approved, we will email you with a link to continue registration.');

    $row = RegistrationWhitelistEntry::where('email', 'apply@example.com')->first();
    expect($row)->not->toBeNull();
    expect($row->status)->toBe(RegistrationWhitelistEntry::STATUS_PENDING);
});

test('send otp fails when whitelist enabled without invite_token', function () {
    config(['digidining.registration_whitelist_enabled' => true]);

    $this->postJson('/api/v1/auth/send-otp', [
        'email' => 'x@example.com',
    ])->assertStatus(422);
});

test('send otp succeeds when whitelist enabled with valid invite', function () {
    config(['digidining.registration_whitelist_enabled' => true]);
    Mail::fake();

    $plain = RegistrationWhitelistEntry::generatePlainInviteToken();
    RegistrationWhitelistEntry::create([
        'email' => 'invited@example.com',
        'job_title' => 'Manager',
        'branch_band' => '2_5',
        'pain_point' => 'manual_inventory',
        'status' => RegistrationWhitelistEntry::STATUS_APPROVED,
        'invite_token_hash' => RegistrationWhitelistEntry::hashInviteToken($plain),
        'invite_expires_at' => now()->addDays(7),
        'invite_sent_at' => now(),
    ]);

    $this->postJson('/api/v1/auth/send-otp', [
        'email' => 'invited@example.com',
        'invite_token' => $plain,
    ])->assertOk();
});

test('send otp fails when email does not match invite recipient', function () {
    config(['digidining.registration_whitelist_enabled' => true]);
    Mail::fake();

    $plain = RegistrationWhitelistEntry::generatePlainInviteToken();
    RegistrationWhitelistEntry::create([
        'email' => 'invited@example.com',
        'job_title' => 'Manager',
        'branch_band' => '1',
        'pain_point' => 'other',
        'status' => RegistrationWhitelistEntry::STATUS_APPROVED,
        'invite_token_hash' => RegistrationWhitelistEntry::hashInviteToken($plain),
        'invite_expires_at' => now()->addDays(7),
        'invite_sent_at' => now(),
    ]);

    $res = $this->postJson('/api/v1/auth/send-otp', [
        'email' => 'other@example.com',
        'invite_token' => $plain,
    ]);
    $res->assertStatus(422);
    expect($res->json('message'))->toContain('invited@example.com');
});

test('platform approve queues email and reject queues decline mail', function () {
    config(['digidining.registration_whitelist_enabled' => true]);
    Mail::fake();

    $entry = RegistrationWhitelistEntry::create([
        'email' => 'pend@example.com',
        'job_title' => 'Owner',
        'branch_band' => '1',
        'pain_point' => 'high_waste',
        'status' => RegistrationWhitelistEntry::STATUS_PENDING,
    ]);

    $admin = makeWhitelistAdmin();
    grantWhitelistManage($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $this->postJson("/api/v1/platform/whitelist/{$entry->id}/approve")
        ->assertOk();

    Mail::assertQueued(RegistrationWhitelistApprovedMail::class);

    $entry->refresh();
    expect($entry->status)->toBe(RegistrationWhitelistEntry::STATUS_APPROVED);
    expect($entry->invite_token_hash)->not->toBeNull();

    $this->postJson("/api/v1/platform/whitelist/{$entry->id}/reject")
        ->assertOk();

    Mail::assertQueued(RegistrationWhitelistRejectedMail::class);
    $entry->refresh();
    expect($entry->status)->toBe(RegistrationWhitelistEntry::STATUS_REJECTED);
});

test('registration succeeds with whitelist invite and marks entry used', function () {
    (new PermissionSeeder)->run();
    config(['digidining.subscription_billing_enabled' => false]);
    config(['digidining.subscription_default_plan_slug' => 'enterprise']);
    config(['digidining.registration_whitelist_enabled' => true]);

    Plan::create([
        'name' => 'Enterprise',
        'slug' => 'enterprise',
        'price_monthly' => 199.00,
        'price_yearly' => 1908.00,
        'max_branches' => 999,
        'max_users' => 9999,
        'features' => [],
        'sort_order' => 4,
        'trial_days' => 14,
        'is_active' => true,
    ]);

    $email = 'wlreg@example.com';
    $plain = RegistrationWhitelistEntry::generatePlainInviteToken();
    $wl = RegistrationWhitelistEntry::create([
        'email' => $email,
        'job_title' => 'Owner',
        'branch_band' => '1',
        'pain_point' => 'reporting',
        'status' => RegistrationWhitelistEntry::STATUS_APPROVED,
        'invite_token_hash' => RegistrationWhitelistEntry::hashInviteToken($plain),
        'invite_expires_at' => now()->addDays(7),
        'invite_sent_at' => now(),
    ]);

    $verifiedToken = 'verified-token-whitelist';
    Cache::put("otp_verified:{$email}", $verifiedToken, now()->addMinutes(10));

    $this->postJson('/api/v1/auth/register', [
        'full_name' => 'WL Reg',
        'email' => $email,
        'verified_token' => $verifiedToken,
        'invite_token' => $plain,
        'password' => 'Password1',
        'password_confirmation' => 'Password1',
        'business_name' => 'WL Café',
        'branch_name' => 'Main',
        'address' => '1 Main St',
        'city' => 'Singapore',
        'country' => 'SG',
        'latitude' => 1.35,
        'longitude' => 103.82,
        'subdomain' => 'wlcafe',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'agree_terms' => true,
    ])->assertStatus(201);

    $wl->refresh();
    expect($wl->used_at)->not->toBeNull();
});

test('registration fails when email does not match invite recipient', function () {
    (new PermissionSeeder)->run();
    config(['digidining.subscription_billing_enabled' => false]);
    config(['digidining.subscription_default_plan_slug' => 'enterprise']);
    config(['digidining.registration_whitelist_enabled' => true]);

    Plan::create([
        'name' => 'Enterprise',
        'slug' => 'enterprise',
        'price_monthly' => 199.00,
        'price_yearly' => 1908.00,
        'max_branches' => 999,
        'max_users' => 9999,
        'features' => [],
        'sort_order' => 4,
        'trial_days' => 14,
        'is_active' => true,
    ]);

    $invited = 'correct@example.com';
    $plain = RegistrationWhitelistEntry::generatePlainInviteToken();
    RegistrationWhitelistEntry::create([
        'email' => $invited,
        'job_title' => 'Owner',
        'branch_band' => '1',
        'pain_point' => 'reporting',
        'status' => RegistrationWhitelistEntry::STATUS_APPROVED,
        'invite_token_hash' => RegistrationWhitelistEntry::hashInviteToken($plain),
        'invite_expires_at' => now()->addDays(7),
        'invite_sent_at' => now(),
    ]);

    $verifiedToken = 'verified-other';
    Cache::put('otp_verified:wrong@example.com', $verifiedToken, now()->addMinutes(10));

    $res = $this->postJson('/api/v1/auth/register', [
        'full_name' => 'X',
        'email' => 'wrong@example.com',
        'verified_token' => $verifiedToken,
        'invite_token' => $plain,
        'password' => 'Password1',
        'password_confirmation' => 'Password1',
        'business_name' => 'B',
        'branch_name' => 'M',
        'address' => '1 St',
        'city' => 'Singapore',
        'country' => 'SG',
        'latitude' => 1.35,
        'longitude' => 103.82,
        'subdomain' => 'wrongsub',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'agree_terms' => true,
    ]);
    $res->assertStatus(422);
    $msg = $res->json('message');
    $errs = $res->json('errors.email.0');
    $combined = is_array($errs) ? implode(' ', $errs) : (string) $errs;
    expect((string) $msg . $combined)->toContain('correct@example.com');
});

test('second registration fails when invite already used', function () {
    (new PermissionSeeder)->run();
    config(['digidining.subscription_billing_enabled' => false]);
    config(['digidining.subscription_default_plan_slug' => 'enterprise']);
    config(['digidining.registration_whitelist_enabled' => true]);

    Plan::create([
        'name' => 'Enterprise',
        'slug' => 'enterprise',
        'price_monthly' => 199.00,
        'price_yearly' => 1908.00,
        'max_branches' => 999,
        'max_users' => 9999,
        'features' => [],
        'sort_order' => 4,
        'trial_days' => 14,
        'is_active' => true,
    ]);

    $email = 'twice@example.com';
    $plain = RegistrationWhitelistEntry::generatePlainInviteToken();
    RegistrationWhitelistEntry::create([
        'email' => $email,
        'job_title' => 'Owner',
        'branch_band' => '1',
        'pain_point' => 'other',
        'status' => RegistrationWhitelistEntry::STATUS_APPROVED,
        'invite_token_hash' => RegistrationWhitelistEntry::hashInviteToken($plain),
        'invite_expires_at' => now()->addDays(7),
        'invite_sent_at' => now(),
        'used_at' => now(),
    ]);

    $verifiedToken = 'v2';
    Cache::put("otp_verified:{$email}", $verifiedToken, now()->addMinutes(10));

    $this->postJson('/api/v1/auth/register', [
        'full_name' => 'T',
        'email' => $email,
        'verified_token' => $verifiedToken,
        'invite_token' => $plain,
        'password' => 'Password1',
        'password_confirmation' => 'Password1',
        'business_name' => 'B',
        'branch_name' => 'M',
        'address' => '1 St',
        'city' => 'Singapore',
        'country' => 'SG',
        'latitude' => 1.35,
        'longitude' => 103.82,
        'subdomain' => 'twicecafe',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'agree_terms' => true,
    ])->assertStatus(422);
});

test('platform whitelist index requires permission', function () {
    $this->getJson('/api/v1/platform/whitelist')->assertStatus(401);
});

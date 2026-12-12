<?php

use App\Mail\TwoFactorRecoveryLinkMail;
use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TwoFactorRecoveryCase;
use App\Models\TwoFactorRecoveryCode;
use App\Models\TwoFactorRecoveryToken;
use App\Models\User;
use App\Models\UserSecurityState;
use App\Services\TwoFactorRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeRecoveryUser(): User
{
    $suffix = substr((string) Str::uuid(), 0, 8);
    $tenant = Tenant::create([
        'name' => 'Recovery Tenant ' . $suffix,
        'slug' => 'rec-' . $suffix,
        'subdomain' => 'rec' . $suffix,
        'email' => 'owner-' . $suffix . '@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);
    $role = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'staff',
        'display_name' => 'Staff',
        'is_system' => false,
    ]);
    $branch = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'Main',
        'address' => '1 Test St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $user = User::create([
        'name' => 'Recovery User',
        'email' => "recovery-{$suffix}@example.com",
        'password' => Hash::make('Secret!234'),
        'tenant_id' => $tenant->id,
        'role_id' => $role->id,
        'branch_id' => $branch->id,
        'email_verified_at' => now(),
        'is_active' => true,
    ]);

    UserSecurityState::create([
        'user_id' => $user->id,
        'failed_login_attempts' => 0,
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'totp_enabled' => true,
        'totp_enabled_at' => now(),
    ]);

    return $user;
}

function makePlatformAdminWithUserManage(): Admin
{
    $admin = Admin::create([
        'name' => 'Recovery Admin',
        'email' => 'ra-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password' => Hash::make('Secret!234'),
        'is_active' => true,
    ]);

    $role = AdminRole::create([
        'name' => 'Recovery Ops',
        'slug' => 'recovery-ops-' . Str::lower(Str::random(6)),
    ]);
    $perm = AdminPermission::firstOrCreate(['key' => 'platform.users.manage'], ['group' => 'users']);
    $role->permissions()->attach($perm->id);
    $admin->roles()->attach($role->id);

    return $admin;
}

test('recovery code can be used only once in login challenge', function () {
    $user = makeRecoveryUser();
    $service = app(TwoFactorRecoveryService::class);
    $codes = $service->regenerateCodes(TwoFactorRecoveryService::OWNER_USER, (string) $user->id);
    $code = $codes[0];

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'Secret!234',
    ])->assertOk();
    $challengeToken = $login->json('challenge_token');
    expect($challengeToken)->not->toBeEmpty();

    $this->postJson('/api/v1/auth/2fa/challenge', [
        'challenge_token' => $challengeToken,
        'recovery_code' => $code,
    ])->assertOk()->assertJsonPath('message', 'Login successful.');

    $login2 = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'Secret!234',
    ])->assertOk();
    $challengeToken2 = $login2->json('challenge_token');
    $this->postJson('/api/v1/auth/2fa/challenge', [
        'challenge_token' => $challengeToken2,
        'recovery_code' => $code,
    ])->assertStatus(422)->assertJsonPath('error_code', 'recovery_code_invalid');

    expect(
        TwoFactorRecoveryCode::where('recoverable_type', 'user')
            ->where('recoverable_id', (string) $user->id)
            ->whereNotNull('used_at')
            ->count()
    )->toBe(1);
});

test('email recovery token is single-use and resets 2fa with forced logout', function () {
    Mail::fake();
    $user = makeRecoveryUser();
    $token = $user->createToken('old-session');
    $user->securityState()->update(['active_token_id' => $token->accessToken->id]);

    $this->postJson('/api/v1/auth/2fa/recovery/email/request', ['email' => $user->email])->assertOk();

    $plainToken = null;
    Mail::assertSent(TwoFactorRecoveryLinkMail::class, function (TwoFactorRecoveryLinkMail $mail) use (&$plainToken): bool {
        $query = parse_url($mail->recoveryLink, PHP_URL_QUERY);
        parse_str($query ?? '', $pairs);
        $plainToken = $pairs['recovery_token'] ?? null;
        return ! empty($plainToken);
    });

    expect($plainToken)->not->toBeNull();

    $this->postJson('/api/v1/auth/2fa/recovery/email/complete', ['recovery_token' => $plainToken])
        ->assertOk();

    $user->refresh();
    expect((bool) $user->securityState?->totp_enabled)->toBeFalse();
    expect($user->tokens()->count())->toBe(0);

    $this->postJson('/api/v1/auth/2fa/recovery/email/complete', ['recovery_token' => $plainToken])
        ->assertStatus(422);
});

test('2fa challenge throttles after repeated invalid recovery attempts', function () {
    $user = makeRecoveryUser();

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'Secret!234',
    ])->assertOk();
    $challengeToken = $login->json('challenge_token');

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/2fa/challenge', [
            'challenge_token' => $challengeToken,
            'recovery_code' => 'BAD-CODE',
        ])->assertStatus(422);
    }

    $this->postJson('/api/v1/auth/2fa/challenge', [
        'challenge_token' => $challengeToken,
        'recovery_code' => 'BAD-CODE',
    ])->assertStatus(429);
});

test('manual recovery case enforces 24-hour cooling-off before finalize', function () {
    $admin = makePlatformAdminWithUserManage();
    $user = makeRecoveryUser();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $open = $this->postJson("/api/v1/platform/tenants/{$user->tenant_id}/users/{$user->id}/2fa-recovery-cases", [
        'reason' => 'device lost',
        'verification_notes' => 'identity checked off-platform',
    ])->assertCreated();
    $caseId = $open->json('data.id');
    expect($caseId)->not->toBeEmpty();

    $this->postJson("/api/v1/platform/2fa-recovery-cases/{$caseId}/start-cooling-off", [
        'verification_notes' => 'government ID verified by support',
    ])->assertOk();

    $this->postJson("/api/v1/platform/2fa-recovery-cases/{$caseId}/finalize")
        ->assertStatus(422);

    $this->travel(25)->hours();

    $this->postJson("/api/v1/platform/2fa-recovery-cases/{$caseId}/finalize")
        ->assertOk();

    $user->refresh();
    expect((bool) $user->securityState?->totp_enabled)->toBeFalse();
    expect(TwoFactorRecoveryCase::find($caseId)?->status)->toBe('completed');
});


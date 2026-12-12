<?php

use App\Mail\OtpVerificationMail;
use App\Models\RegistrationOtp;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('send-otp stores a row and sends mail', function () {
    Mail::fake();

    $this->postJson('/api/v1/auth/send-otp', ['email' => 'new@example.com'])
        ->assertOk()
        ->assertJsonPath('message', 'Verification code sent.');

    expect(RegistrationOtp::where('email', 'new@example.com')->exists())->toBeTrue();

    Mail::assertQueued(OtpVerificationMail::class);
});

test('verify-otp checks the database and returns a verified token', function () {
    Mail::fake();

    $email = 'verify@example.com';
    $this->postJson('/api/v1/auth/send-otp', ['email' => $email])->assertOk();

    $code = null;
    Mail::assertQueued(OtpVerificationMail::class, function (OtpVerificationMail $m) use (&$code) {
        $code = $m->code;

        return true;
    });
    expect($code)->not->toBeNull()->and(strlen($code))->toBe(6);

    $res = $this->postJson('/api/v1/auth/verify-otp', [
        'email' => $email,
        'code' => $code,
    ]);

    $res->assertOk()
        ->assertJsonStructure(['message', 'verified_token']);

    expect(RegistrationOtp::where('email', $email)->exists())->toBeFalse();
});

test('send-otp rejects existing user email', function () {
    $suffix = Str::lower(Str::random(8));
    $tenant = Tenant::create([
        'name' => 'Block Co',
        'slug' => 'block-'.$suffix,
        'subdomain' => 'blk'.$suffix,
        'email' => 'owner-'.$suffix.'@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);
    $role = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);
    User::factory()->create([
        'email' => 'taken@example.com',
        'tenant_id' => $tenant->id,
        'role_id' => $role->id,
    ]);

    $this->postJson('/api/v1/auth/send-otp', ['email' => 'taken@example.com'])
        ->assertStatus(422);
});

<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('auth session returns user and branches in one payload', function () {
    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'Session Test Co',
        'slug' => 'session-test-' . $suffix,
        'subdomain' => 'session' . $suffix,
        'email' => 'session-' . $suffix . '@example.com',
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

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $role->id,
    ]);

    Sanctum::actingAs($user);

    $res = $this->getJson('/api/v1/auth/session');

    $res->assertOk()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.email', $user->email);

    $data = $res->json('data');
    expect($data)->toBeArray();
    expect($data)->not->toBeEmpty();
    expect($data[0]['id'] ?? null)->toBe($branch->id);
});

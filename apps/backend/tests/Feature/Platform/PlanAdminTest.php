<?php

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function planAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Plan Admin',
        'email'     => 'pln-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

test('plans index requires admin guard', function () {
    $this->getJson('/api/v1/platform/plans')->assertStatus(401);
});

test('plans index returns paginated list', function () {
    Sanctum::actingAs(planAdmin(), ['*'], 'admin');
    Plan::firstOrCreate(
        ['slug' => 'pa-basic'],
        ['name' => 'Basic', 'price_monthly' => 9, 'price_yearly' => 90, 'currency' => 'USD', 'trial_days' => 14, 'max_branches' => 1, 'max_users' => 3, 'is_active' => true, 'sort_order' => 1],
    );

    $res = $this->getJson('/api/v1/platform/plans');
    $res->assertOk()->assertJsonStructure(['data', 'current_page', 'last_page', 'total']);
});

test('plans store creates plan + audit', function () {
    $admin = planAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $payload = [
        'name'          => 'Pro Plus',
        'slug'          => 'pro-plus-' . substr((string) Str::uuid(), 0, 6),
        'price_monthly' => 49,
        'price_yearly'  => 490,
        'currency'      => 'USD',
        'trial_days'    => 14,
        'max_branches'  => 10,
        'max_users'     => 50,
        'is_active'     => true,
        'sort_order'    => 5,
    ];

    $res = $this->postJson('/api/v1/platform/plans', $payload);
    $res->assertCreated();
    expect($res->json('plan.slug'))->toBe($payload['slug']);

    $audit = AuditLog::where('action', 'platform.plan.created')
        ->where('resource_id', (string) $res->json('plan.id'))
        ->first();
    expect($audit)->not->toBeNull();
    expect($audit->actor_type)->toBe('admin');
});

test('plans store rejects duplicate slug', function () {
    Sanctum::actingAs(planAdmin(), ['*'], 'admin');
    Plan::firstOrCreate(
        ['slug' => 'dup-slug'],
        ['name' => 'Dup', 'price_monthly' => 1, 'price_yearly' => 10, 'currency' => 'USD', 'max_branches' => 1, 'max_users' => 2, 'is_active' => true, 'sort_order' => 1],
    );

    $this->postJson('/api/v1/platform/plans', [
        'name' => 'Another', 'slug' => 'dup-slug',
        'price_monthly' => 5, 'price_yearly' => 50, 'currency' => 'USD',
        'max_branches' => 1, 'max_users' => 3,
    ])->assertStatus(422)->assertJsonValidationErrors(['slug']);
});

test('plans update mutates allowed fields + audit', function () {
    $admin = planAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');

    $plan = Plan::create([
        'name' => 'OldName', 'slug' => 'upd-' . substr((string) Str::uuid(), 0, 6),
        'price_monthly' => 10, 'price_yearly' => 100, 'currency' => 'USD',
        'max_branches' => 1, 'max_users' => 5,
        'is_active' => true, 'sort_order' => 1,
    ]);

    $res = $this->patchJson("/api/v1/platform/plans/{$plan->id}", [
        'name'          => 'NewName',
        'price_monthly' => 15,
    ]);

    $res->assertOk();
    expect($res->json('plan.name'))->toBe('NewName');
    expect((float) $res->json('plan.price_monthly'))->toBe(15.0);

    $audit = AuditLog::where('action', 'platform.plan.updated')
        ->where('resource_id', (string) $plan->id)
        ->first();
    expect($audit)->not->toBeNull();
});

test('plans show returns subscriptions_count', function () {
    Sanctum::actingAs(planAdmin(), ['*'], 'admin');
    $plan = Plan::create([
        'name' => 'Show', 'slug' => 'show-' . substr((string) Str::uuid(), 0, 6),
        'price_monthly' => 10, 'price_yearly' => 100, 'currency' => 'USD',
        'max_branches' => 1, 'max_users' => 5,
        'is_active' => true, 'sort_order' => 1,
    ]);

    $res = $this->getJson("/api/v1/platform/plans/{$plan->id}");
    $res->assertOk();
    expect($res->json('plan.subscriptions_count'))->toBe(0);
});

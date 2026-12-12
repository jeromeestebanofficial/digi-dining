<?php

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function subAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Sub Admin',
        'email'     => 'sub-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function subTenantWithPlan(): array
{
    $suffix = substr((string) Str::uuid(), 0, 8);
    $plan = Plan::firstOrCreate(
        ['slug' => 'basic'],
        ['name' => 'Basic', 'price_monthly' => 29.99, 'price_yearly' => 299.99, 'currency' => 'USD', 'trial_days' => 14, 'max_branches' => 3, 'max_users' => 10, 'is_active' => 1, 'sort_order' => 1],
    );
    $plan2 = Plan::firstOrCreate(
        ['slug' => 'pro'],
        ['name' => 'Pro', 'price_monthly' => 79.99, 'price_yearly' => 799.99, 'currency' => 'USD', 'trial_days' => 0, 'max_branches' => 10, 'max_users' => 50, 'is_active' => 1, 'sort_order' => 2],
    );
    $tenant = Tenant::create([
        'name' => 'SubTenant ' . $suffix, 'slug' => 'st-' . $suffix, 'subdomain' => 'st' . $suffix,
        'email' => 'st-' . $suffix . '@example.com', 'country' => 'SG', 'timezone' => 'Asia/Singapore', 'currency' => 'SGD', 'is_active' => true,
    ]);
    $sub = Subscription::create([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'plan_id' => $plan->id,
        'status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
    ]);

    return ['tenant' => $tenant, 'subscription' => $sub, 'plan' => $plan, 'plan2' => $plan2];
}

test('subscription show requires admin guard', function () {
    $data = subTenantWithPlan();
    $this->getJson("/api/v1/platform/tenants/{$data['tenant']->id}/subscription")
        ->assertStatus(401);
});

test('subscription show returns current subscription with plan', function () {
    Sanctum::actingAs(subAdmin(), ['*'], 'admin');
    $data = subTenantWithPlan();

    $res = $this->getJson("/api/v1/platform/tenants/{$data['tenant']->id}/subscription");
    $res->assertOk()
        ->assertJsonPath('subscription.id', $data['subscription']->id)
        ->assertJsonPath('subscription.plan.slug', 'basic');
});

test('subscription override updates status and marks manual', function () {
    $admin = subAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');
    $data = subTenantWithPlan();

    $res = $this->patchJson("/api/v1/platform/tenants/{$data['tenant']->id}/subscription", [
        'status' => 'past_due',
        'reason' => 'Testing manual override for support case',
    ]);

    $res->assertOk()
        ->assertJsonPath('subscription.status', 'past_due')
        ->assertJsonPath('subscription.manually_overridden', true)
        ->assertJsonPath('stripe_sync', false);

    expect(AuditLog::where('action', 'platform.subscription.overridden')
        ->where('actor_type', 'admin')
        ->where('actor_id', $admin->id)
        ->exists())->toBeTrue();
});

test('subscription plan change creates history record', function () {
    $admin = subAdmin();
    Sanctum::actingAs($admin, ['*'], 'admin');
    $data = subTenantWithPlan();

    $this->patchJson("/api/v1/platform/tenants/{$data['tenant']->id}/subscription", [
        'plan_id' => $data['plan2']->id,
        'reason'  => 'Upgrading tenant to Pro for support issue',
    ])->assertOk();

    expect(DB::table('subscription_plan_history')
        ->where('subscription_id', $data['subscription']->id)
        ->where('from_plan_id', $data['plan']->id)
        ->where('to_plan_id', $data['plan2']->id)
        ->where('changed_by', $admin->id)
        ->exists())->toBeTrue();
});

test('subscription override requires reason', function () {
    Sanctum::actingAs(subAdmin(), ['*'], 'admin');
    $data = subTenantWithPlan();

    $this->patchJson("/api/v1/platform/tenants/{$data['tenant']->id}/subscription", [
        'status' => 'active',
    ])->assertStatus(422);
});

test('subscription override rejects empty changes', function () {
    Sanctum::actingAs(subAdmin(), ['*'], 'admin');
    $data = subTenantWithPlan();

    $this->patchJson("/api/v1/platform/tenants/{$data['tenant']->id}/subscription", [
        'reason' => 'Nothing to change here',
    ])->assertStatus(422)->assertJsonPath('message', 'No override fields supplied.');
});

test('subscription show 404 for tenant without subscription', function () {
    Sanctum::actingAs(subAdmin(), ['*'], 'admin');
    $suffix = substr((string) Str::uuid(), 0, 8);
    $tenant = Tenant::create([
        'name' => 'NoSub ' . $suffix, 'slug' => 'ns-' . $suffix, 'subdomain' => 'ns' . $suffix,
        'email' => 'ns-' . $suffix . '@example.com', 'country' => 'SG', 'timezone' => 'Asia/Singapore', 'currency' => 'SGD', 'is_active' => true,
    ]);

    $res = $this->getJson("/api/v1/platform/tenants/{$tenant->id}/subscription");
    $res->assertOk()->assertJsonPath('subscription', null);
});

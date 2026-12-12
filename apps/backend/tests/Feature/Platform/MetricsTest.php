<?php

use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\AdminRole;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function metricsAdmin(): Admin
{
    return Admin::create([
        'name'      => 'Metrics Admin',
        'email'     => 'met-' . substr((string) Str::uuid(), 0, 8) . '@digidining.com',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);
}

function grantMetricsView(Admin $admin): void
{
    $role = AdminRole::create([
        'name' => 'Metrics Tester',
        'slug' => 'metrics-tester-'.Str::lower(Str::random(8)),
    ]);
    $permission = AdminPermission::firstOrCreate(
        ['key' => 'platform.metrics.view'],
        ['group' => 'metrics'],
    );
    $role->permissions()->attach($permission);
    $admin->roles()->attach($role);
}

function seedTenants(int $activeCount, int $inactiveCount): void
{
    for ($i = 0; $i < $activeCount + $inactiveCount; $i++) {
        $s = substr((string) Str::uuid(), 0, 8);
        Tenant::create([
            'name'      => 'T' . $s, 'slug' => 't-' . $s, 'subdomain' => 's' . $s,
            'email'     => 't-' . $s . '@example.com', 'country' => 'SG',
            'timezone'  => 'Asia/Singapore', 'currency' => 'SGD',
            'is_active' => $i < $activeCount,
        ]);
    }
}

test('metrics requires admin guard', function () {
    $this->getJson('/api/v1/platform/metrics')->assertStatus(401);
});

test('metrics returns tenant counts', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    seedTenants(3, 2);

    $res = $this->getJson('/api/v1/platform/metrics');
    $res->assertOk()
        ->assertJsonPath('tenants.total', 5)
        ->assertJsonPath('tenants.active', 3)
        ->assertJsonPath('tenants.inactive', 2);
});

test('metrics returns signups for date range', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    seedTenants(2, 0);

    $from = now()->subDays(1)->toDateString();
    $to   = now()->toDateString();

    $res = $this->getJson("/api/v1/platform/metrics?from={$from}&to={$to}");
    $res->assertOk();
    expect($res->json('tenants.signups_range'))->toBeGreaterThanOrEqual(2);
    expect($res->json('tenants.signups_by_day'))->toBeArray();
});

test('metrics returns growth_rate field', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');
    $res = $this->getJson('/api/v1/platform/metrics');
    $res->assertOk()->assertJsonStructure(['tenants' => ['growth_rate']]);
});

test('metrics returns subscription breakdown', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $plan = Plan::firstOrCreate(
        ['slug' => 'met-basic'],
        [
            'name'          => 'Basic',
            'price_monthly' => 29,
            'price_yearly'  => 290,
            'currency'      => 'USD',
            'trial_days'    => 14,
            'max_branches'  => 3,
            'max_users'     => 10,
            'is_active'     => 1,
            'sort_order'    => 1,
        ],
    );

    $s      = substr((string) Str::uuid(), 0, 8);
    $tenant = Tenant::create([
        'name'      => 'MetT' . $s, 'slug' => 'mt-' . $s, 'subdomain' => 'mt' . $s,
        'email'     => 'mt-' . $s . '@example.com', 'country' => 'SG',
        'timezone'  => 'Asia/Singapore', 'currency' => 'SGD', 'is_active' => true,
    ]);
    Subscription::create([
        'id'                   => (string) Str::uuid(),
        'tenant_id'            => $tenant->id,
        'plan_id'              => $plan->id,
        'status'               => 'active',
        'current_period_start' => now(),
        'current_period_end'   => now()->addMonth(),
    ]);

    $res = $this->getJson('/api/v1/platform/metrics');
    $res->assertOk();
    expect($res->json('subscriptions.by_status'))->toBeArray()->toHaveKey('active');
    expect($res->json('subscriptions.by_plan'))->toBeArray()->toHaveKey('Basic');
});

test('metrics revenue returns placeholder when no invoices', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->getJson('/api/v1/platform/metrics');
    $res->assertOk()->assertJsonPath('revenue.source', 'none');
});

test('metrics response includes users and transactions sections', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $res = $this->getJson('/api/v1/platform/metrics');
    $res->assertOk()
        ->assertJsonStructure([
            'tenants'      => ['total', 'active', 'inactive', 'signups_range', 'growth_rate'],
            'subscriptions' => ['by_status', 'by_plan'],
            'revenue'       => ['source'],
            'transactions'  => ['total', 'timeseries'],
            'users'         => ['total', 'active', 'new_in_range', 'timeseries'],
            'range'         => ['from', 'to', 'interval'],
        ]);
});

test('metrics accepts interval parameter', function () {
    $admin = metricsAdmin();
    grantMetricsView($admin);
    Sanctum::actingAs($admin, ['*'], 'admin');

    $this->getJson('/api/v1/platform/metrics?interval=week')
        ->assertOk()
        ->assertJsonPath('range.interval', 'week');
});

<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

test('registration succeeds without payment when billing is disabled', function () {
    (new PermissionSeeder)->run();
    config(['digidining.subscription_billing_enabled' => false]);
    config(['digidining.subscription_default_plan_slug' => 'enterprise']);

    Plan::create([
        'name' => 'Enterprise',
        'slug' => 'enterprise',
        'price_monthly' => 199.00,
        'price_yearly' => 1908.00,
        'max_branches' => 999,
        'max_users' => 9999,
        'features' => ['Unlimited Branches', 'Unlimited Users'],
        'sort_order' => 4,
        'trial_days' => 14,
        'is_active' => true,
    ]);

    $email = 'betauser@example.com';
    $verifiedToken = 'verified-token-abc123';
    Cache::put("otp_verified:{$email}", $verifiedToken, now()->addMinutes(10));

    $response = $this->postJson('/api/v1/auth/register', [
        'full_name'             => 'Beta User',
        'email'                 => $email,
        'verified_token'        => $verifiedToken,
        'password'              => 'Password1',
        'password_confirmation' => 'Password1',
        'business_name'         => 'Beta Café',
        'branch_name'           => 'Main Branch',
        'address'               => '100 Fictional Plaza',
        'city'                  => 'Singapore',
        'country'               => 'SG',
        'latitude'              => 1.35,
        'longitude'             => 103.82,
        'location_notes'        => 'Near the main entrance',
        'subdomain'             => 'betacafe',
        'timezone'              => 'Asia/Singapore',
        'currency'              => 'SGD',
        'agree_terms'           => true,
    ]);

    $response->assertStatus(201)
        ->assertJsonStructure(['token', 'user' => ['id', 'email', 'tenant_id']]);

    $tenant = Tenant::where('subdomain', 'betacafe')->first();
    expect($tenant)->not->toBeNull();

    $subscription = Subscription::where('tenant_id', $tenant->id)->first();
    expect($subscription)->not->toBeNull();
    expect($subscription->status)->toBe('active');
    expect($subscription->stripe_customer_id)->toBeNull();
    expect($subscription->stripe_subscription_id)->toBeNull();

    $plan = Plan::find($subscription->plan_id);
    expect($plan->slug)->toBe('enterprise');
});

test('registration-config endpoint returns billing disabled and default plan id', function () {
    config(['digidining.subscription_billing_enabled' => false]);
    config(['digidining.subscription_default_plan_slug' => 'enterprise']);

    $plan = Plan::create([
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

    $this->getJson('/api/v1/auth/registration-config')
        ->assertOk()
        ->assertJson([
            'subscription_billing_enabled' => false,
            'default_plan_id' => $plan->id,
            'registration_whitelist_enabled' => false,
        ]);
});

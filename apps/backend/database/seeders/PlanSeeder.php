<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Macro',
                'slug' => 'macro',
                'price_monthly' => 15.00,
                'price_yearly' => 144.00,
                'max_branches' => 1,
                'max_users' => 3,
                'features' => [
                    '1 Active Branch',
                    '3 Staff Accounts',
                    'Basic Sales Dashboard',
                    'Email Support',
                ],
                'sort_order' => 1,
            ],
            [
                'name' => 'Starter',
                'slug' => 'starter',
                'price_monthly' => 29.00,
                'price_yearly' => 288.00,
                'max_branches' => 3,
                'max_users' => 15,
                'features' => [
                    '3 Active Branches',
                    '15 Staff Accounts',
                    'Inventory + Menu Management',
                    'Priority Email Support',
                ],
                'sort_order' => 2,
            ],
            [
                'name' => 'Pro',
                'slug' => 'pro',
                'price_monthly' => 79.00,
                'price_yearly' => 768.00,
                'max_branches' => 10,
                'max_users' => 100,
                'features' => [
                    '10 Active Branches',
                    'Unlimited Menu Items',
                    'Advanced Reports & Insights',
                    'Priority Chat Support',
                ],
                'sort_order' => 3,
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'price_monthly' => 199.00,
                'price_yearly' => 1908.00,
                'max_branches' => 999,
                'max_users' => 9999,
                'features' => [
                    'Unlimited Branches',
                    'Dedicated Account Manager',
                    'Custom Onboarding',
                    'SLA & Priority Support',
                ],
                'sort_order' => 4,
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(
                ['slug' => $plan['slug']],
                [
                    'name' => $plan['name'],
                    'price_monthly' => $plan['price_monthly'],
                    'price_yearly' => $plan['price_yearly'],
                    'stripe_price_id_monthly' => null,
                    'stripe_price_id_yearly' => null,
                    'currency' => 'USD',
                    'trial_days' => 14,
                    'features' => $plan['features'],
                    'max_branches' => $plan['max_branches'],
                    'max_users' => $plan['max_users'],
                    'is_active' => 1,
                    'sort_order' => $plan['sort_order'],
                ]
            );
        }

        Plan::whereNotIn('slug', array_column($plans, 'slug'))->update([
            'is_active' => 0,
        ]);
    }
}

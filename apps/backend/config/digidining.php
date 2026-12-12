<?php

return [
    'subscription_billing_enabled' => env('SUBSCRIPTION_BILLING_ENABLED', false),
    'subscription_default_plan_slug' => env('SUBSCRIPTION_DEFAULT_PLAN_SLUG', 'enterprise'),

    /** When true, signup requires an approved whitelist invite (see registration_whitelist_entries). */
    'registration_whitelist_enabled' => env('REGISTRATION_WHITELIST_ENABLED', false),

    /** Days until ?invite= links expire after approval. */
    'registration_invite_ttl_days' => (int) env('REGISTRATION_INVITE_TTL_DAYS', 14),
];

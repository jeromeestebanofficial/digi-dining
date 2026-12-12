<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default POS tax rate (decimal fraction)
    |--------------------------------------------------------------------------
    | Applied to subtotal when persisting orders. Branch-specific tax_rates
    | tables can be wired in a later phase; PRD requires server-side totals.
    */
    'default_tax_rate' => (float) env('POS_DEFAULT_TAX_RATE', 0),

    /*
    |--------------------------------------------------------------------------
    | Active Branch Menu Cache
    |--------------------------------------------------------------------------
    | PRD: active branch menu should be cached with TTL and invalidated on
    | menu changes. Keep cache backend configurable for local/dev fallback.
    */
    'menu_cache_store' => env('POS_MENU_CACHE_STORE', 'redis'),
    'menu_cache_ttl_seconds' => (int) env('POS_MENU_CACHE_TTL_SECONDS', 60),
];

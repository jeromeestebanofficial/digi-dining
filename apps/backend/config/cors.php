<?php

$normalizeOrigin = static function (?string $url): ?string {
    if ($url === null || $url === '') {
        return null;
    }
    $url = trim($url);
    if ($url === '') {
        return null;
    }

    return rtrim($url, '/');
};

$frontend = $normalizeOrigin(env('FRONTEND_URL'));
$preview = $normalizeOrigin(env('FRONTEND_PREVIEW_URL'));

// env('X', 'default') returns '' if the key exists but is empty — treat as missing
if ($frontend === null) {
    $frontend = 'http://localhost:5173';
}
if ($preview === null) {
    $preview = 'http://localhost:4173';
}

$extra = array_filter(array_map('trim', explode(',', (string) env('CORS_EXTRA_ORIGINS', ''))));

$allowedOrigins = array_values(array_unique(array_filter(array_merge([$frontend, $preview], $extra))));

$isLocal = in_array(env('APP_ENV'), ['local', 'development'], true);

$originPatterns = [];

if ($isLocal) {
    // Allow localhost and any subdomain of localhost (tenant dev: *.localhost:5173).
    $originPatterns[] = '#^https?://([a-z0-9-]+\.)?(localhost|127\.0\.0\.1)(:\d+)?$#';
} else {
    $rootDomain = trim((string) env('TENANT_ROOT_DOMAIN', ''));
    if ($rootDomain !== '') {
        // Staff app + tenant subdomains on the same registrable domain (SPA Origin ≠ API host).
        $escaped = preg_quote($rootDomain, '#');
        $originPatterns[] = '#^https://([a-z0-9-]+\.)?'.$escaped.'(:\d+)?$#i';
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $allowedOrigins,

    /*
    |--------------------------------------------------------------------------
    | Pattern-based origins (production tenant hosts; local dev localhost)
    |--------------------------------------------------------------------------
    */
    'allowed_origins_patterns' => $originPatterns,

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 86400,

    'supports_credentials' => true,

];

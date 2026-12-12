<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceTenantSubdomain
{
    /**
     * Enforce that non-owner users access the API from their tenant subdomain.
     *
     * Owners (role.name === 'owner') are exempt — they access the main domain
     * and can switch between any branch.
     *
     * Uses config() instead of env() so it works with cached config in production.
     * Uses the already-loaded tenant relation (eager-loaded by CacheSanctumUser
     * or LoginController) to avoid an extra query.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || !$user->tenant_id) {
            return $next($request);
        }

        // Owners can access from any origin — they manage all branches.
        $user->loadMissing('role');
        if ($user->role?->name === 'owner') {
            return $next($request);
        }

        $root = trim((string) config('services.tenant.root_domain', ''));
        if ($root === '') {
            return $next($request);
        }

        // Use already-loaded relation to avoid extra query.
        $user->loadMissing('tenant');
        $sub = $user->tenant?->subdomain;
        if (!$sub) {
            return $next($request);
        }

        $expectedHost = "{$sub}.{$root}";

        // APIs often live on a separate host (e.g. api.digidining.com, localhost:8000).
        // Enforce tenant host based on the browser Origin (when present), not the API host.
        $origin = (string) $request->headers->get('Origin', '');
        if ($origin !== '') {
            $originHost = parse_url($origin, PHP_URL_HOST);

            // Only enforce when the Origin is within our root domain.
            if (is_string($originHost) && ($originHost === $root || str_ends_with($originHost, ".{$root}"))) {
                if ($originHost !== $expectedHost) {
                    return response()->json([
                        'message' => 'Wrong tenant origin.',
                        'expected_host' => $expectedHost,
                    ], 404);
                }
            }
        }

        return $next($request);
    }
}


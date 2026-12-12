<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caches the Sanctum token → user mapping so that repeated API calls
 * don't hit the personal_access_tokens + users tables every time.
 *
 * Only activates when a real cache backend (Redis, Memcached) is configured.
 * With CACHE_STORE=database this would just trade one DB query for another,
 * so it passes through to Sanctum's default resolution instead.
 */
class CacheSanctumUser
{
    /** Cache drivers that are actually faster than a direct DB lookup. */
    private const FAST_STORES = ['redis', 'memcached', 'array', 'octane'];

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if ($bearer === null || $bearer === '' || !$this->hasFastStore()) {
            return $next($request);
        }

        // Platform (Super Admin) routes use the admin guard with non-User tokenables.
        // Skip the User-specific cache so Sanctum resolves the Admin tokenable directly.
        if ($request->is('api/v1/platform/*')) {
            return $next($request);
        }

        $hash = hash('sha256', $bearer);
        $cacheKey = "sanctum_user:{$hash}";

        $userId = Cache::get($cacheKey);

        if ($userId !== null) {
            $user = \App\Models\User::with(['role', 'securityState'])->find($userId);

            if ($user) {
                $request->setUserResolver(fn () => $user);
            } else {
                Cache::forget($cacheKey);
            }
        }

        $response = $next($request);

        // After middleware chain: if Sanctum resolved a user (DB path), cache it.
        if ($userId === null && $request->user() !== null) {
            Cache::put($cacheKey, $request->user()->id, now()->addMinutes(30));
        }

        return $response;
    }

    private function hasFastStore(): bool
    {
        return in_array(config('cache.default'), self::FAST_STORES, true);
    }
}

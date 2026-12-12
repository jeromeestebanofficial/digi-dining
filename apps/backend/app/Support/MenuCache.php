<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class MenuCache
{
    public static function remember(string $tenantId, string $branchId, string $segment, array $params, Closure $resolver): mixed
    {
        $ttlSeconds = max(1, (int) config('pos.menu_cache_ttl_seconds', 60));
        $version = self::version($tenantId, $branchId);
        $hash = md5((string) json_encode($params));
        $key = "menu:t:{$tenantId}:b:{$branchId}:v:{$version}:{$segment}:{$hash}";

        try {
            $store = self::store();
            $cached = $store->get($key);

            if ($cached !== null && ! self::containsIncompleteClass($cached)) {
                return $cached;
            }

            $fresh = self::normalizeForCache($resolver());
            $store->put($key, $fresh, now()->addSeconds($ttlSeconds));

            return $fresh;
        } catch (Throwable) {
            return self::normalizeForCache($resolver());
        }
    }

    public static function invalidateBranch(string $tenantId, string $branchId): void
    {
        try {
            $store = self::store();
            $key = self::versionKey($tenantId, $branchId);
            $current = (int) ($store->get($key, 1) ?? 1);
            $store->forever($key, $current + 1);
        } catch (Throwable) {
            // Cache is an optimization only; DB stays source of truth.
        }

        // Also flush the public storefront payload so customer-facing pages
        // reflect menu changes immediately instead of waiting out the 5-min TTL.
        try {
            Cache::forget("storefront:public:{$tenantId}:{$branchId}");
        } catch (Throwable) {
            // Best-effort; storefront will self-heal after TTL expires.
        }
    }

    private static function version(string $tenantId, string $branchId): int
    {
        try {
            $store = self::store();
            $key = self::versionKey($tenantId, $branchId);
            $current = $store->get($key);

            if ($current === null) {
                $store->forever($key, 1);

                return 1;
            }

            return max(1, (int) $current);
        } catch (Throwable) {
            return 1;
        }
    }

    private static function versionKey(string $tenantId, string $branchId): string
    {
        return "menu:t:{$tenantId}:b:{$branchId}:version";
    }

    private static function store()
    {
        $configured = (string) config('pos.menu_cache_store', 'redis');
        $fallback = (string) config('cache.default', 'database');
        $store = $configured !== '' ? $configured : $fallback;

        if ($store === 'redis') {
            $client = (string) config('database.redis.client', 'phpredis');

            if ($client === 'phpredis' && ! class_exists(\Redis::class)) {
                return Cache::store($fallback);
            }

            if ($client === 'predis' && ! class_exists('Predis\\Client')) {
                return Cache::store($fallback);
            }
        }

        return Cache::store($store);
    }

    private static function normalizeForCache(mixed $value): mixed
    {
        if ($value instanceof Arrayable) {
            return self::normalizeForCache($value->toArray());
        }

        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::normalizeForCache($v);
            }

            return $value;
        }

        return $value;
    }

    private static function containsIncompleteClass(mixed $value): bool
    {
        if (is_object($value)) {
            if ($value instanceof \__PHP_Incomplete_Class) {
                return true;
            }

            if ($value instanceof Arrayable) {
                return self::containsIncompleteClass($value->toArray());
            }
        }

        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::containsIncompleteClass($v)) {
                    return true;
                }
            }
        }

        return false;
    }
}

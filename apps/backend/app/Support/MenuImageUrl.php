<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Menu category/item images may be stored as either a full URL or a storage-relative path.
 * Browsers need an absolute URL; this resolves paths using the configured upload disk.
 *
 * For S3 buckets with ACLs disabled, direct URLs return 403.
 * We use temporaryUrl() to generate pre-signed URLs (valid for 60 min).
 */
final class MenuImageUrl
{
    private const S3_SIGNED_TTL_MINUTES = 60;

    public static function resolve(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        $stored = trim($stored);
        $diskName = MenuMediaStorage::disk();

        if (str_starts_with($stored, 'http://') || str_starts_with($stored, 'https://')) {
            if ($diskName === 's3') {
                $key = self::extractS3Key($stored);
                if ($key !== null) {
                    try {
                        return Storage::disk('s3')->temporaryUrl(
                            $key,
                            now()->addMinutes(self::S3_SIGNED_TTL_MINUTES)
                        );
                    } catch (\Throwable $e) {
                        Log::warning('menu_image.signed_url_failed', [
                            'key' => $key,
                            'message' => $e->getMessage(),
                        ]);
                    }
                }
            }
            return $stored;
        }

        if (str_starts_with($stored, '/storage/')) {
            return rtrim((string) config('app.url'), '/') . $stored;
        }

        if ($diskName === 's3') {
            try {
                return Storage::disk('s3')->temporaryUrl(
                    ltrim($stored, '/'),
                    now()->addMinutes(self::S3_SIGNED_TTL_MINUTES)
                );
            } catch (\Throwable $e) {
                Log::warning('menu_image.signed_url_failed', [
                    'key' => $stored,
                    'message' => $e->getMessage(),
                ]);
                return null;
            }
        }

        $url = Storage::disk($diskName)->url($stored);

        if (str_starts_with($url, '/')) {
            return rtrim((string) config('app.url'), '/') . $url;
        }

        return $url;
    }

    public static function uploadDisk(): string
    {
        return MenuMediaStorage::disk();
    }

    /**
     * Normalize API/client input to the storage object key for this tenant (delete / replace).
     * Accepts raw keys (`tenants/{tenant_id}/...`), full S3 URLs, or app `/storage/...` URLs.
     */
    public static function normalizeToStorageKey(string $tenantId, ?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $s = trim($input);
        if ($s === '') {
            return null;
        }

        $prefix = 'tenants/' . $tenantId . '/';

        if (str_starts_with($s, $prefix)) {
            return $s;
        }

        if (str_starts_with($s, 'http://') || str_starts_with($s, 'https://')) {
            $key = self::extractS3Key($s);
            if ($key !== null && str_starts_with($key, $prefix)) {
                return $key;
            }

            $parsed = parse_url($s);
            $path = $parsed['path'] ?? '';
            if ($path !== '' && str_starts_with($path, '/storage/')) {
                $key = ltrim(substr($path, strlen('/storage/')), '/');
                if (str_starts_with($key, $prefix)) {
                    return $key;
                }
            }

            return null;
        }

        if (str_starts_with($s, '/storage/')) {
            $key = ltrim(substr($s, strlen('/storage/')), '/');
            if (str_starts_with($key, $prefix)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Extract the S3 object key from a full S3 URL that was previously stored.
     * Handles both virtual-hosted and path-style URLs.
     */
    private static function extractS3Key(string $url): ?string
    {
        $bucket = config('filesystems.disks.s3.bucket');
        if (! $bucket) {
            return null;
        }

        $parsed = parse_url($url);
        if (! $parsed || empty($parsed['host']) || empty($parsed['path'])) {
            return null;
        }

        $host = $parsed['host'];
        $path = ltrim($parsed['path'], '/');

        // Virtual-hosted: bucket.s3.region.amazonaws.com/key
        if (str_starts_with($host, $bucket . '.')) {
            return $path;
        }

        // Path-style: s3.region.amazonaws.com/bucket/key
        if (str_starts_with($path, $bucket . '/')) {
            return substr($path, strlen($bucket) + 1);
        }

        return null;
    }
}

<?php

namespace App\Support;

/**
 * Resolves which Laravel storage disk stores menu category/item images.
 *
 * AWS S3 is used only when both are set to S3:
 * - MENU_UPLOAD_DISK=s3
 * - FILESYSTEM_DISK=s3 (filesystems.default)
 *
 * Otherwise images are stored on the application server using the "public" disk
 * (storage/app/public, symlinked as /storage).
 */
final class MenuMediaStorage
{
    public static function disk(): string
    {
        $menu = config('filesystems.menu_upload_disk');
        $default = config('filesystems.default');

        $menuWantsS3 = is_string($menu) && strtolower(trim($menu)) === 's3';
        $defaultIsS3 = $default === 's3';

        if ($menuWantsS3 && $defaultIsS3) {
            return 's3';
        }

        return 'public';
    }
}

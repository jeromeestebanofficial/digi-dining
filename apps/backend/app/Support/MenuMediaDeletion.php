<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Deletes menu images from the configured disk (S3 or public).
 */
final class MenuMediaDeletion
{
    /**
     * If the stored path changed or was cleared, delete the previous object (e.g. S3).
     *
     * @param  string|null  $oldRaw  Raw DB / request value before update
     * @param  string|null  $newRaw  New value (null when cleared)
     */
    public static function deleteReplacedObject(string $tenantId, ?string $oldRaw, ?string $newRaw): void
    {
        $oldKey = MenuImageUrl::normalizeToStorageKey($tenantId, $oldRaw);
        $newKey = MenuImageUrl::normalizeToStorageKey($tenantId, $newRaw);

        if ($oldKey === null || $oldKey === $newKey) {
            return;
        }

        Storage::disk(MenuMediaStorage::disk())->delete($oldKey);
    }
}

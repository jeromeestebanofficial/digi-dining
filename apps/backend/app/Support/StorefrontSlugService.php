<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;

/**
 * Allocates a globally unique {@see Branch::$storefront_slug}.
 */
final class StorefrontSlugService
{
    public static function proposeFromName(string $name): string
    {
        return BranchSubdomain::fromBranch(new Branch(['name' => $name]));
    }

    public static function allocate(string $base, ?string $exceptBranchId = null): string
    {
        $base = strtolower(trim($base));
        if ($base === '') {
            $base = 'branch';
        }

        $slug = $base;
        $n    = 2;

        while (self::slugTaken($slug, $exceptBranchId)) {
            $suffix = '-' . $n++;
            $slug   = self::truncate($base, $suffix);
        }

        return $slug;
    }

    private static function slugTaken(string $slug, ?string $exceptBranchId): bool
    {
        $q = DB::table('branches')->where('storefront_slug', $slug);
        if ($exceptBranchId !== null && $exceptBranchId !== '') {
            $q->where('id', '!=', $exceptBranchId);
        }

        return $q->exists();
    }

    private static function truncate(string $base, string $suffix): string
    {
        $max = 63;
        if (strlen($base) + strlen($suffix) <= $max) {
            return $base . $suffix;
        }

        $keep = max(1, $max - strlen($suffix));

        return substr($base, 0, $keep) . $suffix;
    }
}

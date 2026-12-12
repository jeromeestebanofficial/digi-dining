<?php

namespace App\Support;

use App\Models\Branch;

final class BranchSubdomain
{
    public static function fromBranch(Branch $branch): string
    {
        $name = strtolower(trim((string) $branch->name));
        $slug = preg_replace('/\s+/', '-', $name) ?? '';
        $slug = preg_replace('/[^a-z0-9\-]/', '', $slug) ?? '';
        $slug = trim($slug, '-');

        if ($slug === '') {
            return 'branch';
        }

        return $slug;
    }
}


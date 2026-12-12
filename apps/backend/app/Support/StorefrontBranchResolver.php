<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Resolves tenant + branch for public storefront routes.
 *
 * Path segment may be: (1) a globally unique {@see Branch::$storefront_slug},
 * (2) a tenant {@see Tenant::$subdomain} / slug with optional {@code branch_subdomain} query,
 * or (3) legacy name-derived slug match for branches not yet migrated.
 */
final class StorefrontBranchResolver
{
    /**
     * @return array{tenant: Tenant, branch: Branch}|null
     */
    public static function resolve(Request $request, string $subdomain): ?array
    {
        $subdomain = strtolower(trim($subdomain));
        if ($subdomain === '') {
            return null;
        }

        $branchSub = $request->query('branch_subdomain');
        $branchSub = is_string($branchSub) && $branchSub !== ''
            ? strtolower(trim($branchSub))
            : null;

        $branchQuery = Branch::query()
            ->withoutGlobalScope('tenant')
            ->where('is_active', true)
            ->whereNull('deleted_at');

        // 1) Globally unique persisted storefront slug
        $branch = (clone $branchQuery)->where('storefront_slug', $subdomain)->first();
        if ($branch !== null) {
            $tenant = self::activeTenantForBranch($branch);

            return $tenant !== null ? ['tenant' => $tenant, 'branch' => $branch] : null;
        }

        // 2) Path is tenant subdomain (frontend default)
        $tenant = Tenant::query()
            ->where(function ($q) use ($subdomain): void {
                $q->where('subdomain', $subdomain)->orWhere('slug', $subdomain);
            })
            ->where('is_active', true)
            ->first();

        if ($tenant !== null) {
            $q = (clone $branchQuery)->where('tenant_id', $tenant->id)->orderBy('name');

            if ($branchSub !== null) {
                $branch = (clone $q)->where('storefront_slug', $branchSub)->first()
                    ?? $q->get()->first(fn (Branch $b) => BranchSubdomain::fromBranch($b) === $branchSub);
            } else {
                $branches = $q->get();
                if ($branches->count() === 1) {
                    $branch = $branches->first();
                } elseif ($branches->count() > 1) {
                    $branch = $branches->first(fn (Branch $b) => BranchSubdomain::fromBranch($b) === $subdomain)
                        ?? $branches->first(fn (Branch $b) => (string) $b->storefront_slug === $subdomain);
                } else {
                    $branch = null;
                }
            }

            if ($branch !== null) {
                return ['tenant' => $tenant, 'branch' => $branch];
            }
        }

        // 3) Legacy: name-derived slug across branches missing storefront_slug (pre-migration rows)
        $branch = $branchQuery
            ->where(function ($q): void {
                $q->whereNull('storefront_slug')->orWhere('storefront_slug', '');
            })
            ->orderBy('name')
            ->get()
            ->first(fn (Branch $b) => BranchSubdomain::fromBranch($b) === $subdomain);

        if ($branch === null) {
            return null;
        }

        $tenant = self::activeTenantForBranch($branch);

        return $tenant !== null ? ['tenant' => $tenant, 'branch' => $branch] : null;
    }

    public static function forgetPublicPayloadCache(string $tenantId, string $branchId): void
    {
        Cache::forget("storefront:public:{$tenantId}:{$branchId}");
    }

    private static function activeTenantForBranch(Branch $branch): ?Tenant
    {
        return Tenant::query()
            ->where('id', $branch->tenant_id)
            ->where('is_active', true)
            ->first();
    }
}

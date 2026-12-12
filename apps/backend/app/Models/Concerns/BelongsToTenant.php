<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Automatically scopes all queries to the authenticated user's tenant
 * and stamps tenant_id on newly created records.
 *
 * Usage: `use BelongsToTenant;` in any model that has a tenant_id column.
 *
 * The scope is only applied when a user is authenticated (i.e. inside
 * an HTTP request with auth:sanctum). Console commands, seeders and
 * queued jobs run without an auth user, so they are unscoped by default.
 * Use `Model::withoutGlobalScope('tenant')` if you need to bypass it
 * explicitly in application code.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $tenantId = static::resolveCurrentTenantId();

            if ($tenantId !== null) {
                $query->where($query->getModel()->getTable() . '.tenant_id', $tenantId);
            }
        });

        static::creating(function (Model $model): void {
            if (empty($model->tenant_id)) {
                $tenantId = static::resolveCurrentTenantId();
                if ($tenantId !== null) {
                    $model->tenant_id = $tenantId;
                }
            }
        });
    }

    private static function resolveCurrentTenantId(): ?string
    {
        return auth()->user()?->tenant_id;
    }
}

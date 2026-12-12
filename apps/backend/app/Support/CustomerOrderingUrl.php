<?php

namespace App\Support;

use App\Models\QrCode;
use App\Models\Tenant;
use App\Support\BranchSubdomain;

/**
 * Builds the public guest ordering URL for a table QR code.
 *
 * Production (TENANT_ROOT_DOMAIN set): https://{tenant_subdomain}.{TENANT_ROOT_DOMAIN}/order?…
 *   Does not append :port from FRONTEND_URL (avoids leaking API host or Vite :5173 into QR links).
 * Local dev (TENANT_ROOT_DOMAIN empty): http://{tenant_subdomain}.localhost:{port}/order?…
 *   — Port from FRONTEND_URL; matches SvelteKit tenant hosts (*.localhost:5173).
 */
final class CustomerOrderingUrl
{
    public static function forQr(QrCode $qr): string
    {
        $token = $qr->token;
        $tableId = $qr->table_id;

        $tenant = Tenant::query()->find($qr->tenant_id);
        $branch = \App\Models\Branch::query()->find($qr->branch_id);

        if ($tenant === null || $tenant->subdomain === null || $tenant->subdomain === '' || $branch === null) {
            return self::fallbackFrontend($token, $tableId);
        }

        $branchSub = BranchSubdomain::fromBranch($branch);

        $frontend = rtrim((string) config('services.tenant.frontend_url', 'http://localhost:5173'), '/');
        $rootDomain = trim((string) config('services.tenant.root_domain', ''));

        if ($rootDomain !== '') {
            $scheme = strtolower(trim((string) config('services.tenant.customer_order_scheme', 'https')));
            if (! in_array($scheme, ['http', 'https'], true)) {
                $scheme = 'https';
            }
            $host = $branchSub.'.'.$rootDomain;
            $base = $scheme.'://'.$host;
        } else {
            $parts = parse_url($frontend) ?: [];
            $scheme = $parts['scheme'] ?? 'http';
            $port = isset($parts['port']) ? ':'.$parts['port'] : '';
            $host = $branchSub.'.localhost';
            $base = $scheme.'://'.$host.$port;
        }

        return $base.'/order?'.http_build_query([
            'table' => $tableId,
            'token' => $token,
        ]);
    }

    private static function fallbackFrontend(string $token, ?string $tableId): string
    {
        $frontend = rtrim((string) config('services.tenant.frontend_url', 'http://localhost:5173'), '/');
        $params = ['token' => $token];
        if ($tableId !== null && $tableId !== '') {
            $params['table'] = $tableId;
        }

        return $frontend.'/order?'.http_build_query($params);
    }
}

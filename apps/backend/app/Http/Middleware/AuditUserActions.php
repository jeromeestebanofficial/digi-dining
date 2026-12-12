<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditUserActions
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        /** @var Response $response */
        $response = $next($request);

        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return $response;
        }

        $user->loadMissing('role');
        $roleName = (string) ($user->role?->name ?? '');

        // Track only normal successful app actions (avoid auth noise and self-auditing endpoints).
        if ($response->getStatusCode() >= 400 || $request->isMethod('OPTIONS')) {
            return $response;
        }
        if (
            $request->is('api/v1/audit') ||
            $request->is('api/v1/audit/*') ||
            $request->is('api/v1/platform/*') ||
            $request->is('api/v1/auth/session')
        ) {
            return $response;
        }

        $action = $this->actionFromRequest($request);
        [$resourceType, $resourceId] = $this->resourceFromRequest($request);

        $branchId = (string) ($request->input('branch_id') ?? $request->query('branch_id') ?? $user->branch_id ?? '');
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        AuditLog::record(
            $action,
            $resourceType,
            $resourceId,
            null,
            null,
            [
                'method'      => $request->method(),
                'path'        => '/' . ltrim($request->path(), '/'),
                'route_name'  => $request->route()?->getName(),
                'status_code' => $response->getStatusCode(),
                'duration_ms' => $durationMs,
                'branch_id'   => $branchId !== '' ? $branchId : null,
                'actor_role'  => $roleName !== '' ? $roleName : 'unknown',
            ],
        );

        return $response;
    }

    private function actionFromRequest(Request $request): string
    {
        $verb = strtolower($request->method());
        $prefix = match ($verb) {
            'get', 'head' => 'view',
            'post' => 'create',
            'put', 'patch' => 'update',
            'delete' => 'delete',
            default => 'action',
        };

        $routeName = (string) ($request->route()?->getName() ?? '');
        if ($routeName !== '') {
            return $prefix . '.' . str_replace('.', '_', $routeName);
        }

        $path = str_replace('/', '_', trim($request->path(), '/'));

        return $prefix . '.' . ($path !== '' ? $path : 'unknown');
    }

    /**
     * @return array{0:string,1:?string}
     */
    private function resourceFromRequest(Request $request): array
    {
        $parts = array_values(array_filter(explode('/', trim($request->path(), '/'))));
        $v1Idx = array_search('v1', $parts, true);
        $resourceIdx = $v1Idx === false ? 0 : $v1Idx + 1;
        $resourceType = $parts[$resourceIdx] ?? 'unknown';
        $candidateId = $parts[$resourceIdx + 1] ?? null;

        if (! is_string($candidateId) || $candidateId === '') {
            return [$resourceType, null];
        }

        $isLikelyId = preg_match('/^[a-zA-Z0-9-]{6,}$/', $candidateId) === 1;

        return [$resourceType, $isLikelyId ? $candidateId : null];
    }
}


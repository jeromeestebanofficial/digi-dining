<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Idempotency cache for mutating API calls. Honors the standard
 * `Idempotency-Key` header (RFC draft) and falls back to a body-level
 * `idempotency_key` field for legacy clients (e.g. existing OrderController).
 *
 * Behavior:
 *   - GET/HEAD/OPTIONS pass through.
 *   - Without an authenticated user (no tenant_id), pass through (don't pollute
 *     the cache with anonymous calls).
 *   - On replay with the SAME canonical body hash → the original status + body
 *     are returned. The downstream controller is NOT invoked again.
 *   - On replay with a DIFFERENT body hash → 409 with error_code
 *     `idempotency_key_reused`.
 *   - Successful and 4xx responses are cached for 48h. 5xx responses are NOT
 *     cached (the client should retry).
 *
 * Pruning is handled by the daily `idempotency:prune` console command.
 */
class IdempotencyMiddleware
{
    /** Mutating verbs subject to idempotency caching. */
    private const MUTATING_METHODS = ['POST', 'PATCH', 'PUT', 'DELETE'];

    /** TTL (hours) for cached responses. Long enough to outlive any reasonable retry window. */
    private const CACHE_TTL_HOURS = 48;

    public function handle(Request $request, Closure $next): Response
    {
        $method = strtoupper($request->method());

        if (! in_array($method, self::MUTATING_METHODS, true)) {
            return $next($request);
        }

        $key = $this->extractKey($request);
        if ($key === null) {
            return $next($request);
        }

        $user = $request->user();
        $tenantId = $user?->tenant_id;
        if ($tenantId === null) {
            // Don't cache pre-auth mutations — tenant scoping is the dedup unit.
            return $next($request);
        }

        $route = $this->routeSignature($request);
        $hash = $this->bodyHash($request);

        // First check for an existing cached response.
        try {
            $existing = IdempotencyKey::query()
                ->where('tenant_id', $tenantId)
                ->where('key', $key)
                ->where('route', $route)
                ->first();
        } catch (Throwable $e) {
            // If the table doesn't exist yet (migration not run) or DB hiccup, fail open.
            Log::warning('IdempotencyMiddleware: lookup failed, proceeding without dedup', [
                'error' => $e->getMessage(),
            ]);

            return $next($request);
        }

        if ($existing !== null) {
            if (! hash_equals((string) $existing->request_hash, $hash)) {
                return response()->json([
                    'message' => 'Idempotency-Key was reused with a different request payload.',
                    'error_code' => 'idempotency_key_reused',
                ], 409);
            }

            return response()->json($existing->response_body, $existing->response_status);
        }

        /** @var Response $response */
        $response = $next($request);

        // Only cache responses that represent a final outcome (skip 5xx so retries can re-execute).
        $status = $response->getStatusCode();
        if ($status >= 500) {
            return $response;
        }

        try {
            $body = $this->decodeJsonBody($response);
            IdempotencyKey::create([
                'id' => (string) Str::uuid(),
                'key' => $key,
                'tenant_id' => $tenantId,
                'branch_id' => $request->header('X-Branch-ID') ?: null,
                'user_id' => $user?->id,
                'route' => $route,
                'request_hash' => $hash,
                'response_status' => $status,
                'response_body' => $body,
                'expires_at' => now()->addHours(self::CACHE_TTL_HOURS),
            ]);
        } catch (Throwable $e) {
            // Race: a parallel request may have inserted the same (tenant, key, route) first.
            // That is fine — the next retry will hit the existing row and replay it.
            Log::info('IdempotencyMiddleware: cache write skipped', [
                'error' => $e->getMessage(),
                'route' => $route,
            ]);
        }

        return $response;
    }

    /**
     * Pull the idempotency token from header (preferred) or body (legacy fallback).
     */
    private function extractKey(Request $request): ?string
    {
        $header = $request->header('Idempotency-Key');
        if (is_string($header) && $header !== '') {
            return substr(trim($header), 0, 128);
        }

        $body = $request->input('idempotency_key');
        if (is_string($body) && $body !== '') {
            return substr(trim($body), 0, 128);
        }

        return null;
    }

    /**
     * Build a canonical route signature: METHOD + uri template (e.g. "POST api/v1/orders").
     */
    private function routeSignature(Request $request): string
    {
        $uri = $request->route()?->uri() ?? trim($request->path(), '/');

        return strtoupper($request->method()).' '.$uri;
    }

    /**
     * sha256 of the canonical request body. We use the raw content to avoid
     * surprises from JSON re-serialization / float precision changes.
     */
    private function bodyHash(Request $request): string
    {
        return hash('sha256', (string) $request->getContent());
    }

    /**
     * @return array<string,mixed>|null
     */
    private function decodeJsonBody(Response $response): ?array
    {
        $raw = (string) $response->getContent();
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}

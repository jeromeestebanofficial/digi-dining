<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * Helpers for the offline-sync optimistic-concurrency contract.
 *
 * Clients may include the model's last-known `version` either:
 *   - as the `If-Match` HTTP header (RFC 7232; we accept a bare integer or "n"
 *     wrapped in optional double quotes), or
 *   - as `expected_version` in the JSON body (preferred for batched
 *     `/v1/sync/push` since headers can't differ per op).
 *
 * On mismatch, callers throw via `assertVersion()` which raises an
 * `HttpResponseException` carrying a 409 + `error_code: version_conflict` +
 * the canonical entity (serialized by the supplied callable) so the client
 * reconciler can drop its local mutation and rebase to truth.
 */
class SyncConcurrency
{
    /**
     * Extract the client-asserted version from the request, if any.
     */
    public static function expectedVersion(Request $request): ?int
    {
        $header = $request->header('If-Match');
        if (is_string($header) && $header !== '') {
            // Allow `"7"` (RFC ETag form) or bare `7`.
            if (preg_match('/^"?(\d+)"?$/', trim($header), $m)) {
                return (int) $m[1];
            }
        }

        $body = $request->input('expected_version');
        if (is_numeric($body)) {
            return (int) $body;
        }

        return null;
    }

    /**
     * Assert the model's current version matches the client expectation.
     * On mismatch, return 409 with the canonical serialized entity.
     *
     * @param  callable(Model):array<string,mixed>  $serializer
     */
    public static function assertVersion(Model $model, ?int $expected, callable $serializer): void
    {
        if ($expected === null) {
            return;
        }

        // Use the in-memory version (already-loaded model). If a fresher row exists,
        // the actual UPDATE will still race-safely 0-affect-rows; this guard is the
        // user-facing 409 path.
        if ((int) ($model->version ?? 0) === $expected) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => 'Entity was updated by another device.',
            'error_code' => 'version_conflict',
            'current' => $serializer($model->fresh() ?? $model),
        ], 409));
    }
}

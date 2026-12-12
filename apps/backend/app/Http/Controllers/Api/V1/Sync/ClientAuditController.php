<?php

namespace App\Http\Controllers\Api\V1\Sync;

use App\Http\Controllers\Controller;
use App\Models\ClientAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Ingest client-side audit events for observability.
 *
 * `POST /api/v1/sync/audit`
 *
 * Body: `{ "entries": [ { "at", "action", "entity", "entity_uuid", "detail", "user_id" } ] }`
 *
 * - Max 200 entries per request.
 * - Each entry is stored verbatim in `client_audit_logs`.
 * - This endpoint never modifies any authoritative data.
 * - Returns `{ "accepted": N }`.
 */
class ClientAuditController extends Controller
{
    private const MAX_ENTRIES = 200;

    public function ingest(Request $request): JsonResponse
    {
        $request->validate([
            'entries' => 'required|array|min:1|max:'.self::MAX_ENTRIES,
            'entries.*.at' => 'required|integer|min:0',
            'entries.*.action' => 'required|string|max:128',
            'entries.*.entity' => 'required|string|max:64',
            'entries.*.entity_uuid' => 'required|string|max:36',
            'entries.*.detail' => 'nullable|array',
            'entries.*.user_id' => 'nullable|string|max:64',
        ]);

        $user = $request->user();
        $tenantId = (string) $user->tenant_id;
        $branchId = $request->header('X-Branch-ID') ?? $request->input('branch_id');
        $deviceId = substr((string) ($request->header('X-Device-ID') ?? $request->input('device_id') ?? ''), 0, 64);
        $now = now();

        $rows = [];
        foreach ($request->input('entries') as $entry) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'device_id' => $deviceId,
                'user_id' => isset($entry['user_id']) ? (int) $entry['user_id'] : null,
                'client_at' => (int) $entry['at'],
                'action' => (string) $entry['action'],
                'entity' => (string) $entry['entity'],
                'entity_uuid' => (string) $entry['entity_uuid'],
                'detail' => isset($entry['detail']) ? json_encode($entry['detail'], JSON_UNESCAPED_UNICODE) : null,
                'received_at' => $now,
            ];
        }

        // Bulk insert inside a transaction — all-or-nothing per batch.
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 50) as $chunk) {
                ClientAuditLog::insert($chunk);
            }
        });

        return response()->json(['accepted' => count($rows)]);
    }
}

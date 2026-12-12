<?php

namespace App\Http\Controllers\Api\V1\Platform\Audit;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    private const ACTOR_TYPES = ['admin', 'user', 'system'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'actor_type'    => ['nullable', 'string'],
            'actor_id'      => ['nullable', 'string', 'max:191'],
            'action'        => ['nullable', 'string', 'max:191'],
            'resource_type' => ['nullable', 'string', 'max:191'],
            'resource_id'   => ['nullable', 'string', 'max:191'],
            'tenant_id'     => ['nullable', 'string', 'max:191'],
            'from'          => ['nullable', 'date'],
            'to'            => ['nullable', 'date'],
            'per_page'      => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()->orderByDesc('id');

        if (! empty($validated['actor_type']) && in_array($validated['actor_type'], self::ACTOR_TYPES, true)) {
            $query->where('actor_type', $validated['actor_type']);
        }
        if (! empty($validated['actor_id'])) {
            $query->where('actor_id', $validated['actor_id']);
        }
        if (! empty($validated['action'])) {
            $query->where('action', 'like', $validated['action'] . '%');
        }
        if (! empty($validated['resource_type'])) {
            $query->where('resource_type', $validated['resource_type']);
        }
        if (! empty($validated['resource_id'])) {
            $query->where('resource_id', $validated['resource_id']);
        }
        if (! empty($validated['tenant_id'])) {
            $query->where('tenant_id', $validated['tenant_id']);
        }
        if (! empty($validated['from'])) {
            $query->where('created_at', '>=', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $query->where('created_at', '<=', $validated['to']);
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 50));

        return response()->json([
            'data'         => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
        ]);
    }
}

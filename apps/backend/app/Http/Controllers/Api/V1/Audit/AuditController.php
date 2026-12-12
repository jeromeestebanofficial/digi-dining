<?php

namespace App\Http\Controllers\Api\V1\Audit;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $owner = $this->ownerOrFail($request);
        $validated = $this->validatedFilters($request);

        $paginator = $this->baseQuery($owner->tenant_id, $validated)
            ->paginate((int) ($validated['per_page'] ?? 50));

        $items = collect($paginator->items());
        $actorIds = $items
            ->where('actor_type', 'user')
            ->pluck('actor_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $actors = collect();
        if ($actorIds !== []) {
            $actors = User::query()
                ->with('role:id,name')
                ->whereIn('id', $actorIds)
                ->get(['id', 'name', 'email', 'role_id'])
                ->keyBy('id');
        }

        $data = $items->map(function (AuditLog $log) use ($actors): array {
            $actor = $log->actor_type === 'user' ? $actors->get((string) $log->actor_id) : null;

            return [
                'id'            => $log->id,
                'tenant_id'     => $log->tenant_id,
                'actor_type'    => $log->actor_type,
                'actor_id'      => $log->actor_id,
                'actor_name'    => $actor?->name,
                'actor_email'   => $actor?->email,
                'actor_role'    => $actor?->role?->name ?? ($log->metadata['actor_role'] ?? null),
                'action'        => $log->action,
                'resource_type' => $log->resource_type,
                'resource_id'   => $log->resource_id,
                'before'        => $log->before,
                'after'         => $log->after,
                'metadata'      => $log->metadata,
                'ip_address'    => $log->ip_address,
                'user_agent'    => $log->user_agent,
                'created_at'    => $log->created_at?->toISOString(),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $owner = $this->ownerOrFail($request);
        $validated = $this->validatedFilters($request);

        $filename = 'audit-log-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($owner, $validated): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }

            fputcsv($out, [
                'timestamp',
                'actor_name',
                'actor_email',
                'actor_role',
                'action',
                'event',
                'resource_type',
                'resource_id',
                'branch_id',
                'ip_address',
                'path',
                'method',
                'status_code',
            ]);

            $this->baseQuery($owner->tenant_id, $validated)
                ->chunk(500, function ($rows) use ($out): void {
                    $actorIds = $rows->pluck('actor_id')->filter()->unique()->values()->all();
                    $actors = User::query()
                        ->with('role:id,name')
                        ->whereIn('id', $actorIds)
                        ->get(['id', 'name', 'email', 'role_id'])
                        ->keyBy('id');

                    foreach ($rows as $log) {
                        $actor = $actors->get((string) $log->actor_id);
                        $metadata = is_array($log->metadata) ? $log->metadata : [];
                        $event = explode('.', $log->action)[0] ?? 'action';

                        fputcsv($out, [
                            $log->created_at?->toDateTimeString(),
                            $actor?->name ?? '',
                            $actor?->email ?? '',
                            $actor?->role?->name ?? ($metadata['actor_role'] ?? ''),
                            $log->action,
                            $event,
                            $log->resource_type,
                            $log->resource_id,
                            $metadata['branch_id'] ?? '',
                            $log->ip_address ?? '',
                            $metadata['path'] ?? '',
                            $metadata['method'] ?? '',
                            $metadata['status_code'] ?? '',
                        ]);
                    }
                });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function ownerOrFail(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('role');

        abort_unless($user->role?->name === 'owner', 403, 'Only owners can access audit logs.');

        return $user;
    }

    /**
     * @return array<string,mixed>
     */
    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'actor_q' => ['nullable', 'string', 'max:191'],
            'actor_id' => ['nullable', 'string', 'max:191'],
            'action' => ['nullable', 'string', 'max:191'],
            'event' => ['nullable', 'in:view,create,update,delete'],
            'resource_type' => ['nullable', 'string', 'max:191'],
            'resource_id' => ['nullable', 'string', 'max:191'],
            'branch_id' => ['nullable', 'string', 'max:191'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    /**
     * @param  array<string,mixed> $filters
     */
    private function baseQuery(string $tenantId, array $filters): Builder
    {
        $query = AuditLog::query()
            ->select([
                'id',
                'tenant_id',
                'actor_type',
                'actor_id',
                'action',
                'resource_type',
                'resource_id',
                'before',
                'after',
                'metadata',
                'ip_address',
                'user_agent',
                'created_at',
            ])
            ->where('tenant_id', $tenantId)
            ->where('actor_type', 'user')
            ->where('action', 'not like', 'auth.%')
            ->where(function (Builder $q): void {
                $q->whereJsonContains('metadata->actor_role', 'manager')
                    ->orWhereJsonContains('metadata->actor_role', 'staff')
                    ->orWhereJsonContains('metadata->actor_role', 'cashier');
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['actor_id'])) {
            $query->where('actor_id', $filters['actor_id']);
        }
        if (! empty($filters['actor_q'])) {
            $q = trim((string) $filters['actor_q']);
            if ($q !== '') {
                $matchingActorIds = User::query()
                    ->where('tenant_id', $tenantId)
                    ->where(function (Builder $u) use ($q): void {
                        $u->where('name', 'like', '%' . $q . '%')
                            ->orWhere('email', 'like', '%' . $q . '%')
                            ->orWhere('id', 'like', '%' . $q . '%');
                    })
                    ->limit(1000)
                    ->pluck('id')
                    ->all();

                if ($matchingActorIds === []) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('actor_id', $matchingActorIds);
                }
            }
        }
        if (! empty($filters['action'])) {
            $query->where('action', 'like', $filters['action'] . '%');
        }
        if (! empty($filters['event'])) {
            $query->where('action', 'like', $filters['event'] . '.%');
        }
        if (! empty($filters['resource_type'])) {
            $query->where('resource_type', $filters['resource_type']);
        }
        if (! empty($filters['resource_id'])) {
            $query->where('resource_id', $filters['resource_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('metadata->branch_id', $filters['branch_id']);
        }
        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from'])->startOfMinute());
        }
        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['to'])->endOfMinute());
        }

        return $query;
    }
}


<?php

namespace App\Http\Controllers\Api\V1\Platform\Impersonation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StartImpersonationRequest;
use App\Models\AuditLog;
use App\Models\ImpersonationLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImpersonationController extends Controller
{
    private const TOKEN_TTL_HOURS = 2;

    public function start(StartImpersonationRequest $request): JsonResponse
    {
        $admin = $request->user();

        $target = User::with('role', 'tenant')->find($request->input('target_user_id'));

        if (! $target) {
            return response()->json(['message' => 'Target user not found.'], 404);
        }

        if (! $target->is_active) {
            return response()->json([
                'message'    => 'Target user is deactivated.',
                'error_code' => 'target_inactive',
            ], 422);
        }

        if (! $target->tenant_id) {
            return response()->json([
                'message'    => 'Target user has no tenant — not impersonatable.',
                'error_code' => 'target_no_tenant',
            ], 422);
        }

        // Close any stale open sessions this admin already has against another user.
        ImpersonationLog::where('admin_id', $admin->id)
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);

        $log = ImpersonationLog::create([
            'id'             => (string) Str::uuid(),
            'admin_id'       => $admin->id,
            'tenant_id'      => $target->tenant_id,
            'target_user_id' => $target->id,
            'reason'         => $request->input('reason'),
            'ip_address'     => $request->ip() ?? '0.0.0.0',
            'started_at'     => now(),
            'created_at'     => now(),
        ]);

        $expiresAt = now()->addHours(self::TOKEN_TTL_HOURS);
        $token = $target->createToken(
            'impersonation:' . $log->id,
            ['impersonation:' . $log->id],
            $expiresAt,
        );

        AuditLog::record(
            'platform.impersonation.started',
            'users',
            (string) $target->id,
            null,
            null,
            [
                'impersonation_log_id' => $log->id,
                'tenant_id'            => $target->tenant_id,
                'reason'               => $log->reason,
            ],
        );

        return response()->json([
            'log' => [
                'id'             => $log->id,
                'admin_id'       => $log->admin_id,
                'tenant_id'      => $log->tenant_id,
                'target_user_id' => $log->target_user_id,
                'reason'         => $log->reason,
                'started_at'     => $log->started_at?->toIso8601String(),
            ],
            'token'      => $token->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'target'     => [
                'id'        => $target->id,
                'name'      => $target->name,
                'email'     => $target->email,
                'tenant_id' => $target->tenant_id,
                'role'      => $target->role?->name,
            ],
        ], 201);
    }

    public function end(string $id): JsonResponse
    {
        $admin = request()->user();

        $log = ImpersonationLog::where('id', $id)
            ->where('admin_id', $admin->id)
            ->first();

        if (! $log) {
            return response()->json(['message' => 'Impersonation log not found.'], 404);
        }

        if ($log->ended_at) {
            return response()->json([
                'message' => 'Session already ended.',
                'log'     => $log,
            ]);
        }

        // Revoke the impersonation token(s) for this session (identified by name).
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $log->target_user_id)
            ->where('name', 'impersonation:' . $log->id)
            ->delete();

        $log->ended_at = now();
        $log->save();

        AuditLog::record(
            'platform.impersonation.ended',
            'users',
            (string) $log->target_user_id,
            null,
            null,
            [
                'impersonation_log_id' => $log->id,
                'duration_seconds'     => $log->ended_at->diffInSeconds($log->started_at),
            ],
        );

        return response()->json(['log' => $log->fresh()]);
    }

    public function active(Request $request): JsonResponse
    {
        $admin = $request->user();

        $log = ImpersonationLog::where('admin_id', $admin->id)
            ->whereNull('ended_at')
            ->latest('started_at')
            ->first();

        return response()->json(['log' => $log]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'admin_id'  => ['nullable', 'string', 'size:36'],
            'tenant_id' => ['nullable', 'string', 'size:36'],
            'active'    => ['nullable', 'in:0,1,true,false'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ImpersonationLog::query()
            ->with(['admin:id,name,email', 'tenant:id,name,subdomain', 'targetUser:id,name,email,tenant_id']);

        if (! empty($validated['admin_id'])) {
            $query->where('admin_id', $validated['admin_id']);
        }
        if (! empty($validated['tenant_id'])) {
            $query->where('tenant_id', $validated['tenant_id']);
        }
        if (isset($validated['active'])) {
            filter_var($validated['active'], FILTER_VALIDATE_BOOLEAN)
                ? $query->whereNull('ended_at')
                : $query->whereNotNull('ended_at');
        }

        $paginator = $query->orderByDesc('started_at')->paginate((int) ($validated['per_page'] ?? 25));

        return response()->json([
            'data'         => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
        ]);
    }
}

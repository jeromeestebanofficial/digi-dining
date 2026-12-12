<?php

namespace App\Http\Controllers\Api\V1\Platform\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    private const ALLOWED_SORTS = ['name', 'email', 'created_at', 'last_login_at', 'is_active'];

    public function index(Request $request, string $tenantId): JsonResponse
    {
        $tenant = Tenant::findOrFail($tenantId);

        $validated = $request->validate([
            'q'         => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'in:0,1,true,false'],
            'sort'      => ['nullable', 'string'],
            'dir'       => ['nullable', 'in:asc,desc'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $sort = in_array($validated['sort'] ?? null, self::ALLOWED_SORTS, true)
            ? $validated['sort']
            : 'created_at';
        $dir = $validated['dir'] ?? 'desc';
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = User::query()
            ->where('tenant_id', $tenant->id)
            ->with(['role:id,name,slug', 'branch:id,name']);

        if (! empty($validated['q'])) {
            $term = '%' . $validated['q'] . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                  ->orWhere('email', 'like', $term);
            });
        }

        if (isset($validated['is_active']) && $validated['is_active'] !== null) {
            $query->where('is_active', filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $query->orderBy($sort, $dir);

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data'         => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
        ]);
    }

    public function block(Request $request, string $tenantId, int $userId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $user = User::where('tenant_id', $tenantId)->findOrFail($userId);

        if (! $user->is_active) {
            return response()->json([
                'message' => 'No change — user already blocked.',
                'user'    => $user,
            ]);
        }

        $before = ['is_active' => true];

        $user->is_active = false;
        $user->save();

        // Revoke all outstanding Sanctum tokens for this user.
        $tokensRevoked = $user->tokens()->count();
        $user->tokens()->delete();

        AuditLog::record(
            'platform.user.blocked',
            'users',
            (string) $user->id,
            $before,
            ['is_active' => false, 'reason' => $data['reason'], 'tokens_revoked' => $tokensRevoked],
        );

        return response()->json([
            'user'            => $user->fresh(),
            'tokens_revoked'  => $tokensRevoked,
        ]);
    }

    public function unblock(Request $request, string $tenantId, int $userId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $user = User::where('tenant_id', $tenantId)->findOrFail($userId);

        if ($user->is_active) {
            return response()->json([
                'message' => 'No change — user already active.',
                'user'    => $user,
            ]);
        }

        $before = ['is_active' => false];
        $user->is_active = true;
        $user->save();

        AuditLog::record(
            'platform.user.unblocked',
            'users',
            (string) $user->id,
            $before,
            ['is_active' => true, 'reason' => $data['reason']],
        );

        return response()->json(['user' => $user->fresh()]);
    }
}

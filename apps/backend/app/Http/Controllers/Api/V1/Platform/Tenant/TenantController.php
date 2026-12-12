<?php

namespace App\Http\Controllers\Api\V1\Platform\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantController extends Controller
{
    private const ALLOWED_SORTS = ['name', 'created_at', 'subdomain', 'is_active'];

    public function index(Request $request): JsonResponse
    {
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

        $query = Tenant::query()->withCount('branches');

        if (! empty($validated['q'])) {
            $term = '%' . $validated['q'] . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                  ->orWhere('slug', 'like', $term)
                  ->orWhere('subdomain', 'like', $term)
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

    public function show(string $id): JsonResponse
    {
        $tenant = Tenant::withCount(['branches', 'users'])
            ->with(['subscription' => function ($q) {
                $q->with('plan:id,name,slug,price_monthly,price_yearly,currency');
            }])
            ->findOrFail($id);

        return response()->json(['tenant' => $tenant]);
    }

    public function activate(string $id): JsonResponse
    {
        return $this->setActive($id, true);
    }

    public function deactivate(string $id): JsonResponse
    {
        return $this->setActive($id, false);
    }

    private function setActive(string $id, bool $active): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $before = ['is_active' => (bool) $tenant->is_active];

        if ((bool) $tenant->is_active === $active) {
            return response()->json([
                'message' => 'No change — tenant already in requested state.',
                'tenant'  => $tenant,
            ]);
        }

        $tenant->is_active = $active;
        $tenant->save();

        AuditLog::record(
            $active ? 'platform.tenant.activated' : 'platform.tenant.deactivated',
            'tenants',
            (string) $tenant->id,
            $before,
            ['is_active' => $active],
        );

        return response()->json(['tenant' => $tenant]);
    }
}

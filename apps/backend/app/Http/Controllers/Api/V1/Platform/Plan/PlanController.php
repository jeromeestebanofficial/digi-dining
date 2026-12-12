<?php

namespace App\Http\Controllers\Api\V1\Platform\Plan;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends Controller
{
    private const MUTABLE_FIELDS = [
        'name', 'slug', 'price_monthly', 'price_yearly',
        'stripe_price_id_monthly', 'stripe_price_id_yearly',
        'currency', 'trial_days', 'features',
        'max_branches', 'max_users', 'is_active', 'sort_order',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['nullable', 'in:0,1,true,false'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Plan::query()->orderBy('sort_order')->orderBy('id');

        if (isset($validated['is_active']) && $validated['is_active'] !== null) {
            $query->where('is_active', filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 25));

        return response()->json([
            'data'         => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'last_page'    => $paginator->lastPage(),
            'per_page'     => $paginator->perPage(),
            'total'        => $paginator->total(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $plan = Plan::withCount('subscriptions')->findOrFail($id);

        return response()->json(['plan' => $plan]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(null));

        $plan = Plan::create($data);

        AuditLog::record(
            'platform.plan.created',
            'plans',
            (string) $plan->id,
            null,
            $plan->only(self::MUTABLE_FIELDS),
        );

        return response()->json(['plan' => $plan], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $plan = Plan::findOrFail($id);

        $data = $request->validate($this->rules($plan->id));
        $before = $plan->only(self::MUTABLE_FIELDS);

        $plan->fill($data)->save();

        AuditLog::record(
            'platform.plan.updated',
            'plans',
            (string) $plan->id,
            $before,
            $plan->only(self::MUTABLE_FIELDS),
        );

        return response()->json(['plan' => $plan]);
    }

    private function rules(?int $planId): array
    {
        $slugUnique = Rule::unique('plans', 'slug');
        if ($planId !== null) {
            $slugUnique = $slugUnique->ignore($planId);
            $required = 'sometimes';
        } else {
            $required = 'required';
        }

        return [
            'name'                    => [$required, 'string', 'max:120'],
            'slug'                    => [$required, 'string', 'max:120', 'regex:/^[a-z0-9-]+$/', $slugUnique],
            'price_monthly'           => [$required, 'numeric', 'min:0'],
            'price_yearly'            => [$required, 'numeric', 'min:0'],
            'stripe_price_id_monthly' => ['nullable', 'string', 'max:191'],
            'stripe_price_id_yearly'  => ['nullable', 'string', 'max:191'],
            'currency'                => [$required, 'string', 'size:3'],
            'trial_days'              => ['nullable', 'integer', 'min:0', 'max:365'],
            'features'                => ['nullable', 'array'],
            'max_branches'            => [$required, 'integer', 'min:0'],
            'max_users'               => [$required, 'integer', 'min:0'],
            'is_active'               => ['nullable', 'boolean'],
            'sort_order'              => ['nullable', 'integer'],
        ];
    }
}

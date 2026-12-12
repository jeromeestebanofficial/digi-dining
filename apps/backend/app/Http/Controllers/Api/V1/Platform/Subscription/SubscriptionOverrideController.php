<?php

namespace App\Http\Controllers\Api\V1\Platform\Subscription;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\OverrideSubscriptionRequest;
use App\Models\AuditLog;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionOverrideController extends Controller
{
    private const OVERRIDABLE_FIELDS = [
        'status',
        'plan_id',
        'current_period_end',
        'grace_period_ends_at',
        'trial_ends_at',
        'cancel_at_period_end',
    ];

    private const SNAPSHOT_FIELDS = [
        'status',
        'plan_id',
        'current_period_end',
        'grace_period_ends_at',
        'trial_ends_at',
        'cancel_at_period_end',
        'manually_overridden',
        'override_note',
    ];

    public function show(string $tenantId): JsonResponse
    {
        $tenant = Tenant::findOrFail($tenantId);

        $subscription = Subscription::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->with('plan:id,name,slug,price_monthly,price_yearly,currency')
            ->latest('created_at')
            ->first();

        return response()->json([
            'tenant_id'    => $tenant->id,
            'subscription' => $subscription,
        ]);
    }

    public function update(OverrideSubscriptionRequest $request, string $tenantId): JsonResponse
    {
        $admin = $request->user();
        $tenant = Tenant::findOrFail($tenantId);

        $subscription = Subscription::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->latest('created_at')
            ->first();

        if (! $subscription) {
            return response()->json(['message' => 'No subscription for this tenant.'], 404);
        }

        $before = $subscription->only(self::SNAPSHOT_FIELDS);

        $changes = array_intersect_key($request->validated(), array_flip(self::OVERRIDABLE_FIELDS));
        // Drop keys the caller did not explicitly send (so optional fields stay untouched).
        $changes = array_filter($changes, fn ($v, $k) => $request->has($k), ARRAY_FILTER_USE_BOTH);

        if (empty($changes)) {
            return response()->json([
                'message' => 'No override fields supplied.',
            ], 422);
        }

        $planChanged = isset($changes['plan_id']) && (int) $changes['plan_id'] !== (int) $subscription->plan_id;
        $fromPlanId  = (int) $subscription->plan_id;

        DB::transaction(function () use ($subscription, $changes, $request, $admin, $tenant, $fromPlanId, $planChanged): void {
            $subscription->fill($changes);
            $subscription->manually_overridden = true;
            $subscription->override_note = $request->input('reason');
            $subscription->save();

            if ($planChanged) {
                DB::table('subscription_plan_history')->insert([
                    'id'              => (string) Str::uuid(),
                    'tenant_id'       => $tenant->id,
                    'subscription_id' => $subscription->id,
                    'from_plan_id'    => $fromPlanId,
                    'to_plan_id'      => (int) $changes['plan_id'],
                    'changed_by'      => $admin->id,
                    'reason'          => $request->input('reason'),
                    'created_at'      => now(),
                ]);
            }
        });

        $after = $subscription->fresh()->only(self::OVERRIDABLE_FIELDS + ['manually_overridden' => 'manually_overridden', 'override_note' => 'override_note']);

        AuditLog::record(
            'platform.subscription.overridden',
            'subscriptions',
            (string) $subscription->id,
            $before,
            $after,
            [
                'tenant_id'    => $tenant->id,
                'plan_changed' => $planChanged,
                'reason'       => $request->input('reason'),
                'stripe_sync'  => false,
            ],
        );

        return response()->json([
            'subscription' => $subscription->fresh()->load('plan:id,name,slug,price_monthly,price_yearly,currency'),
            'stripe_sync'  => false,
            'note'         => 'Manual override — Stripe was NOT called. Reconcile via webhook or manually.',
        ]);
    }
}

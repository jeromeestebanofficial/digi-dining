<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPlanFeature
{
    public function __construct(private readonly SubscriptionService $subscriptionService)
    {
    }

    /**
     * Usage:
     *   ->middleware('plan.feature:max_branches')
     *   ->middleware('plan.feature:max_branches,2')
     */
    public function handle(Request $request, Closure $next, string $featureKey, mixed $expectedValue = null): Response
    {
        // Beta / billing-off: do not enforce plan feature caps (matches EnforceSubscription).
        if (! config('digidining.subscription_billing_enabled')) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user || ! $user->tenant_id) {
            return $next($request);
        }

        $tenantId = (string) $user->tenant_id;

        // Respect subscription lockout — if locked, feature access is moot.
        $status = $this->subscriptionService->getSubscriptionStatus($tenantId);
        if ($status['is_locked_out']) {
            return response()->json([
                'message' => 'Your subscription has ended. Please renew to continue.',
                'code'    => 'subscription_locked',
            ], 403);
        }

        if (! $this->subscriptionService->hasPlanFeature($tenantId, $featureKey, $expectedValue)) {
            return response()->json([
                'message' => 'Your plan does not include this feature.',
                'code'    => 'plan_feature_denied',
                'feature' => $featureKey,
            ], 403);
        }

        return $next($request);
    }
}

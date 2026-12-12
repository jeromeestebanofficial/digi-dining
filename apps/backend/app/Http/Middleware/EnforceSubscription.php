<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceSubscription
{
    // Routes that must remain accessible regardless of subscription state.
    // Users need to view their billing status and take action to renew.
    private const BYPASS_ROUTE_NAMES = [
        'auth.billing.subscription',
        'auth.billing.invoices',
        'auth.billing.change-plan',
        'auth.billing.cancel-at-period-end',
        'auth.billing.payment-method',
        'auth.billing.create-setup-intent',
        'auth.billing.update-payment-method',
        'auth.logout',
        'auth.me',
        'auth.session',
        'feedback.reports.store',
    ];

    public function __construct(private readonly SubscriptionService $subscriptionService) {}

    public function handle(Request $request, Closure $next, string $access = 'full'): Response
    {
        if (! config('digidining.subscription_billing_enabled')) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user || ! $user->tenant_id) {
            return $next($request);
        }

        // Let billing / auth housekeeping routes through unconditionally.
        $routeName = $request->route()?->getName() ?? '';
        if (in_array($routeName, self::BYPASS_ROUTE_NAMES, true)) {
            return $next($request);
        }

        $status = $this->subscriptionService->getSubscriptionStatus((string) $user->tenant_id);

        // Full lockout — canceled or grace period expired.
        if ($status['is_locked_out']) {
            return response()->json([
                'message' => 'Your subscription has ended. Please renew to continue.',
                'code' => 'subscription_locked',
            ], 403);
        }

        // Read-only mode (grace period active) — block mutations.
        if ($status['is_read_only'] && $access === 'full' && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return response()->json([
                'message' => 'Your account is in read-only mode due to a failed payment.',
                'code' => 'subscription_readonly',
            ], 403);
        }

        return $next($request);
    }
}

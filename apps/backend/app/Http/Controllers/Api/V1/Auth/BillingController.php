<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BillingController extends Controller
{
    public function stripeConfig(): JsonResponse
    {
        return response()->json([
            'publishable_key' => config('services.stripe.key', ''),
        ]);
    }

    /**
     * GET /v1/auth/plans
     *
     * Plans rarely change — cache for 1 hour.
     * Queries: 0 (cache hit) or 1 SELECT (cache miss).
     */
    public function plans(): JsonResponse
    {
        $plans = Cache::remember('active_plans', 3600, function () {
            return Plan::query()
                ->where('is_active', 1)
                ->orderBy('sort_order')
                ->get([
                    'id',
                    'name',
                    'slug',
                    'price_monthly',
                    'price_yearly',
                    'currency',
                    'trial_days',
                    'features',
                    'max_branches',
                    'max_users',
                    'sort_order',
                ])->toArray();
        });

        return response()->json(['plans' => $plans]);
    }

    /**
     * POST /v1/auth/create-payment-intent
     *
     * Queries: 1 SELECT plan + 2 Stripe HTTP calls.
     * Stripe calls are the bottleneck (~300-500ms each), not DB.
     */
    public function createPaymentIntent(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'email' => ['required', 'email:rfc'],
            'full_name' => ['required', 'string', 'max:255'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $secret = config('services.stripe.secret');
        if (!$secret) {
            return response()->json(['message' => 'Stripe is not configured.'], 500);
        }

        $plan = Plan::findOrFail($validated['plan_id']);
        $email = strtolower(trim($validated['email']));

        $billingCycle = $validated['billing_cycle'];
        $selectedAmount = $billingCycle === 'yearly'
            ? (float) $plan->price_yearly
            : (float) $plan->price_monthly;

        // Create Stripe customer + payment intent in parallel-ish fashion.
        // Unfortunately Stripe requires customer ID first, so these must be sequential.
        $customerResponse = Http::asForm()
            ->withToken($secret)
            ->timeout(10)
            ->post('https://api.stripe.com/v1/customers', [
                'email' => $email,
                'name' => $validated['full_name'],
                'metadata' => [
                    'plan_id' => (string) $plan->id,
                ],
            ]);

        if (!$customerResponse->successful()) {
            return response()->json([
                'message' => 'Failed to initialize Stripe customer.',
                'error' => $customerResponse->json('error.message'),
            ], 422);
        }

        $customerId = $customerResponse->json('id');

        $response = Http::asForm()
            ->withToken($secret)
            ->timeout(10)
            ->post('https://api.stripe.com/v1/payment_intents', [
                'amount' => (int) round($selectedAmount * 100),
                'currency' => strtolower($plan->currency ?: 'usd'),
                'automatic_payment_methods[enabled]' => 'true',
                'setup_future_usage' => 'off_session',
                'customer' => $customerId,
                'metadata' => [
                    'plan_id' => (string) $plan->id,
                    'email' => $email,
                    'billing_cycle' => $billingCycle,
                ],
                'receipt_email' => $email,
            ]);

        if (!$response->successful()) {
            return response()->json([
                'message' => 'Failed to create payment intent.',
                'error' => $response->json('error.message'),
            ], 422);
        }

        return response()->json([
            'client_secret' => $response->json('client_secret'),
            'payment_intent_id' => $response->json('id'),
            'customer_id' => $customerId,
        ]);
    }

    /**
     * POST /v1/auth/verify-payment-intent
     *
     * Queries: 1 SELECT plan + 1 Stripe HTTP + 1 cache write.
     */
    public function verifyPaymentIntent(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payment_intent_id' => ['required', 'string'],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $secret = config('services.stripe.secret');
        if (!$secret) {
            return response()->json(['message' => 'Stripe is not configured.'], 500);
        }

        $response = Http::withToken($secret)
            ->timeout(10)
            ->get("https://api.stripe.com/v1/payment_intents/{$validated['payment_intent_id']}");

        if (!$response->successful()) {
            return response()->json(['message' => 'Invalid payment intent.'], 422);
        }

        $paymentIntent = $response->json();
        if (($paymentIntent['status'] ?? null) !== 'succeeded') {
            return response()->json(['message' => 'Payment is not completed yet.'], 422);
        }

        $plan = Plan::findOrFail($validated['plan_id']);
        $expectedAmount = (int) round(
            ($validated['billing_cycle'] === 'yearly'
                ? (float) $plan->price_yearly
                : (float) $plan->price_monthly) * 100
        );
        $expectedCurrency = strtolower($plan->currency ?: 'usd');

        if ((int) ($paymentIntent['amount_received'] ?? 0) !== $expectedAmount) {
            return response()->json(['message' => 'Payment amount mismatch.'], 422);
        }
        if (strtolower((string) ($paymentIntent['currency'] ?? '')) !== $expectedCurrency) {
            return response()->json(['message' => 'Payment currency mismatch.'], 422);
        }

        $metadataPlanId = (int) ($paymentIntent['metadata']['plan_id'] ?? 0);
        $metadataBillingCycle = (string) ($paymentIntent['metadata']['billing_cycle'] ?? '');
        if ($metadataPlanId !== (int) $validated['plan_id']) {
            return response()->json(['message' => 'Payment plan mismatch.'], 422);
        }
        if ($metadataBillingCycle !== $validated['billing_cycle']) {
            return response()->json(['message' => 'Payment billing cycle mismatch.'], 422);
        }

        $paymentToken = Str::random(64);
        Cache::put("payment_verified:{$paymentToken}", [
            'session_id' => null,
            'stripe_customer_id' => $paymentIntent['customer'] ?? null,
            'stripe_subscription_id' => null,
            'stripe_payment_intent_id' => $paymentIntent['id'] ?? null,
            'stripe_payment_method_id' => $paymentIntent['payment_method'] ?? null,
            'plan_id' => $metadataPlanId,
            'billing_cycle' => $metadataBillingCycle,
            'email' => strtolower(trim((string) ($paymentIntent['metadata']['email'] ?? ''))),
        ], now()->addMinutes(30));

        return response()->json([
            'message' => 'Payment verified.',
            'payment_token' => $paymentToken,
        ]);
    }

    public function currentSubscription(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user?->tenant_id;
        if (!$tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        // BelongsToTenant scope handles tenant filtering.
        $subscription = Subscription::with('plan')
            ->latest('created_at')
            ->first();

        if (!$subscription) {
            return response()->json(['message' => 'No active subscription found.'], 404);
        }

        $days = $subscription->current_period_start?->diffInDays($subscription->current_period_end ?? now()) ?? 0;
        $billingCycle = $days > 40 ? 'yearly' : 'monthly';

        return response()->json([
            'subscription' => [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'current_period_start' => $subscription->current_period_start?->toIso8601String(),
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'billing_cycle' => $billingCycle,
                'cancel_at_period_end' => $subscription->canceled_at
                    ? Carbon::parse($subscription->canceled_at)->isFuture()
                    : false,
                'scheduled_cancel_at' => $subscription->canceled_at?->toIso8601String(),
                'plan' => $subscription->plan ? [
                    'id' => $subscription->plan->id,
                    'name' => $subscription->plan->name,
                    'slug' => $subscription->plan->slug,
                ] : null,
            ],
        ]);
    }

    public function changePlan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $user = $request->user();
        $tenantId = $user?->tenant_id;
        if (!$tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $subscription = Subscription::latest('created_at')->first();

        if (!$subscription) {
            return response()->json(['message' => 'No active subscription found.'], 404);
        }

        $toPlan = Plan::findOrFail($validated['plan_id']);
        $fromPlanId = (int) $subscription->plan_id;

        if ($fromPlanId === (int) $toPlan->id) {
            return response()->json(['message' => 'You are already on this plan.']);
        }

        try {
            $usedStripe = false;
            DB::transaction(function () use ($subscription, $toPlan, $validated, $tenantId, $fromPlanId, &$usedStripe): void {
            $stripeSecret = config('services.stripe.secret');
            $targetPriceId = $validated['billing_cycle'] === 'yearly'
                ? $toPlan->stripe_price_id_yearly
                : $toPlan->stripe_price_id_monthly;

            $periodStart = null;
            $periodEnd = null;
            $status = 'active';

            if ($stripeSecret && $subscription->stripe_subscription_id && $targetPriceId) {
                $getSub = Http::withToken($stripeSecret)
                    ->timeout(10)
                    ->get("https://api.stripe.com/v1/subscriptions/{$subscription->stripe_subscription_id}", [
                        'expand[]' => 'items.data.price',
                    ]);

                if ($getSub->successful()) {
                    $stripeSub = $getSub->json();
                    $itemId = data_get($stripeSub, 'items.data.0.id');

                    if ($itemId) {
                        $updateSub = Http::asForm()
                            ->withToken($stripeSecret)
                            ->timeout(10)
                            ->post("https://api.stripe.com/v1/subscriptions/{$subscription->stripe_subscription_id}", [
                                'items[0][id]' => $itemId,
                                'items[0][price]' => $targetPriceId,
                                'proration_behavior' => 'none',
                                'billing_cycle_anchor' => 'unchanged',
                            ]);

                        if ($updateSub->successful()) {
                            $updatedStripeSub = $updateSub->json();
                            $periodStart = data_get($updatedStripeSub, 'current_period_start');
                            $periodEnd = data_get($updatedStripeSub, 'current_period_end');
                            $status = (string) (data_get($updatedStripeSub, 'status') ?? 'active');
                            $usedStripe = true;
                        }
                    }
                }
            }

            DB::table('subscription_plan_history')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'subscription_id' => $subscription->id,
                'from_plan_id' => $fromPlanId,
                'to_plan_id' => $toPlan->id,
                'changed_by' => null,
                'reason' => 'User changed plan from billing portal.',
                'created_at' => now(),
            ]);

            $subscription->update([
                'plan_id' => $toPlan->id,
                'status' => $status,
                'current_period_start' => $periodStart ? Carbon::createFromTimestamp((int) $periodStart) : now(),
                'current_period_end' => $periodEnd ? Carbon::createFromTimestamp((int) $periodEnd) : ($validated['billing_cycle'] === 'yearly' ? now()->addYear() : now()->addMonth()),
            ]);
            });

            // Bust subscription status cache so next request gets fresh data.
            app(SubscriptionService::class)->bustCache((string) $tenantId);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Unable to change subscription plan right now.'], 500);
        }

        return response()->json([
            'message' => ($usedStripe ?? false)
                ? 'Subscription plan updated with Stripe proration.'
                : 'Subscription plan updated locally. Stripe sync is pending setup.',
            'stripe_synced' => (bool) ($usedStripe ?? false),
        ]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user?->tenant_id;
        if (!$tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $invoices = DB::table('invoices')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get([
                'id',
                'stripe_invoice_id',
                'amount_paid',
                'currency',
                'status',
                'paid_at',
                'created_at',
                'invoice_pdf_url',
            ])
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'invoice_no' => $inv->stripe_invoice_id,
                'amount' => ((int) $inv->amount_paid) / 100,
                'currency' => strtoupper((string) $inv->currency),
                'status' => ucfirst((string) $inv->status),
                'date' => $inv->paid_at ?? $inv->created_at,
                'invoice_pdf_url' => $inv->invoice_pdf_url,
            ]);

        return response()->json(['invoices' => $invoices]);
    }

    /**
     * GET /v1/auth/billing/payment-method
     *
     * Returns the tenant's default saved payment method (safe display fields only).
     */
    public function paymentMethod(Request $request): JsonResponse
    {
        $tenantId = $request->user()?->tenant_id;
        if (! $tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $pm = DB::table('payment_methods')
            ->where('tenant_id', $tenantId)
            ->where('is_default', 1)
            ->first(['stripe_payment_method_id', 'type', 'brand', 'last4', 'exp_month', 'exp_year']);

        if (! $pm) {
            return response()->json(['payment_method' => null]);
        }

        return response()->json([
            'payment_method' => [
                'type'      => $pm->type,
                'brand'     => $pm->brand,
                'last4'     => $pm->last4,
                'exp_month' => $pm->exp_month,
                'exp_year'  => $pm->exp_year,
            ],
        ]);
    }

    /**
     * POST /v1/auth/billing/create-setup-intent
     *
     * Creates a Stripe SetupIntent so the frontend can collect a new card
     * using Stripe.js without the backend ever seeing raw card details.
     */
    public function createSetupIntent(Request $request): JsonResponse
    {
        $user     = $request->user();
        $tenantId = $user?->tenant_id;
        if (! $tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $secret = config('services.stripe.secret');
        if (! $secret) {
            return response()->json(['message' => 'Stripe is not configured.'], 500);
        }

        $subscription = Subscription::latest('created_at')->first();
        if (! $subscription?->stripe_customer_id) {
            return response()->json(['message' => 'No Stripe customer found for this tenant.'], 422);
        }

        $res = Http::asForm()
            ->withToken($secret)
            ->timeout(10)
            ->post('https://api.stripe.com/v1/setup_intents', [
                'customer'             => $subscription->stripe_customer_id,
                'payment_method_types' => ['card'],
                'usage'                => 'off_session',
            ]);

        if (! $res->successful()) {
            return response()->json([
                'message' => $res->json('error.message') ?? 'Failed to create setup intent.',
            ], 422);
        }

        return response()->json([
            'client_secret' => $res->json('client_secret'),
        ]);
    }

    /**
     * POST /v1/auth/billing/update-payment-method
     *
     * Receives the PaymentMethod ID confirmed by Stripe.js,
     * attaches it to the Stripe customer, sets it as the subscription default,
     * and saves the safe display fields into our payment_methods table.
     */
    public function updatePaymentMethod(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payment_method_id' => ['required', 'string', 'starts_with:pm_'],
        ]);

        $user     = $request->user();
        $tenantId = $user?->tenant_id;
        if (! $tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $secret = config('services.stripe.secret');
        if (! $secret) {
            return response()->json(['message' => 'Stripe is not configured.'], 500);
        }

        $subscription = Subscription::latest('created_at')->first();
        if (! $subscription?->stripe_customer_id) {
            return response()->json(['message' => 'No Stripe customer found for this tenant.'], 422);
        }

        $pmId      = $validated['payment_method_id'];
        $customerId = $subscription->stripe_customer_id;

        // 1. Attach the PM to the Stripe customer.
        $attach = Http::asForm()
            ->withToken($secret)
            ->timeout(10)
            ->post("https://api.stripe.com/v1/payment_methods/{$pmId}/attach", [
                'customer' => $customerId,
            ]);

        if (! $attach->successful()) {
            return response()->json([
                'message' => $attach->json('error.message') ?? 'Failed to attach payment method.',
            ], 422);
        }

        // 2. Update Stripe subscription default payment method.
        if ($subscription->stripe_subscription_id) {
            Http::asForm()
                ->withToken($secret)
                ->timeout(10)
                ->post("https://api.stripe.com/v1/subscriptions/{$subscription->stripe_subscription_id}", [
                    'default_payment_method' => $pmId,
                ]);
        }

        // 3. Retrieve PM details for display.
        $pmRes = Http::withToken($secret)
            ->timeout(10)
            ->get("https://api.stripe.com/v1/payment_methods/{$pmId}");

        $pmData = $pmRes->successful() ? $pmRes->json() : [];
        $card   = $pmData['card'] ?? [];

        // 4. Upsert into our payment_methods table.
        $existing = DB::table('payment_methods')
            ->where('tenant_id', $tenantId)
            ->where('is_default', 1)
            ->first();

        $now = now();

        if ($existing) {
            DB::table('payment_methods')
                ->where('id', $existing->id)
                ->update([
                    'stripe_payment_method_id' => $pmId,
                    'type'       => (string) ($pmData['type'] ?? 'card'),
                    'brand'      => (string) ($card['brand'] ?? ''),
                    'last4'      => (string) ($card['last4'] ?? ''),
                    'exp_month'  => isset($card['exp_month']) ? (int) $card['exp_month'] : null,
                    'exp_year'   => isset($card['exp_year'])  ? (int) $card['exp_year']  : null,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('payment_methods')->insert([
                'id'                       => (string) Str::uuid(),
                'tenant_id'                => $tenantId,
                'stripe_payment_method_id' => $pmId,
                'type'                     => (string) ($pmData['type'] ?? 'card'),
                'brand'                    => (string) ($card['brand'] ?? ''),
                'last4'                    => (string) ($card['last4'] ?? ''),
                'exp_month'                => isset($card['exp_month']) ? (int) $card['exp_month'] : null,
                'exp_year'                 => isset($card['exp_year'])  ? (int) $card['exp_year']  : null,
                'is_default'               => 1,
                'created_at'               => $now,
                'updated_at'               => $now,
            ]);
        }

        return response()->json([
            'message' => 'Payment method updated successfully.',
            'payment_method' => [
                'type'      => $pmData['type'] ?? 'card',
                'brand'     => $card['brand'] ?? '',
                'last4'     => $card['last4'] ?? '',
                'exp_month' => $card['exp_month'] ?? null,
                'exp_year'  => $card['exp_year']  ?? null,
            ],
        ]);
    }

    public function cancelAtPeriodEnd(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user?->tenant_id;
        if (!$tenantId) {
            return response()->json(['message' => 'No tenant context found.'], 422);
        }

        $subscription = Subscription::latest('created_at')->first();

        if (!$subscription) {
            return response()->json(['message' => 'No active subscription found.'], 404);
        }

        if ($subscription->canceled_at && Carbon::parse($subscription->canceled_at)->isFuture()) {
            return response()->json(['message' => 'Subscription is already scheduled for cancellation.']);
        }

        $stripeSecret = config('services.stripe.secret');
        if (!$stripeSecret || !$subscription->stripe_subscription_id) {
            return response()->json(['message' => 'Stripe subscription is not configured for this tenant.'], 422);
        }

        try {
            $response = Http::asForm()
                ->withToken($stripeSecret)
                ->timeout(10)
                ->post("https://api.stripe.com/v1/subscriptions/{$subscription->stripe_subscription_id}", [
                    'cancel_at_period_end' => 'true',
                ]);

            if (!$response->successful()) {
                return response()->json([
                    'message' => $response->json('error.message') ?? 'Unable to schedule cancellation at period end.',
                ], 422);
            }

            $stripeSub = $response->json();
            $periodEnd = data_get($stripeSub, 'current_period_end');
            $status = (string) (data_get($stripeSub, 'status') ?? $subscription->status);

            $subscription->update([
                'status' => $status,
                'current_period_end' => $periodEnd ? Carbon::createFromTimestamp((int) $periodEnd) : $subscription->current_period_end,
                'canceled_at' => $periodEnd ? Carbon::createFromTimestamp((int) $periodEnd) : $subscription->current_period_end,
            ]);

            // Bust subscription status cache.
            app(SubscriptionService::class)->bustCache((string) $tenantId);

            return response()->json([
                'message' => 'Subscription will be canceled at the end of the current billing period.',
                'scheduled_cancel_at' => $subscription->fresh()->canceled_at?->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Unable to schedule cancellation right now.'], 500);
        }
    }
}

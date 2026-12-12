<?php

namespace App\Services;

use App\Models\Subscription;
use Illuminate\Support\Facades\Cache;

class SubscriptionService
{
    private const CACHE_TTL_STATUS   = 300;  // 5 minutes
    private const CACHE_TTL_FEATURES = 3600; // 1 hour

    /**
     * Load subscription status for a tenant, with Redis caching.
     *
     * @return array{
     *   status: string|null,
     *   grace_period_ends_at: string|null,
     *   is_in_grace_period: bool,
     *   is_locked_out: bool,
     *   is_read_only: bool,
     *   plan_features: array<string, string>
     * }
     */
    public function getSubscriptionStatus(string $tenantId): array
    {
        return Cache::remember(
            "subscription_status:{$tenantId}",
            self::CACHE_TTL_STATUS,
            function () use ($tenantId): array {
                $sub = Subscription::with('plan')
                    ->where('tenant_id', $tenantId)
                    ->latest('created_at')
                    ->first();

                if (! $sub) {
                    return [
                        'status'               => null,
                        'grace_period_ends_at' => null,
                        'is_in_grace_period'   => false,
                        'is_locked_out'        => true,
                        'is_read_only'         => false,
                        'plan_features'        => [],
                    ];
                }

                $features = $sub->plan_id
                    ? $this->getPlanFeatures((string) $sub->plan_id)
                    : [];

                return [
                    'status'               => $sub->status,
                    'grace_period_ends_at' => $sub->grace_period_ends_at?->toIso8601String(),
                    'is_in_grace_period'   => $this->isInGracePeriod($sub),
                    'is_locked_out'        => $this->isLockedOut($sub),
                    'is_read_only'         => $this->isReadOnly($sub),
                    'plan_features'        => $features,
                ];
            }
        );
    }

    public function isInGracePeriod(Subscription $sub): bool
    {
        return $sub->status === 'past_due'
            && $sub->grace_period_ends_at !== null
            && $sub->grace_period_ends_at->isFuture();
    }

    public function isLockedOut(Subscription $sub): bool
    {
        if ($sub->status === 'canceled') {
            return true;
        }

        // past_due and grace has expired
        if ($sub->status === 'past_due') {
            if ($sub->grace_period_ends_at === null) {
                return true;
            }
            return $sub->grace_period_ends_at->isPast();
        }

        // trial expired
        if ($sub->status === 'trialing' && $sub->trial_ends_at !== null && $sub->trial_ends_at->isPast()) {
            return true;
        }

        return false;
    }

    public function isReadOnly(Subscription $sub): bool
    {
        return $this->isInGracePeriod($sub);
    }

    /**
     * Load plan_features as ['feature_key' => 'feature_value'] map, cached 1 hour.
     *
     * @return array<string, string>
     */
    public function getPlanFeatures(string $planId): array
    {
        return Cache::remember(
            "plan_features:{$planId}",
            self::CACHE_TTL_FEATURES,
            fn (): array => \DB::table('plan_features')
                ->where('plan_id', $planId)
                ->pluck('feature_value', 'feature_key')
                ->toArray()
        );
    }

    /**
     * Check whether a tenant's active plan includes a specific feature.
     *
     * @param  mixed  $expectedValue  If null, just checks the key exists and is truthy.
     */
    public function hasPlanFeature(string $tenantId, string $featureKey, mixed $expectedValue = null): bool
    {
        $sub = Subscription::where('tenant_id', $tenantId)
            ->latest('created_at')
            ->first();

        if (! $sub) {
            return false;
        }

        $features = $this->getPlanFeatures((string) $sub->plan_id);

        if (! array_key_exists($featureKey, $features)) {
            return false;
        }

        $value = $features[$featureKey];

        if ($expectedValue === null) {
            return $value !== '0' && $value !== 'false' && $value !== '';
        }

        return (string) $value === (string) $expectedValue;
    }

    public function bustCache(string $tenantId): void
    {
        Cache::forget("subscription_status:{$tenantId}");
    }
}

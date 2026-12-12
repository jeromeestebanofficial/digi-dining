<?php

namespace App\Jobs;

use App\Models\Subscription;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class ProcessSubscriptionUpdated implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(private readonly string $webhookEventId)
    {
    }

    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function handle(): void
    {
        $webhookEvent = WebhookEvent::findOrFail($this->webhookEventId);
        $payload      = $webhookEvent->payload;
        $stripeSub    = $payload['data']['object'] ?? [];
        $stripeSubId  = (string) ($stripeSub['id'] ?? '');
        $customerId   = (string) ($stripeSub['customer'] ?? '');

        $subscription = Subscription::where('stripe_subscription_id', $stripeSubId)
            ->orWhere('stripe_customer_id', $customerId)
            ->first();

        if (! $subscription) {
            $webhookEvent->markSkipped();
            return;
        }

        // Respect admin overrides — never overwrite manually managed subscriptions.
        if ($subscription->manually_overridden) {
            $webhookEvent->markSkipped();
            return;
        }

        $stripeStatus = (string) ($stripeSub['status'] ?? '');
        $localStatus  = $this->mapStatus($stripeStatus);
        $previousStatus = $subscription->status;

        $graceDays    = (int) (env('BILLING_GRACE_PERIOD_DAYS', 7));
        $gracePeriodEndsAt = $subscription->grace_period_ends_at;

        if ($localStatus === 'past_due' && $previousStatus !== 'past_due') {
            $gracePeriodEndsAt = now()->addDays($graceDays);
        } elseif ($localStatus === 'active' && $previousStatus === 'past_due') {
            $gracePeriodEndsAt = null;
        }

        $subscription->update([
            'status'               => $localStatus,
            'current_period_start' => isset($stripeSub['current_period_start'])
                ? Carbon::createFromTimestamp((int) $stripeSub['current_period_start'])
                : $subscription->current_period_start,
            'current_period_end'   => isset($stripeSub['current_period_end'])
                ? Carbon::createFromTimestamp((int) $stripeSub['current_period_end'])
                : $subscription->current_period_end,
            'trial_ends_at'        => isset($stripeSub['trial_end'])
                ? Carbon::createFromTimestamp((int) $stripeSub['trial_end'])
                : $subscription->trial_ends_at,
            'cancel_at_period_end' => (int) ($stripeSub['cancel_at_period_end'] ?? 0),
            'grace_period_ends_at' => $gracePeriodEndsAt,
        ]);

        Cache::forget("subscription_status:{$subscription->tenant_id}");

        $webhookEvent->markProcessed();
    }

    public function failed(\Throwable $exception): void
    {
        WebhookEvent::find($this->webhookEventId)?->markFailed($exception->getMessage());
    }

    private function mapStatus(string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'trialing'           => 'trialing',
            'active'             => 'active',
            'past_due'           => 'past_due',
            'canceled'           => 'canceled',
            'paused'             => 'paused',
            'incomplete',
            'incomplete_expired' => 'past_due',
            default              => 'past_due',
        };
    }
}

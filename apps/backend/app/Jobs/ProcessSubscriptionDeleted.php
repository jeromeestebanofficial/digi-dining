<?php

namespace App\Jobs;

use App\Models\Subscription;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ProcessSubscriptionDeleted implements ShouldQueue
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

        $subscription = Subscription::where('stripe_subscription_id', $stripeSubId)->first();

        if (! $subscription) {
            $webhookEvent->markSkipped();
            return;
        }

        $subscription->update([
            'status'      => 'canceled',
            'canceled_at' => now(),
        ]);

        Cache::forget("subscription_status:{$subscription->tenant_id}");

        $webhookEvent->markProcessed();
    }

    public function failed(\Throwable $exception): void
    {
        WebhookEvent::find($this->webhookEventId)?->markFailed($exception->getMessage());
    }
}

<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Subscription;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ProcessInvoicePaymentFailed implements ShouldQueue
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
        $invoice      = $payload['data']['object'] ?? [];
        $customerId   = (string) ($invoice['customer'] ?? '');

        $subscription = Subscription::where('stripe_customer_id', $customerId)->first();

        if (! $subscription) {
            $webhookEvent->markSkipped();
            return;
        }

        $graceDays = (int) (env('BILLING_GRACE_PERIOD_DAYS', 7));

        $subscription->update([
            'status'               => 'past_due',
            'grace_period_ends_at' => now()->addDays($graceDays),
        ]);

        Cache::forget("subscription_status:{$subscription->tenant_id}");

        AuditLog::create([
            'id'            => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id'     => $subscription->tenant_id,
            'actor_type'    => 'system',
            'actor_id'      => null,
            'action'        => 'billing.payment_failed',
            'resource_type' => 'subscription',
            'resource_id'   => $subscription->id,
            'before'        => null,
            'after'         => null,
            'payload_size'  => null,
            'ip_address'    => null,
            'user_agent'    => null,
            'metadata'      => [
                'stripe_invoice_id' => $invoice['id'] ?? null,
                'grace_ends_at'     => now()->addDays($graceDays)->toIso8601String(),
            ],
            'created_at'    => now(),
        ]);

        $webhookEvent->markProcessed();
    }

    public function failed(\Throwable $exception): void
    {
        WebhookEvent::find($this->webhookEventId)?->markFailed($exception->getMessage());
    }
}

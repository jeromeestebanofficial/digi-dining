<?php

namespace App\Jobs;

use App\Models\Subscription;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessInvoicePaid implements ShouldQueue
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
        $stripeInvoiceId = (string) ($invoice['id'] ?? '');

        $subscription = Subscription::where('stripe_customer_id', $customerId)->first();

        if (! $subscription) {
            $webhookEvent->markSkipped();
            return;
        }

        // Idempotency — skip if already recorded.
        $exists = DB::table('invoices')->where('stripe_invoice_id', $stripeInvoiceId)->exists();
        if ($exists) {
            $webhookEvent->markSkipped();
            return;
        }

        $lines      = $invoice['lines']['data'] ?? [];
        $firstLine  = $lines[0] ?? [];
        $period     = $firstLine['period'] ?? [];

        $paidAt = null;
        $statusTransitions = $invoice['status_transitions'] ?? [];
        if (! empty($statusTransitions['paid_at'])) {
            $paidAt = Carbon::createFromTimestamp((int) $statusTransitions['paid_at']);
        }

        $invoiceId = (string) Str::uuid();

        DB::transaction(function () use ($invoice, $subscription, $stripeInvoiceId, $period, $paidAt, $invoiceId, $lines): void {
            DB::table('invoices')->insert([
                'id'              => $invoiceId,
                'tenant_id'       => $subscription->tenant_id,
                'subscription_id' => $subscription->id,
                'stripe_invoice_id' => $stripeInvoiceId,
                'amount_due'      => (int) ($invoice['amount_due'] ?? 0),
                'amount_paid'     => (int) ($invoice['amount_paid'] ?? 0),
                'currency'        => strtolower((string) ($invoice['currency'] ?? 'usd')),
                'status'          => 'paid',
                'invoice_pdf_url' => $invoice['invoice_pdf'] ?? null,
                'period_start'    => isset($period['start'])
                    ? Carbon::createFromTimestamp((int) $period['start'])
                    : now(),
                'period_end'      => isset($period['end'])
                    ? Carbon::createFromTimestamp((int) $period['end'])
                    : now(),
                'paid_at'         => $paidAt,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            foreach ($lines as $line) {
                DB::table('invoice_items')->insert([
                    'id'          => (string) Str::uuid(),
                    'invoice_id'  => $invoiceId,
                    'tenant_id'   => $subscription->tenant_id,
                    'description' => (string) ($line['description'] ?? 'Subscription'),
                    'amount'      => (int) ($line['amount'] ?? 0),
                    'currency'    => strtolower((string) ($line['currency'] ?? 'usd')),
                    'quantity'    => (int) ($line['quantity'] ?? 1),
                    'created_at'  => now(),
                ]);
            }
        });

        // Best-effort: save payment method display details from the PI.
        $paymentIntentId = (string) ($invoice['payment_intent'] ?? '');
        if ($paymentIntentId) {
            $this->upsertPaymentMethod($subscription->tenant_id, $paymentIntentId);
        }

        $webhookEvent->markProcessed();
    }

    /**
     * Retrieve the PaymentMethod from Stripe and upsert safe display fields
     * (brand, last4, expiry) into our payment_methods table.
     * Wrapped in try-catch so a Stripe API hiccup never fails the whole job.
     */
    private function upsertPaymentMethod(string $tenantId, string $paymentIntentId): void
    {
        try {
            $secret = config('services.stripe.secret');
            if (! $secret) {
                return;
            }

            $res = Http::withToken($secret)
                ->timeout(10)
                ->get("https://api.stripe.com/v1/payment_intents/{$paymentIntentId}", [
                    'expand' => ['payment_method'],
                ]);

            if (! $res->successful()) {
                return;
            }

            $pi = $res->json();
            $pm = $pi['payment_method'] ?? null;

            if (! is_array($pm) || empty($pm['id'])) {
                return;
            }

            $pmId  = (string) $pm['id'];
            $type  = (string) ($pm['type'] ?? 'card');
            $card  = $pm['card'] ?? [];
            $brand = (string) ($card['brand'] ?? '');
            $last4 = (string) ($card['last4'] ?? '');
            $expM  = isset($card['exp_month']) ? (int) $card['exp_month'] : null;
            $expY  = isset($card['exp_year'])  ? (int) $card['exp_year']  : null;

            $existing = DB::table('payment_methods')
                ->where('tenant_id', $tenantId)
                ->where('is_default', 1)
                ->first();

            if ($existing) {
                DB::table('payment_methods')
                    ->where('id', $existing->id)
                    ->update([
                        'stripe_payment_method_id' => $pmId,
                        'type'       => $type,
                        'brand'      => $brand,
                        'last4'      => $last4,
                        'exp_month'  => $expM,
                        'exp_year'   => $expY,
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('payment_methods')->insert([
                    'id'                       => (string) Str::uuid(),
                    'tenant_id'                => $tenantId,
                    'stripe_payment_method_id' => $pmId,
                    'type'                     => $type,
                    'brand'                    => $brand,
                    'last4'                    => $last4,
                    'exp_month'                => $expM,
                    'exp_year'                 => $expY,
                    'is_default'               => 1,
                    'created_at'               => now(),
                    'updated_at'               => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('ProcessInvoicePaid: could not upsert payment method', [
                'payment_intent_id' => $paymentIntentId,
                'error'             => $e->getMessage(),
            ]);
        }
    }

    public function failed(\Throwable $exception): void
    {
        WebhookEvent::find($this->webhookEventId)?->markFailed($exception->getMessage());
    }
}

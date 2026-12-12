<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInvoicePaymentFailed;
use App\Jobs\ProcessInvoicePaid;
use App\Jobs\ProcessSubscriptionDeleted;
use App\Jobs\ProcessSubscriptionUpdated;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StripeWebhookController extends Controller
{
    /**
     * POST /api/v1/stripe/webhook
     *
     * Unauthenticated — signature is verified via HMAC.
     * All processing is dispatched to the queue; this method returns 200 immediately.
     */
    public function handle(Request $request): JsonResponse
    {
        $secret = config('services.stripe.webhook_secret');
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature', '');

        // ── 1. Verify Stripe signature ────────────────────────────────
        if (! $this->verifySignature($payload, $sigHeader, $secret)) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);
        if (! is_array($event)) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        $stripeEventId = (string) ($event['id'] ?? '');
        $type          = (string) ($event['type'] ?? '');

        if (! $stripeEventId || ! $type) {
            return response()->json(['message' => 'Missing event id or type.'], 400);
        }

        // ── 2. Idempotency — skip already-processed events ────────────
        $existing = WebhookEvent::where('stripe_event_id', $stripeEventId)
            ->whereIn('status', [WebhookEvent::STATUS_PROCESSED, WebhookEvent::STATUS_SKIPPED])
            ->first();

        if ($existing) {
            return response()->json(['message' => 'Already processed.']);
        }

        // ── 3. Persist the event record before dispatching ────────────
        $webhookEvent = WebhookEvent::create([
            'id'              => (string) Str::uuid(),
            'stripe_event_id' => $stripeEventId,
            'type'            => $type,
            'payload'         => $event,
            'status'          => WebhookEvent::STATUS_RECEIVED,
            'attempts'        => 0,
        ]);

        // ── 4. Dispatch the appropriate job ───────────────────────────
        $supported = true;

        match ($type) {
            'customer.subscription.updated' => ProcessSubscriptionUpdated::dispatch($webhookEvent->id),
            'customer.subscription.deleted' => ProcessSubscriptionDeleted::dispatch($webhookEvent->id),
            'invoice.paid'                  => ProcessInvoicePaid::dispatch($webhookEvent->id),
            'invoice.payment_failed'        => ProcessInvoicePaymentFailed::dispatch($webhookEvent->id),
            'invoice.upcoming'              => ProcessSubscriptionUpdated::dispatch($webhookEvent->id), // reminder trigger
            default                         => $supported = false,
        };

        if (! $supported) {
            $webhookEvent->markSkipped();
        }

        return response()->json(['message' => 'Webhook received.']);
    }

    /**
     * Verify Stripe webhook signature using HMAC-SHA256.
     *
     * Format: t=<timestamp>,v1=<signature>[,v1=<sig2>...]
     */
    private function verifySignature(string $payload, string $sigHeader, ?string $secret): bool
    {
        if (! $secret || ! $sigHeader) {
            return false;
        }

        $parts     = explode(',', $sigHeader);
        $timestamp = null;
        $signatures = [];

        foreach ($parts as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if (! $timestamp || empty($signatures)) {
            return false;
        }

        // Reject events older than 5 minutes (replay attack prevention).
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $signedPayload = "{$timestamp}.{$payload}";
        $expected      = hash_hmac('sha256', $signedPayload, $secret);

        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }
}

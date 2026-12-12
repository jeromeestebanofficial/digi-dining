<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Permission;
use App\Models\Refund;
use App\Models\TenantSettings;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Stripe\StripeClient;

class PaymentService
{
    private const TENANT_STRIPE_SECRET_KEY = 'stripe_secret_key';

    private function getAmountPaid(Order $order): float
    {
        return (float) Payment::where('order_id', $order->id)
            ->where('status', 'paid')
            ->sum('amount');
    }

    /**
     * Record a cash payment for an order (supports partial / split tender).
     *
     * @param  float|null  $amount  Tender amount; defaults to remaining balance.
     *                              If the customer over-tenders, the amount is capped
     *                              at amount_due and the caller shows change to staff.
     */
    public function recordCashPayment(
        Order $order,
        User $user,
        string $idempotencyKey,
        ?float $amount = null,
    ): Payment {
        $existing = Payment::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        if (in_array($order->status, ['canceled', 'voided'])) {
            throw new InvalidArgumentException('Cannot pay for a canceled or voided order.');
        }

        $amountPaid = $this->getAmountPaid($order);
        $amountDue = round((float) $order->total_amount - $amountPaid, 2);

        if ($amountDue <= 0) {
            throw new InvalidArgumentException('This order is already fully paid.');
        }

        $payAmount = $amount !== null ? round((float) $amount, 2) : $amountDue;

        if ($payAmount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        // Cap to remaining due — change is returned to the customer in cash
        $payAmount = min($payAmount, $amountDue);

        return DB::transaction(function () use ($order, $idempotencyKey, $payAmount, $amountPaid) {
            $payment = Payment::create([
                'tenant_id' => $order->tenant_id,
                'branch_id' => $order->branch_id,
                'order_id' => $order->id,
                'method' => 'cash',
                'status' => 'paid',
                'amount' => $payAmount,
                'currency' => $order->branch?->currency ?? 'USD',
                'idempotency_key' => $idempotencyKey,
                'receipt_sent' => false,
                'paid_at' => now(),
            ]);

            $this->generateReceipt($payment, $order);

            $order->refresh();
            $newAmountPaid = $amountPaid + $payAmount;
            $isFullyPaid = $newAmountPaid >= (float) $order->total_amount - 0.01;

            if ($isFullyPaid && $order->awaiting_counter_payment) {
                app(OrderService::class)->releaseGuestCounterOrderAfterPayment($order->fresh());
            }

            return $payment;
        });
    }

    /**
     * Create a Stripe payment intent for an order (supports partial / split tender).
     *
     * @param  float|null  $amount  Slice amount in order currency; defaults to remaining balance.
     */
    public function createOrderPaymentIntent(
        Order $order,
        string $idempotencyKey,
        ?float $amount = null,
    ): Payment {
        $existing = Payment::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        if (in_array($order->status, ['canceled', 'voided'])) {
            throw new InvalidArgumentException('Cannot pay for a canceled or voided order.');
        }

        $amountPaid = $this->getAmountPaid($order);
        $amountDue = round((float) $order->total_amount - $amountPaid, 2);

        if ($amountDue <= 0) {
            throw new InvalidArgumentException('This order is already fully paid.');
        }

        $payAmount = $amount !== null ? min(round((float) $amount, 2), $amountDue) : $amountDue;

        if ($payAmount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        $stripe = new StripeClient($this->resolveTenantStripeSecret((string) $order->tenant_id));
        $currency = strtolower($order->branch?->currency ?? 'usd');
        $amountInCents = (int) round($payAmount * 100);

        $intent = $stripe->paymentIntents->create([
            'amount' => $amountInCents,
            'currency' => $currency,
            'metadata' => [
                'order_id' => $order->id,
                'tenant_id' => $order->tenant_id,
                'branch_id' => $order->branch_id,
            ],
        ], [
            'idempotency_key' => $idempotencyKey,
        ]);

        return Payment::create([
            'tenant_id' => $order->tenant_id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
            'method' => 'stripe',
            'status' => 'pending',
            'amount' => $payAmount,
            'currency' => $currency,
            'stripe_payment_intent_id' => $intent->id,
            'idempotency_key' => $idempotencyKey,
            'receipt_sent' => false,
        ]);
    }

    /**
     * Confirm a Stripe payment after client-side confirmation.
     */
    public function confirmStripePayment(Payment $payment): Payment
    {
        if ($payment->status === 'paid') {
            return $payment;
        }

        if (! $payment->stripe_payment_intent_id) {
            throw new InvalidArgumentException('No Stripe payment intent on this payment.');
        }

        $stripe = new StripeClient($this->resolveTenantStripeSecret((string) $payment->tenant_id));
        $intent = $stripe->paymentIntents->retrieve($payment->stripe_payment_intent_id);

        if ($intent->status === 'succeeded') {
            $payment->update([
                'status' => 'paid',
                'stripe_charge_id' => $intent->latest_charge,
                'paid_at' => now(),
            ]);

            $order = $payment->order;
            if ($order) {
                $this->generateReceipt($payment->fresh(), $order);

                $amountPaid = $this->getAmountPaid($order->fresh());
                $isFullyPaid = $amountPaid >= (float) $order->total_amount - 0.01;

                if ($isFullyPaid && $order->awaiting_counter_payment) {
                    app(OrderService::class)->releaseGuestCounterOrderAfterPayment($order->fresh());
                }
            }
        } elseif (in_array($intent->status, ['canceled', 'requires_payment_method'])) {
            $payment->update(['status' => 'failed']);
        }

        return $payment->fresh();
    }

    /**
     * Get the most-recent payment for an order.
     */
    public function getOrderPayment(Order $order): ?Payment
    {
        return Payment::where('order_id', $order->id)
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * Issue a refund against a captured payment (cash: ledger-only; Stripe: PaymentIntent refund).
     * Requires {@see Permission} {@code payments.refund} at the controller layer.
     */
    public function refundPayment(Payment $payment, User $user, ?float $amount, string $reason): Refund
    {
        if (! in_array($payment->status, ['paid', 'partially_refunded'], true)) {
            throw new InvalidArgumentException('This payment cannot be refunded.');
        }

        $payment->load('refunds');

        $alreadyRefunded = (float) $payment->refunds->where('status', 'succeeded')->sum('amount');
        $remaining = round((float) $payment->amount - $alreadyRefunded, 2);

        if ($remaining <= 0) {
            throw new InvalidArgumentException('This payment is already fully refunded.');
        }

        $refundAmount = $amount !== null ? round((float) $amount, 2) : $remaining;

        if ($refundAmount <= 0 || $refundAmount > $remaining + 0.0001) {
            throw new InvalidArgumentException('Invalid refund amount.');
        }

        return DB::transaction(function () use ($payment, $user, $refundAmount, $reason) {
            if ($payment->method === 'cash') {
                $refund = Refund::create([
                    'tenant_id' => $payment->tenant_id,
                    'branch_id' => $payment->branch_id,
                    'payment_id' => $payment->id,
                    'order_id' => $payment->order_id,
                    'initiator_type' => 'user',
                    'initiator_id' => $user->id,
                    'stripe_refund_id' => null,
                    'amount' => $refundAmount,
                    'reason' => $reason,
                    'status' => 'succeeded',
                    'notes' => null,
                ]);
                $payment->refresh()->load('refunds');
                $this->syncPaymentRefundStatus($payment->fresh());

                return $refund->fresh();
            }

            if ($payment->method === 'stripe' && $payment->stripe_payment_intent_id) {
                $stripe = new StripeClient($this->resolveTenantStripeSecret((string) $payment->tenant_id));
                $stripeRef = $stripe->refunds->create([
                    'payment_intent' => $payment->stripe_payment_intent_id,
                    'amount' => (int) round($refundAmount * 100),
                ], [
                    'idempotency_key' => (string) Str::uuid(),
                ]);

                if (($stripeRef->status ?? '') !== 'succeeded') {
                    throw new InvalidArgumentException('Card refund did not complete. Check Stripe or try again.');
                }

                $refund = Refund::create([
                    'tenant_id' => $payment->tenant_id,
                    'branch_id' => $payment->branch_id,
                    'payment_id' => $payment->id,
                    'order_id' => $payment->order_id,
                    'initiator_type' => 'user',
                    'initiator_id' => $user->id,
                    'stripe_refund_id' => $stripeRef->id,
                    'amount' => $refundAmount,
                    'reason' => $reason,
                    'status' => 'succeeded',
                    'notes' => null,
                ]);
                $payment->refresh()->load('refunds');
                $this->syncPaymentRefundStatus($payment->fresh());

                return $refund->fresh();
            }

            throw new InvalidArgumentException('Refund is not supported for this payment method.');
        });
    }

    private function syncPaymentRefundStatus(Payment $payment): void
    {
        $payment->load('refunds');
        $refunded = (float) $payment->refunds->where('status', 'succeeded')->sum('amount');
        $total = (float) $payment->amount;

        if ($refunded >= $total - 0.009) {
            $payment->update(['status' => 'refunded']);
        } elseif ($refunded > 0) {
            $payment->update(['status' => 'partially_refunded']);
        }
    }

    private function generateReceipt(Payment $payment, Order $order): PaymentReceipt
    {
        $receiptNumber = 'RCP-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

        return PaymentReceipt::create([
            'tenant_id' => $payment->tenant_id,
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'receipt_number' => $receiptNumber,
            'created_at' => now(),
        ]);
    }

    public function getPaymentIntentClientSecret(Payment $payment): ?string
    {
        if (! $payment->stripe_payment_intent_id) {
            return null;
        }

        $stripe = new StripeClient($this->resolveTenantStripeSecret((string) $payment->tenant_id));
        $intent = $stripe->paymentIntents->retrieve($payment->stripe_payment_intent_id);

        return $intent->client_secret;
    }

    private function resolveTenantStripeSecret(string $tenantId): string
    {
        $stored = TenantSettings::query()
            ->where('tenant_id', $tenantId)
            ->where('key', self::TENANT_STRIPE_SECRET_KEY)
            ->value('value');

        if (! is_string($stored) || trim($stored) === '') {
            throw new InvalidArgumentException('Tenant Stripe secret key is not configured.');
        }

        try {
            $secret = trim(Crypt::decryptString($stored));
            if ($secret === '') {
                throw new InvalidArgumentException('Tenant Stripe secret key is not configured.');
            }

            return $secret;
        } catch (DecryptException) {
            // Backward compatibility for plaintext legacy values.
            $legacySecret = trim($stored);
            if ($legacySecret === '') {
                throw new InvalidArgumentException('Tenant Stripe secret key is not configured.');
            }

            return $legacySecret;
        }
    }
}

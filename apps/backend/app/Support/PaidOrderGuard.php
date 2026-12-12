<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Server-side enforcement of the offline paid-order immutability rule
 * (mirror of `assertOrderEditable` in the SvelteKit `lib/offline/repositories/guards.ts`).
 *
 * An order is considered "locked" when it has any payment whose status is
 * `paid` or `partially_refunded` AND there is still un-refunded captured
 * amount on it. Once fully refunded, the order can be edited/voided again
 * (this matches the behaviour already in OrderService::voidOrder).
 *
 * Locked orders cannot be canceled or voided (PIN paths) until every captured
 * tender is fully refunded. Status transitions (KDS preparing→ready→served)
 * and refunds remain allowed.
 */
class PaidOrderGuard
{
    /**
     * @return bool true when the order has captured, unrefunded payments
     */
    public static function isLocked(Order $order): bool
    {
        $payments = $order->relationLoaded('payments')
            ? $order->payments
            : $order->payments()->with('refunds')->get();

        foreach ($payments as $payment) {
            if (! in_array($payment->status, ['paid', 'partially_refunded'], true)) {
                continue;
            }
            $refunds = $payment->relationLoaded('refunds')
                ? $payment->refunds
                : $payment->refunds()->get();
            $refunded = (float) $refunds->where('status', 'succeeded')->sum('amount');
            if (round($refunded, 2) < round((float) $payment->amount, 2)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Throws a 409 HttpResponseException when the order is locked. Returns
     * the canonical entity in the response body so the client reconciler
     * can refresh its cache without an extra round-trip.
     *
     * @param  callable(Order):array<string,mixed>  $serializer
     */
    public static function assertEditable(Order $order, callable $serializer): void
    {
        if (! self::isLocked($order)) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => 'This order is locked because it has been paid. Issue a refund first.',
            'error_code' => 'order_locked_paid',
            'current' => $serializer($order),
        ], 409));
    }
}

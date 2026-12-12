<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;

class OrderSerializer
{
    /**
     * Request-scoped user name cache — avoids N+1 when serializing multiple orders per request.
     * In standard PHP-FPM each request is a fresh execution, so this resets automatically.
     * Call resetUserNameCache() in tests to isolate between test cases.
     *
     * @var array<int|string, string|null>
     */
    private static array $userNameCache = [];

    public static function resetUserNameCache(): void
    {
        self::$userNameCache = [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(Order $order): array
    {
        $order->loadMissing([
            'items.modifiers',
            'items.variants',
            'payments.receipt',
            'payments.refunds',
            'latestPayment',
            'discount',
            'taxes.taxRate',
            'table',
        ]);

        $amountPaid = round((float) $order->payments->sum(function ($p) {
            if (! in_array($p->status, ['paid', 'partially_refunded', 'refunded'], true)) {
                return 0.0;
            }
            $refunded = (float) $p->refunds->where('status', 'succeeded')->sum('amount');

            return max(0, round((float) $p->amount - $refunded, 2));
        }), 2);
        $amountDue = round(max(0, (float) $order->total_amount - $amountPaid), 2);

        $paymentStatus = null;
        if ($amountPaid >= (float) $order->total_amount - 0.01 && (float) $order->total_amount > 0) {
            $paymentStatus = 'paid';
        } elseif ($amountPaid > 0) {
            $paymentStatus = 'partial';
        } elseif ($order->payments->contains('status', 'pending')) {
            $paymentStatus = 'pending';
        }

        $createdByName = null;
        if ($order->created_by) {
            $id = (int) $order->created_by;
            if (! array_key_exists($id, self::$userNameCache)) {
                self::$userNameCache[$id] = User::where('id', $id)->value('name');
            }
            $createdByName = self::$userNameCache[$id];
        }

        return [
            'id' => $order->id,
            'branch_id' => $order->branch_id,
            'table_id' => $order->table_id,
            'table_label' => $order->table?->name,
            'payment_status' => $paymentStatus,
            'amount_paid' => (string) $amountPaid,
            'amount_due' => (string) $amountDue,
            'created_by_name' => $createdByName,
            'order_number' => $order->order_number,
            'type' => $order->type,
            'status' => $order->status,
            'source' => $order->source,
            'subtotal' => $order->subtotal,
            'tax_amount' => $order->tax_amount,
            'discount_amount' => $order->discount_amount,
            'total_amount' => $order->total_amount,
            'note' => $order->note,
            'kitchen_accepted_at' => $order->kitchen_accepted_at?->toIso8601String(),
            'awaiting_counter_payment' => (bool) $order->awaiting_counter_payment,
            // Optimistic-concurrency token. Clients echo this back as `expected_version`
            // (or `If-Match`) on mutations and receive 409 + canonical entity on mismatch.
            'version' => (int) ($order->version ?? 0),
            'sync_seq' => (int) ($order->sync_seq ?? 0),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'discount' => $order->discount ? [
                'type' => $order->discount->type,
                'value' => $order->discount->value,
                'amount_deducted' => $order->discount->amount_deducted,
                'code' => $order->discount->discountCode?->code,
            ] : null,
            'taxes' => $order->taxes->map(fn ($t) => [
                'name' => $t->name,
                'rate' => $t->rate,
                'amount' => $t->amount,
                'category' => $t->taxRate?->category ?? 'tax',
            ])->values()->all(),
            'payments' => $order->payments
                ->filter(fn ($p) => in_array($p->status, ['paid', 'partially_refunded', 'refunded'], true))
                ->map(function ($p) {
                    $refunded = (float) $p->refunds->where('status', 'succeeded')->sum('amount');
                    $refundable = max(0, round((float) $p->amount - $refunded, 2));

                    return [
                        'id' => $p->id,
                        'method' => $p->method,
                        'display_method' => self::displayMethod($p->method),
                        'amount' => $p->amount,
                        'status' => $p->status,
                        'paid_at' => $p->paid_at?->toIso8601String(),
                        'receipt_number' => $p->receipt?->receipt_number,
                        'refunded_amount' => (string) round($refunded, 2),
                        'refundable_amount' => (string) round($refundable, 2),
                    ];
                })->values()->all(),
            'items' => $order->items->map(fn ($i) => [
                'id' => $i->id,
                'menu_item_id' => $i->menu_item_id,
                'tax_rate_id' => $i->tax_rate_id,
                'prep_station' => $i->prep_station,
                'name' => $i->name,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
                'note' => $i->note,
                'status' => $i->status,
                'modifiers' => $i->modifiers->map(fn ($m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'price_adjustment' => $m->price_adjustment,
                ])->values()->all(),
                'variants' => $i->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'price' => $v->price,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Minimal payload for guest order status polling (QR / public).
     *
     * @return array<string, mixed>
     */
    public static function toGuestStatus(Order $order): array
    {
        $order->loadMissing(['table', 'payments']);

        $amountPaid = round((float) $order->payments->where('status', 'paid')->sum('amount'), 2);
        $isFullyPaid = $amountPaid >= (float) $order->total_amount - 0.01 && (float) $order->total_amount > 0;

        return [
            'id' => $order->id,
            'status' => $order->status,
            'order_number' => $order->order_number,
            'total_amount' => $order->total_amount,
            'table_label' => $order->table?->name,
            'kitchen_accepted_at' => $order->kitchen_accepted_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'awaiting_counter_payment' => (bool) $order->awaiting_counter_payment,
            'payment_status' => $isFullyPaid ? 'paid' : ($amountPaid > 0 ? 'partial' : null),
        ];
    }

    /**
     * Lightweight serialization for the Kitchen Display System.
     *
     * Skips payments, refunds, discount, taxes, and created_by — the KDS only needs
     * order identity, status, timing, and line items. Saves 4-5 eager-load queries
     * per order compared to the full toArray().
     *
     * @return array<string, mixed>
     */
    public static function kdsToArray(Order $order): array
    {
        $order->loadMissing(['items.modifiers', 'items.variants', 'table']);

        return [
            'id' => $order->id,
            'branch_id' => $order->branch_id,
            'table_id' => $order->table_id,
            'table_label' => $order->table?->name,
            'order_number' => $order->order_number,
            'type' => $order->type,
            'status' => $order->status,
            'source' => $order->source,
            'note' => $order->note,
            'kitchen_accepted_at' => $order->kitchen_accepted_at?->toIso8601String(),
            'awaiting_counter_payment' => (bool) $order->awaiting_counter_payment,
            'version' => (int) ($order->version ?? 0),
            'sync_seq' => (int) ($order->sync_seq ?? 0),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'items' => $order->items->map(fn ($i) => [
                'id' => $i->id,
                'menu_item_id' => $i->menu_item_id,
                'prep_station' => $i->prep_station,
                'name' => $i->name,
                'quantity' => $i->quantity,
                'note' => $i->note,
                'status' => $i->status,
                'modifiers' => $i->modifiers->map(fn ($m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                ])->values()->all(),
                'variants' => $i->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Human-readable payment method label for receipts.
     * GrabPay is passed explicitly by callers who detect it from Stripe metadata.
     */
    private static function displayMethod(string $method): string
    {
        return match ($method) {
            'cash' => 'Cash',
            'bank_transfer' => 'Bank Transfer',
            'grabpay' => 'GrabPay',
            default => 'Card',
        };
    }
}

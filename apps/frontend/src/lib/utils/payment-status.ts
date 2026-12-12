/**
 * UI helpers for interpreting `order.payment_status` consistently across the
 * app.
 *
 * The server-side serializer returns `paid_pending` immediately after a
 * successful cash payment until the receipt is confirmed. Offline cash
 * payments also land in `paid_pending` because `recordCashOffline` mirrors
 * that shape. Both states mean "tender received, no remaining due" from the
 * cashier's perspective.
 *
 * Treating only `'paid'` as settled caused offline-paid orders to keep
 * showing as "unpaid" on /orders, /table-orders, /point-of-sale/history,
 * and /kds. These helpers let every page agree on a single rule.
 */

export type PaymentStatusLike = string | null | undefined;

const SETTLED = new Set<string>(['paid', 'paid_pending']);

/**
 * True when the order's tender is considered received by the cashier. This
 * includes `paid_pending` (offline cash / awaiting server confirmation) so
 * offline behaviour matches online.
 */
export function isPaymentSettled(status: PaymentStatusLike): boolean {
  if (!status) return false;
  return SETTLED.has(String(status).toLowerCase());
}

export function isOrderSettled(
  order: { payment_status?: PaymentStatusLike } | null | undefined,
): boolean {
  return isPaymentSettled(order?.payment_status);
}

/** Short label used by list chips / badges. */
export function paymentBadgeLabel(status: PaymentStatusLike): 'PAID' | 'PENDING' | 'UNPAID' {
  if (!status) return 'UNPAID';
  const s = String(status).toLowerCase();
  if (s === 'paid') return 'PAID';
  if (s === 'paid_pending') return 'PAID'; // display parity with server-confirmed
  if (s === 'pending' || s === 'partially_paid') return 'PENDING';
  return 'UNPAID';
}

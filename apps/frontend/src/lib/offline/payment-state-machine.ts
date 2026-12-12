/**
 * Client-side payment state machine (Fix 12).
 *
 * Mirrors the server's allowed transitions so the UI can optimistically
 * show status while offline and validate transitions before pushing them.
 *
 * States:  pending → processing → paid
 *                              → failed → refunding → refunded
 *                  → canceled
 */

export type PaymentState =
  | 'pending'
  | 'processing'
  | 'paid'
  | 'failed'
  | 'refunding'
  | 'refunded'
  | 'canceled';

const TRANSITIONS: Record<PaymentState, readonly PaymentState[]> = {
  pending:    ['processing', 'canceled'],
  processing: ['paid', 'failed'],
  paid:       ['refunding'],
  failed:     ['pending'],           // retry allowed
  refunding:  ['refunded', 'paid'],  // refund can be reversed if it fails
  refunded:   [],
  canceled:   [],
};

export function canTransition(from: PaymentState, to: PaymentState): boolean {
  return (TRANSITIONS[from] ?? []).includes(to);
}

/** Throws if the transition is illegal. */
export function assertTransition(from: PaymentState, to: PaymentState): void {
  if (!canTransition(from, to)) {
    throw new Error(`Invalid payment transition: ${from} → ${to}`);
  }
}

/** Display labels for the UI. */
export const PAYMENT_STATE_LABELS: Record<PaymentState, string> = {
  pending:    'Pending',
  processing: 'Processing',
  paid:       'Paid',
  failed:     'Failed',
  refunding:  'Refunding',
  refunded:   'Refunded',
  canceled:   'Canceled',
};

/** CSS class suffix for status badges. */
export const PAYMENT_STATE_COLOR: Record<PaymentState, string> = {
  pending:    'yellow',
  processing: 'blue',
  paid:       'green',
  failed:     'red',
  refunding:  'orange',
  refunded:   'gray',
  canceled:   'gray',
};

/** Returns true when no further writes should be attempted on this payment. */
export function isTerminal(state: PaymentState): boolean {
  return TRANSITIONS[state].length === 0;
}

/**
 * Atomically transition a payment's status in Dexie and update the parent
 * order's payment_state if needed. Throws on invalid transitions.
 */
export async function transitionPayment(paymentUuid: string, to: PaymentState): Promise<void> {
  const { db } = await import('./db');
  await db.transaction('rw', db.payments, db.orders, async () => {
    const p = await db.payments.get(paymentUuid);
    if (!p) throw new Error('payment_not_found');

    const from = (p as unknown as { status: PaymentState }).status;
    assertTransition(from, to);

    await db.payments.update(paymentUuid, {
      status: to,
      dirty: true,
      updated_at: new Date().toISOString(),
    } as never);

    const orderUuid = (p as unknown as { order_uuid: string }).order_uuid;
    if (orderUuid) {
      if (to === 'paid') {
        await db.orders.update(orderUuid, { payment_state: 'paid', dirty: true } as never);
      } else if (to === 'canceled') {
        await db.orders.update(orderUuid, { payment_state: 'canceled', dirty: true } as never);
      } else if (to === 'refunded') {
        await db.orders.update(orderUuid, { payment_state: 'refunded', dirty: true } as never);
      }
    }
  });
}

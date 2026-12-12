// Shared paid-order immutability guard.
//
// Three-layer enforcement (matching the server-side `App\Support\PaidOrderGuard`):
//   1. UI components call `isOrderFinanciallyLocked(order)` (numeric when possible).
//   2. Repositories call `assertOrderEditable(order)` before enqueueing a mutation.
//   3. The api.ts interceptor checks the same guard before queueing direct
//      legacy fetch calls that bypass the repositories.
//
// Cancel / void payment policy (PIN path):
//   - Unpaid: allowed.
//   - Paid / partial pay / captured balance / paid_pending / partially_refunded: blocked
//     until tenders are fully refunded (`payment_status` reflects `refunded`).
// Fully refunded orders unlock again for cancel (received, pre-kitchen) and void.

import type { CachedOrder } from '$lib/offline/db';

/**
 * Local-only payment state that signals the order should be treated as paid.
 * Matches `OrderSerializer.toArray()` `payment_status` shape (`paid` / `partial` /
 * `pending` / null) plus the local-only `paid_pending` we set when an offline
 * cash payment has been recorded but not yet confirmed by the server.
 */
const PAID_STATES = new Set([
  'paid',
  'paid_pending',
  'partial',
  'partially_paid',
  'partially_refunded',
]);

/** Money epsilon aligned with JS float noise vs serializer `amount_paid`. */
export const FINANCIAL_NET_EPSILON = 0.001;

/**
 * Net captured funds still on the order (`amount_paid` semantics — money not yet refunded).
 * Returns `null` when the payload has no reliable numeric signal (fall back to string guard).
 */
export function netCapturedAmountFromOrderPayload(
  payload: Record<string, unknown> | null | undefined,
): number | null {
  if (!payload) return null;
  const ap = payload.amount_paid;
  if (typeof ap === 'string' && ap.trim() !== '') {
    const n = Number(ap);
    if (Number.isFinite(n)) return Math.round(n * 100) / 100;
  }
  if (typeof ap === 'number' && Number.isFinite(ap)) return Math.round(ap * 100) / 100;

  const payments = payload.payments;
  if (Array.isArray(payments) && payments.length > 0) {
    let sumRefundable = 0;
    let sawPaidLike = false;
    for (const p of payments) {
      if (!p || typeof p !== 'object') continue;
      const row = p as Record<string, unknown>;
      const st = String(row.status ?? '').toLowerCase();
      if (['paid', 'partially_refunded', 'refunded', 'paid_pending'].includes(st)) {
        sawPaidLike = true;
      }
      const ref = row.refundable_amount;
      if (typeof ref === 'string' || typeof ref === 'number') {
        const r = Number(ref);
        if (Number.isFinite(r) && r > 0) sumRefundable += r;
      }
    }
    if (sawPaidLike || sumRefundable > FINANCIAL_NET_EPSILON) {
      return Math.round(sumRefundable * 100) / 100;
    }
  }

  return null;
}

/**
 * When numeric data exists: `true` iff net captured > epsilon.
 * When absent: `null` — caller should use string-based `isOrderLocked`.
 */
export function orderHasNetCapturedFunds(
  payload: Record<string, unknown> | null | undefined,
): boolean | null {
  const n = netCapturedAmountFromOrderPayload(payload);
  if (n === null) return null;
  return n > FINANCIAL_NET_EPSILON;
}

/**
 * Pull the effective payment state from a cached order payload. Prefer
 * `payment_status` when it indicates a **full refund** so we do not treat the
 * order as still paid when `payment_state` is stale after `refundPaymentOffline`.
 */
export function paymentStateOf(order: CachedOrder): string | null {
  const payload = order.payload as Record<string, unknown> | null | undefined;
  if (!payload) return null;
  const status = payload.payment_status;
  if (typeof status === 'string' && status.toLowerCase() === 'refunded') {
    return 'refunded';
  }
  const explicit = payload.payment_state;
  if (typeof explicit === 'string') return explicit;
  return typeof status === 'string' ? status : null;
}

export function isOrderLocked(order: CachedOrder): boolean {
  const state = paymentStateOf(order);
  return state !== null && PAID_STATES.has(state);
}

/**
 * Authoritative guard for cancel/void/edit: numeric net captured when available,
 * otherwise string-based `isOrderLocked`.
 */
export function isOrderFinanciallyLocked(order: CachedOrder): boolean {
  const payload = order.payload as Record<string, unknown> | undefined;
  const ps = payload?.payment_status;
  if (typeof ps === 'string' && ps.toLowerCase() === 'refunded') {
    return false;
  }
  const pst = payload?.payment_state;
  if (typeof pst === 'string' && pst.toLowerCase() === 'refunded') {
    return false;
  }
  const numeric = orderHasNetCapturedFunds(payload);
  if (numeric !== null) return numeric;
  return isOrderLocked(order);
}

/** Tooltip / aria hint when cancel or void is blocked by payment balance. */
export function orderCancelVoidLockHint(order: CachedOrder): string | null {
  if (!isOrderFinanciallyLocked(order)) return null;
  const payload = order.payload as Record<string, unknown> | undefined;
  const numeric = orderHasNetCapturedFunds(payload);
  if (numeric === true || numeric === null) return 'Full refund required.';
  return null;
}

/**
 * Throws `OrderLockedError` when the order is paid. Repositories MUST call this
 * before enqueueing edit/cancel/void mutations. The error carries an
 * `error_code` so the UI/interceptor can react identically to the server's 409.
 */
export function assertOrderEditable(order: CachedOrder): void {
  if (isOrderFinanciallyLocked(order)) {
    throw new OrderLockedError(order.uuid);
  }
}

export class OrderLockedError extends Error {
  readonly error_code = 'order_locked_paid';
  readonly uuid: string;

  constructor(uuid: string) {
    super(`Order ${uuid} is locked because it has been paid. Issue a refund first.`);
    this.name = 'OrderLockedError';
    this.uuid = uuid;
  }
}
